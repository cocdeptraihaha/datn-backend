<?php

namespace App\Services\Orders;

use App\Mail\OrderRefundMail;
use App\Models\AfterSaleRequest;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Services\AfterSales\AfterSaleNotificationService;
use App\Support\CancellationRefundContact;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

final class RefundRecipientLinkService
{
    public const HEADERS = ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer'];

    /** Only the lifecycle hook and the owner-only resend endpoint may issue links. */
    public function issueAndQueue(OrderRefund $voucher, bool $rotate = false): bool
    {
        return DB::transaction(function () use ($voucher, $rotate): bool {
            [$order, $case, $refund] = $this->lockRecords($voucher);
            if (! $this->eligible($order, $case, $refund, initialIssue: ! $rotate)) {
                return false;
            }

            $tenantId = (string) tenant('id');
            $contact = CancellationRefundContact::forOrder($order);
            if ($tenantId === '' || $contact === null || ! CancellationRefundContact::supportsRecipientLink($contact['url'])) {
                return false;
            }

            $emailHash = $this->contactHash($contact['email'], $refund);
            if (($refund->recipient_email_hash !== null && ! hash_equals($refund->recipient_email_hash, $emailHash))
                || (! $rotate && $refund->recipient_link_hash !== null)) {
                return false;
            }

            // The framework default and its SMTP failover can write the entire
            // email to logs. A recipient link must use an actual mail transport.
            $mailer = (string) config('mail.default');
            $transport = config('mail.mailers.'.$mailer.'.transport');
            if (! in_array($transport, ['smtp', 'sendmail', 'ses', 'ses-v2', 'postmark', 'resend'], true)
                && ! ($transport === 'array' && app()->environment('testing'))) {
                if ($refund->recipient_email_hash === null) {
                    // Keep the original recipient pinned even if mail is not ready yet.
                    $refund->forceFill(['recipient_email_hash' => $emailHash])->save();
                }
                Log::warning('Refund link withheld: use a non-logging mail transport.', [
                    'tenant_id' => $tenantId, 'refund_id' => $refund->id,
                ]);
                if ($rotate) {
                    abort(503, 'Cửa hàng chưa cấu hình gửi email.', self::HEADERS);
                }

                return false;
            }

            $token = bin2hex(random_bytes(32));
            $refund->forceFill([
                'recipient_link_hash' => $this->tokenHash($token),
                'recipient_link_expires_at' => now()->addDay(),
                'recipient_email_hash' => $emailHash,
            ])->save();

            $mail = new OrderRefundMail(
                orderNumber: (string) $order->order_number,
                stage: OrderRefundMail::STAGE_REQUEST_BANK_INFO,
                decision: null,
                amountDong: (int) $refund->amount_dong,
                customerName: (string) $order->customer_name,
                storeName: (string) (tenant('store_name') ?: $tenantId),
                tenantId: $tenantId,
                orderUrl: $contact['url'].'/refund/recipient#token='.$token,
            );

            $mail->mailer($mailer);
            $refundId = (int) $refund->id;
            $refund->getConnection()->afterCommit(static function () use ($contact, $mail, $tenantId, $refundId, $rotate): void {
                try {
                    Mail::to($contact['email'])->queue($mail);
                } catch (\Throwable) {
                    // Keep the refund obligation; never write a mail body, URL or bank data to logs.
                    Log::warning('Refund recipient mail could not be queued.', ['tenant_id' => $tenantId, 'refund_id' => $refundId]);
                    if ($rotate) {
                        abort(503, 'Chưa thể gửi email. Vui lòng thử lại.', self::HEADERS);
                    }
                }
            });

            return true;
        });
    }

    /** @return array{store_name:string,order_number:string,amount_dong:int} */
    public function inspect(mixed $token): array
    {
        $refund = $this->findToken($token);
        $order = $refund->order()->first();
        $case = $refund->after_sale_request_id === null ? null : AfterSaleRequest::query()->find($refund->after_sale_request_id);
        $this->assertUsable($order, $case, $refund, $token);

        return [
            'store_name' => (string) (tenant('store_name') ?: tenant('id')),
            'order_number' => (string) $order->order_number,
            'amount_dong' => (int) $refund->amount_dong,
        ];
    }

    /** @param array{bank_name:string,bank_account_number:string,bank_account_holder:string} $bank */
    public function submit(mixed $token, array $bank): void
    {
        DB::transaction(function () use ($token, $bank): void {
            $candidate = $this->findToken($token);
            [$order, $case, $refund] = $this->lockRecords($candidate);
            // Another submit, a resend or a merchant action can occur while the locks are pending.
            $this->assertUsable($order, $case, $refund, $token);
            if ($case !== null) {
                $case->update($bank);
                $notifications = app(AfterSaleNotificationService::class);
                $notifications->recordEvent($case, 'bank_account_updated', $case->status, $case->status, 'customer_email_link');
                $notifications->notify($case, 'bank_account_updated');
            } else {
                $refund->fill([...$bank, 'recipient_submitted_at' => now()]);
            }

            $refund->forceFill(['recipient_link_hash' => null, 'recipient_link_expires_at' => null])->save();
        });
    }

    /** Lock in the same order as the after-sale transitions. @return array{Order,?AfterSaleRequest,OrderRefund} */
    private function lockRecords(OrderRefund $candidate): array
    {
        $order = Order::query()->lockForUpdate()->findOrFail($candidate->order_id);
        $case = $candidate->after_sale_request_id === null ? null
            : AfterSaleRequest::query()->lockForUpdate()->find($candidate->after_sale_request_id);
        $refund = OrderRefund::query()->lockForUpdate()->findOrFail($candidate->id);

        return [$order, $case, $refund];
    }

    private function findToken(mixed $token): OrderRefund
    {
        if (! is_string($token) || preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1 || ! tenant('id')) {
            $this->unavailable();
        }

        return OrderRefund::query()->where('recipient_link_hash', $this->tokenHash($token))->first() ?? $this->unavailable();
    }

    private function assertUsable(?Order $order, ?AfterSaleRequest $case, OrderRefund $refund, mixed $token): void
    {
        if (! is_string($token) || $order === null || ! $this->eligible($order, $case, $refund)
            || $refund->recipient_link_expires_at === null || $refund->recipient_link_expires_at->lte(now())
            || ! hash_equals((string) $refund->recipient_link_hash, $this->tokenHash($token))) {
            $this->unavailable();
        }
        $contact = CancellationRefundContact::forOrder($order);
        if ($contact === null || ! hash_equals((string) $refund->recipient_email_hash, $this->contactHash($contact['email'], $refund))) {
            $this->unavailable();
        }
    }

    private function eligible(Order $order, ?AfterSaleRequest $case, OrderRefund $refund, bool $initialIssue = false): bool
    {
        if ((int) $refund->order_id !== (int) $order->id || (int) $refund->amount_dong <= 0) {
            return false;
        }
        if ($refund->after_sale_request_id !== null) {
            return $case !== null && $case->isRefundType() && $case->status === AfterSaleRequest::STATUS_WAITING_REFUND
                && (int) $case->order_id === (int) $order->id && (int) $case->refund_id === (int) $refund->id
                && $refund->status === OrderRefund::APPROVED && blank($case->bank_account_number);
        }

        return (int) $refund->cancellation_order_id === (int) $order->id && $refund->recipient_required
            && $refund->status === OrderRefund::PENDING && $refund->recipient_submitted_at === null
            && ($initialIssue || $order->status === 'cancelled');
    }

    private function tokenHash(string $token): string
    {
        return hash('sha256', tenant('id').'|'.$token);
    }

    private function contactHash(string $email, OrderRefund $refund): string
    {
        return hash_hmac('sha256', implode('|', [tenant('id'), $refund->order_id, $refund->id, strtolower($email)]), (string) config('app.key'));
    }

    private function unavailable(): never
    {
        abort(404, 'Liên kết không còn hiệu lực.', self::HEADERS);
    }
}
