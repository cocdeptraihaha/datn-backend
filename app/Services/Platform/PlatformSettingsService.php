<?php

namespace App\Services\Platform;

use App\Models\PlatformSetting;
use App\Models\PlatformSettingHistory;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class PlatformSettingsService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @return array<string, array<string, mixed>>
     */
    public function definitions(): array
    {
        return (array) config('platform.settings', []);
    }

    public function get(string $key, mixed $fallback = null): mixed
    {
        $definition = $this->definitions()[$key] ?? null;

        if ($definition === null) {
            return $fallback;
        }

        $row = PlatformSetting::query()->where('key', $key)->first();

        if ($row === null) {
            return array_key_exists('default', $definition) ? $definition['default'] : $fallback;
        }

        return $this->decodeValue($definition, $row->value);
    }

    /**
     * @return array<string, mixed>
     */
    public function publicSettings(): array
    {
        $out = [];

        foreach ($this->definitions() as $key => $definition) {
            $value = $this->get($key);
            $secret = (bool) ($definition['secret'] ?? false);
            $hasValue = $value !== null && $value !== '';

            $out[$key] = [
                'value' => $secret && $hasValue ? $this->audit->redacted() : $value,
                'has_value' => $hasValue,
                'is_secret' => $secret,
                'type' => $definition['type'] ?? 'string',
            ];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    public function update(array $settings, User $actor, ?string $reason = null): array
    {
        if ($settings === []) {
            throw ValidationException::withMessages(['settings' => ['Không có cấu hình nào để cập nhật.']]);
        }

        foreach ($settings as $key => $value) {
            if (! array_key_exists($key, $this->definitions())) {
                throw ValidationException::withMessages(["settings.{$key}" => ["Cấu hình [{$key}] không được phép."]]);
            }

            $this->validateValue($key, $this->definitions()[$key], $value);
        }

        $changes = [];

        foreach ($settings as $key => $value) {
            $definition = $this->definitions()[$key];
            $secret = (bool) ($definition['secret'] ?? false);

            if ($secret && $value === $this->audit->redacted()) {
                continue;
            }

            $oldRaw = $this->get($key);
            $oldEncoded = $this->encodeForStorage($definition, $oldRaw);
            $newEncoded = $this->encodeForStorage($definition, $value);

            $row = PlatformSetting::query()->firstOrNew(['key' => $key]);
            $row->value = $newEncoded;
            $row->is_secret = $secret;
            $row->updated_by = $actor->id;
            $row->save();

            PlatformSettingHistory::create([
                'key' => $key,
                'old_value' => $oldEncoded,
                'new_value' => $newEncoded,
                'is_secret' => $secret,
                'actor_id' => $actor->id,
                'reason' => $reason,
                'created_at' => now(),
            ]);

            $changes[$key] = [
                'before' => $secret ? $this->audit->redacted() : $oldRaw,
                'after' => $secret ? $this->audit->redacted() : $value,
            ];
        }

        $this->audit->record($actor, 'settings.updated', 'platform_settings', null, 'success', $reason, $changes);

        return $this->publicSettings();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function history(): array
    {
        return PlatformSettingHistory::query()
            ->orderByDesc('id')
            ->get()
            ->map(fn (PlatformSettingHistory $entry) => [
                'id' => $entry->id,
                'key' => $entry->key,
                'old_value' => $this->publicHistoryValue($entry->key, $entry->is_secret, $entry->old_value),
                'new_value' => $this->publicHistoryValue($entry->key, $entry->is_secret, $entry->new_value),
                'is_secret' => $entry->is_secret,
                'actor_id' => $entry->actor_id,
                'reason' => $entry->reason,
                'created_at' => $entry->created_at?->toIso8601String(),
            ])
            ->all();
    }

    public function restore(int $historyId, User $actor, ?string $reason = null): array
    {
        $entry = PlatformSettingHistory::query()->findOrFail($historyId);
        $definition = $this->definitions()[$entry->key] ?? null;

        if ($definition === null) {
            throw ValidationException::withMessages(['history' => ['Cấu hình gốc không còn tồn tại.']]);
        }

        $target = $this->decodeValue($definition, $entry->old_value);
        $current = $this->get($entry->key);
        $secret = (bool) ($definition['secret'] ?? false);

        $row = PlatformSetting::query()->firstOrNew(['key' => $entry->key]);
        $row->value = $entry->old_value;
        $row->is_secret = $secret;
        $row->updated_by = $actor->id;
        $row->save();

        PlatformSettingHistory::create([
            'key' => $entry->key,
            'old_value' => $this->encodeForStorage($definition, $current),
            'new_value' => $entry->old_value,
            'is_secret' => $secret,
            'actor_id' => $actor->id,
            'reason' => $reason ?? "Khôi phục lịch sử #{$entry->id}",
            'created_at' => now(),
        ]);

        $this->audit->record(
            $actor,
            'settings.restored',
            'platform_settings',
            $entry->key,
            'success',
            $reason,
            ['restored_from' => $entry->id, 'before' => $secret ? $this->audit->redacted() : $current, 'after' => $secret ? $this->audit->redacted() : $target],
        );

        return $this->publicSettings();
    }

    /**
     * @return array{enabled: bool, scopes: array<int, string>, message: string}
     */
    public function maintenance(): array
    {
        $value = $this->get('platform.maintenance');

        return [
            'enabled' => (bool) ($value['enabled'] ?? false),
            'scopes' => array_values((array) ($value['scopes'] ?? [])),
            'message' => (string) ($value['message'] ?? 'Hệ thống đang bảo trì.'),
        ];
    }

    public function maintenanceEnabledFor(string $scope): bool
    {
        $maintenance = $this->maintenance();

        return $maintenance['enabled'] && in_array($scope, $maintenance['scopes'], true);
    }

    public function supportEmail(): string
    {
        $value = $this->get('platform.support_email');

        return is_string($value) && $value !== '' ? $value : 'support@tenantify.local';
    }

    public function sendTestEmail(string $email, User $actor): void
    {
        try {
            Mail::raw(
                'Email thử nghiệm từ '.($this->get('platform.name') ?: 'Tenantify').".\nThời gian: ".now()->toIso8601String(),
                function ($message) use ($email) {
                    $message->to($email)->subject('Tenantify — Email thử nghiệm cấu hình');
                },
            );
        } catch (Throwable $exception) {
            $this->audit->record($actor, 'settings.test_email', null, null, 'failed', null, ['to' => $email], ['error' => $exception->getMessage()]);

            throw new RuntimeException('Không gửi được email thử nghiệm: '.$exception->getMessage(), 0, $exception);
        }

        $this->audit->record($actor, 'settings.test_email', null, null, 'success', null, ['to' => $email]);
    }

    private function validateValue(string $key, array $definition, mixed $value): void
    {
        $type = $definition['type'] ?? 'string';

        $fail = fn (string $message) => throw ValidationException::withMessages(["settings.{$key}" => [$message]]);

        if ($type === 'string') {
            if ($value !== null && ! is_string($value)) {
                $fail('Giá trị phải là chuỗi.');
            }

            if (is_string($value) && isset($definition['max']) && mb_strlen($value) > (int) $definition['max']) {
                $fail('Giá trị vượt quá độ dài cho phép.');
            }
        } elseif ($type === 'email') {
            if (! is_string($value) || filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
                $fail('Email không hợp lệ.');
            }
        } elseif ($type === 'maintenance') {
            if (! is_array($value)) {
                $fail('Cấu hình bảo trì phải là object.');
            }

            if (array_key_exists('enabled', $value) && ! is_bool($value['enabled'])) {
                $fail('enabled phải là boolean.');
            }

            if (isset($value['scopes'])) {
                if (! is_array($value['scopes']) || array_diff($value['scopes'], ['storefront', 'merchant_admin']) !== []) {
                    $fail('scopes chỉ gồm storefront và merchant_admin.');
                }
            }

            if (isset($value['message']) && (! is_string($value['message']) || mb_strlen($value['message']) > 500)) {
                $fail('message phải là chuỗi tối đa 500 ký tự.');
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function encodeForStorage(array $definition, mixed $value): array
    {
        if ((bool) ($definition['secret'] ?? false)) {
            return ['ciphertext' => Crypt::encryptString((string) json_encode($value))];
        }

        return ['value' => $value];
    }

    private function decodeValue(array $definition, mixed $stored): mixed
    {
        if (! is_array($stored)) {
            return array_key_exists('default', $definition) ? $definition['default'] : null;
        }

        if ((bool) ($definition['secret'] ?? false)) {
            if (! isset($stored['ciphertext'])) {
                return null;
            }

            $decoded = json_decode(Crypt::decryptString((string) $stored['ciphertext']), true);

            return $decoded;
        }

        return array_key_exists('value', $stored) ? $stored['value'] : null;
    }

    private function publicHistoryValue(string $key, bool $secret, mixed $stored): mixed
    {
        if ($secret) {
            return $this->audit->redacted();
        }

        $definition = $this->definitions()[$key] ?? ['type' => 'string'];

        return $this->decodeValue($definition, $stored);
    }
}
