<?php

namespace App\Services\AfterSales;

use App\Exceptions\CheckoutException;
use App\Models\AfterSaleEvidence;
use App\Models\AfterSaleRequest;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class AfterSaleEvidenceService
{
    public const IMAGE_MAX_BYTES = 5 * 1024 * 1024;

    public const VIDEO_MAX_BYTES = 30 * 1024 * 1024;

    public const RECEIPT_MAX_BYTES = 5 * 1024 * 1024;

    private const IMAGE_MIMES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
    ];

    private const VIDEO_MIMES = [
        'video/mp4' => 'mp4',
        'video/webm' => 'webm',
        'video/quicktime' => 'mov',
    ];

    private const RECEIPT_MIMES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'application/pdf' => 'pdf',
    ];

    public function storeCustomerFile(UploadedFile $file, int $customerId): AfterSaleEvidence
    {
        $mime = (string) ($file->getMimeType() ?: 'application/octet-stream');
        $size = (int) $file->getSize();

        if (isset(self::IMAGE_MIMES[$mime])) {
            $kind = AfterSaleEvidence::KIND_IMAGE;
            $extension = self::IMAGE_MIMES[$mime];

            if ($size > self::IMAGE_MAX_BYTES) {
                throw new CheckoutException('evidence_too_large', 'Hình ảnh minh chứng tối đa 5 MB.', ['max_bytes' => self::IMAGE_MAX_BYTES], 422);
            }
        } elseif (isset(self::VIDEO_MIMES[$mime])) {
            $kind = AfterSaleEvidence::KIND_VIDEO;
            $extension = self::VIDEO_MIMES[$mime];

            if ($size > self::VIDEO_MAX_BYTES) {
                throw new CheckoutException('evidence_too_large', 'Video minh chứng tối đa 30 MB.', ['max_bytes' => self::VIDEO_MAX_BYTES], 422);
            }
        } else {
            throw new CheckoutException('evidence_type_not_allowed', 'Chỉ nhận ảnh JPG/PNG/WEBP/GIF hoặc video MP4/WEBM/MOV.', [], 422);
        }

        return $this->persist($file, $kind, $mime, $extension, $size, [
            'uploaded_by_type' => AfterSaleEvidence::UPLOADER_CUSTOMER,
            'uploaded_by_id' => $customerId,
            'customer_id' => $customerId,
        ]);
    }

    public function storeMerchantReceipt(UploadedFile $file, int $userId): AfterSaleEvidence
    {
        $mime = (string) ($file->getMimeType() ?: 'application/octet-stream');
        $size = (int) $file->getSize();

        if (! isset(self::RECEIPT_MIMES[$mime])) {
            throw new CheckoutException('evidence_type_not_allowed', 'Chứng từ chuyển khoản chỉ nhận ảnh JPG/PNG/WEBP hoặc PDF.', [], 422);
        }

        if ($size > self::RECEIPT_MAX_BYTES) {
            throw new CheckoutException('evidence_too_large', 'Chứng từ chuyển khoản tối đa 5 MB.', ['max_bytes' => self::RECEIPT_MAX_BYTES], 422);
        }

        return $this->persist($file, AfterSaleEvidence::KIND_REFUND_RECEIPT, $mime, self::RECEIPT_MIMES[$mime], $size, [
            'uploaded_by_type' => AfterSaleEvidence::UPLOADER_MERCHANT,
            'uploaded_by_id' => $userId,
            'customer_id' => null,
        ]);
    }

    /**
     * @param  array<int, int>  $ids
     * @return array<int, AfterSaleEvidence>
     */
    public function attachToRequest(array $ids, AfterSaleRequest $request, int $customerId): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));

        if ($ids === []) {
            return [];
        }

        $evidence = AfterSaleEvidence::query()
            ->whereIn('id', $ids)
            ->lockForUpdate()
            ->get();

        if ($evidence->count() !== count($ids)) {
            throw new CheckoutException('invalid_evidence', 'Minh chứng không tồn tại hoặc không thuộc về bạn.', [], 422);
        }

        $images = 0;
        $videos = 0;

        foreach ($evidence as $item) {
            if ($item->uploaded_by_type !== AfterSaleEvidence::UPLOADER_CUSTOMER
                || (int) $item->customer_id !== $customerId
                || $item->after_sale_request_id !== null
                || ! in_array($item->kind, [AfterSaleEvidence::KIND_IMAGE, AfterSaleEvidence::KIND_VIDEO], true)) {
                throw new CheckoutException('invalid_evidence', 'Minh chứng không hợp lệ để đính kèm yêu cầu.', [], 422);
            }

            if ($item->kind === AfterSaleEvidence::KIND_IMAGE) {
                $images++;
            } else {
                $videos++;
            }
        }

        if ($images > 5 || $videos > 1) {
            throw new CheckoutException('evidence_limit_exceeded', 'Tối đa 5 hình ảnh và 1 video minh chứng cho mỗi yêu cầu.', [
                'images' => $images,
                'videos' => $videos,
            ], 422);
        }

        $attached = [];

        foreach ($evidence as $item) {
            $item->update(['after_sale_request_id' => $request->id]);
            $attached[] = $item;
        }

        return $attached;
    }

    public function attachReceipt(int $evidenceId, AfterSaleRequest $request): AfterSaleEvidence
    {
        $evidence = AfterSaleEvidence::query()->lockForUpdate()->find($evidenceId);

        if ($evidence === null
            || $evidence->kind !== AfterSaleEvidence::KIND_REFUND_RECEIPT
            || $evidence->uploaded_by_type !== AfterSaleEvidence::UPLOADER_MERCHANT
            || ($evidence->after_sale_request_id !== null && (int) $evidence->after_sale_request_id !== (int) $request->id)) {
            throw new CheckoutException('invalid_transfer_receipt', 'Chứng từ chuyển khoản không hợp lệ hoặc đã được sử dụng.', [], 422);
        }

        if ($evidence->after_sale_request_id === null) {
            $evidence->update(['after_sale_request_id' => $request->id]);
        }

        return $evidence;
    }

    public function customerCanAccess(AfterSaleEvidence $evidence, int $customerId): bool
    {
        if ($evidence->uploaded_by_type === AfterSaleEvidence::UPLOADER_CUSTOMER
            && (int) $evidence->customer_id === $customerId) {
            return true;
        }

        if ($evidence->after_sale_request_id === null) {
            return false;
        }

        $ownerId = AfterSaleRequest::query()->whereKey($evidence->after_sale_request_id)->value('customer_id');

        return $ownerId !== null && (int) $ownerId === $customerId;
    }

    public function merchantCanView(AfterSaleEvidence $evidence, bool $isOwner): bool
    {
        if ($evidence->kind === AfterSaleEvidence::KIND_REFUND_RECEIPT) {
            return $isOwner && ($evidence->uploaded_by_type === AfterSaleEvidence::UPLOADER_MERCHANT
                || $evidence->after_sale_request_id !== null);
        }

        return $evidence->after_sale_request_id !== null;
    }

    public function uploadMetadata(AfterSaleEvidence $evidence): array
    {
        return [
            ...$this->metadataFields($evidence),
            'created_at' => $evidence->created_at?->toIso8601String(),
        ];
    }

    private function metadataFields(AfterSaleEvidence $evidence): array
    {
        return [
            'id' => (int) $evidence->id,
            'kind' => (string) $evidence->kind,
            'mime_type' => (string) $evidence->mime_type,
            'size_bytes' => (int) $evidence->size_bytes,
            'original_name' => $evidence->original_name,
        ];
    }

    public function present(AfterSaleEvidence $evidence, string $viewerType): array
    {
        return [
            ...$this->metadataFields($evidence),
            'url' => $viewerType === 'customer'
                ? '/api/customer/after-sales/evidence/'.$evidence->id
                : '/api/admin/after-sales/evidence/'.$evidence->id,
            'created_at' => $evidence->created_at?->toIso8601String(),
        ];
    }

    public function stream(AfterSaleEvidence $evidence): Response
    {
        $disk = Storage::disk($evidence->disk);

        if (! $disk->exists($evidence->path)) {
            abort(404);
        }

        $contents = $disk->get($evidence->path);
        $filename = basename((string) ($evidence->original_name ?? ('evidence-'.$evidence->id)));
        $safe = preg_replace('/["\r\n\\\\]/', '_', $filename) ?: 'evidence';

        return response($contents, 200, [
            'Content-Type' => $evidence->mime_type,
            'Content-Disposition' => 'inline; filename="'.$safe.'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function persist(UploadedFile $file, string $kind, string $mime, string $extension, int $size, array $attributes): AfterSaleEvidence
    {
        $directory = 'tenants/'.(tenant('id') ?? 'central').'/after-sales/'.now()->format('Y/m');
        $name = Str::uuid().'.'.$extension;
        $path = $file->storeAs($directory, $name, 'local');

        if ($path === false) {
            throw new CheckoutException('evidence_store_failed', 'Không lưu được tệp minh chứng.', [], 500);
        }

        return AfterSaleEvidence::create(array_merge([
            'kind' => $kind,
            'disk' => 'local',
            'path' => $path,
            'mime_type' => $mime,
            'size_bytes' => $size,
            'original_name' => mb_substr((string) $file->getClientOriginalName(), 0, 200),
        ], $attributes));
    }
}
