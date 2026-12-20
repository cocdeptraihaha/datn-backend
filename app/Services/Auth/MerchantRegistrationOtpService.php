<?php

namespace App\Services\Auth;

use App\Mail\MerchantRegistrationOtpMail;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Throwable;

class MerchantRegistrationOtpService
{
    private const CODE_TTL_MINUTES = 10;

    private const RESEND_COOLDOWN_SECONDS = 60;

    private const MAX_EMAIL_ATTEMPTS = 5;

    private const MAX_IP_ATTEMPTS = 10;

    private const MAX_SENDS_PER_IP = 20;

    private const IP_WINDOW_SECONDS = 600;

    private const KEY_PREFIX = 'merchant-registration-otp:';

    /**
     * @return array{status: 'sent'|'cooldown'|'ip_limited'|'delivery_failed', retry_after?: int}
     */
    public function send(string $email, string $ip): array
    {
        $email = $this->normalizeEmail($email);
        $ip = $ip !== '' ? $ip : 'unknown';

        return Cache::lock($this->lockKey($email), 10)->block(5, function () use ($email, $ip) {
            $cooldownUntil = Cache::get($this->cooldownKey($email));
            if (is_int($cooldownUntil) && $cooldownUntil > now()->timestamp) {
                return [
                    'status' => 'cooldown',
                    'retry_after' => $cooldownUntil - now()->timestamp,
                ];
            }

            $ipRetryAfter = $this->consumeIpSend($ip);
            if ($ipRetryAfter !== null) {
                return ['status' => 'ip_limited', 'retry_after' => $ipRetryAfter];
            }

            $code = (string) random_int(100000, 999999);
            $recordKey = $this->recordKey($email);

            Cache::put($recordKey, [
                'code_hash' => Hash::make($code),
                'expires_at' => now()->addMinutes(self::CODE_TTL_MINUTES)->timestamp,
                'attempts' => 0,
            ], self::CODE_TTL_MINUTES * 60);

            try {
                Mail::to($email)->send(
                    new MerchantRegistrationOtpMail($email, $code, self::CODE_TTL_MINUTES),
                );
            } catch (Throwable $exception) {
                report($exception);
                Cache::forget($recordKey);
                Cache::forget($this->cooldownKey($email));

                return ['status' => 'delivery_failed'];
            }

            Cache::put(
                $this->cooldownKey($email),
                now()->timestamp + self::RESEND_COOLDOWN_SECONDS,
                self::RESEND_COOLDOWN_SECONDS,
            );

            return ['status' => 'sent'];
        });
    }

    /**
     * @return 'ok'|'invalid_code'|'invalid'|'expired'|'ip_limited'
     */
    public function verify(string $email, string $ip, string $code): string
    {
        $email = $this->normalizeEmail($email);
        $ip = $ip !== '' ? $ip : 'unknown';

        if ($this->ipFailureCount($ip) >= self::MAX_IP_ATTEMPTS) {
            return 'ip_limited';
        }

        $result = Cache::lock($this->lockKey($email), 10)->block(5, function () use ($email, $code) {
            $recordKey = $this->recordKey($email);
            $record = Cache::get($recordKey);

            if (! is_array($record) || ! isset($record['code_hash'], $record['expires_at'])) {
                return 'invalid';
            }

            $now = now()->timestamp;

            if ((int) $record['expires_at'] <= $now) {
                Cache::forget($recordKey);

                return 'expired';
            }

            $attempts = (int) ($record['attempts'] ?? 0);

            if ($attempts >= self::MAX_EMAIL_ATTEMPTS) {
                Cache::forget($recordKey);

                return 'invalid';
            }

            if (! Hash::check($code, (string) $record['code_hash'])) {
                $record['attempts'] = $attempts + 1;
                Cache::put($recordKey, $record, max(1, (int) $record['expires_at'] - $now));

                return 'invalid_code';
            }

            Cache::forget($recordKey);

            return 'ok';
        });

        if ($result !== 'ok') {
            $this->recordIpFailure($ip);
        }

        return $result;
    }

    private function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    private function hashKey(string $value): string
    {
        return hash('sha256', $value);
    }

    private function recordKey(string $email): string
    {
        return self::KEY_PREFIX.'record:'.$this->hashKey($email);
    }

    private function lockKey(string $email): string
    {
        return self::KEY_PREFIX.'lock:'.$this->hashKey($email);
    }

    private function cooldownKey(string $email): string
    {
        return self::KEY_PREFIX.'cooldown:'.$this->hashKey($email);
    }

    private function ipSendKey(string $ip): string
    {
        return self::KEY_PREFIX.'ip-send:'.$this->hashKey($ip);
    }

    private function ipVerifyKey(string $ip): string
    {
        return self::KEY_PREFIX.'ip-verify:'.$this->hashKey($ip);
    }

    private function consumeIpSend(string $ip): ?int
    {
        $key = $this->ipSendKey($ip);

        if (Cache::add($key, 1, self::IP_WINDOW_SECONDS)) {
            return null;
        }

        $count = Cache::increment($key);

        if (! is_int($count)) {
            Cache::add($key, 1, self::IP_WINDOW_SECONDS);

            return null;
        }

        return $count > self::MAX_SENDS_PER_IP ? self::IP_WINDOW_SECONDS : null;
    }

    private function ipFailureCount(string $ip): int
    {
        $count = Cache::get($this->ipVerifyKey($ip), 0);

        return is_int($count) ? $count : 0;
    }

    private function recordIpFailure(string $ip): void
    {
        $key = $this->ipVerifyKey($ip);

        if (Cache::add($key, 1, self::IP_WINDOW_SECONDS)) {
            return;
        }

        if (! is_int(Cache::increment($key))) {
            Cache::add($key, 1, self::IP_WINDOW_SECONDS);
        }
    }
}
