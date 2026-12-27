<?php

namespace App\Services\Platform;

use App\Models\PlatformSetting;
use App\Models\PlatformSettingHistory;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;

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
        if (! array_key_exists('platform.maintenance', $settings)) {
            return $this->writeSettings($settings, $actor, $reason);
        }

        return $this->withMaintenanceLock($actor, function () use ($settings, $actor, $reason): array {
            $command = $settings['platform.maintenance'];

            // Turning off is global: ignore the client's draft and preserve the applied configuration.
            if (is_array($command) && ($command['enabled'] ?? null) === false) {
                $settings['platform.maintenance'] = array_replace($this->maintenance(), ['enabled' => false]);
            }

            return $this->writeSettings($settings, $actor, $reason);
        });
    }

    /** @param array<string, mixed> $settings */
    private function writeSettings(array $settings, User $actor, ?string $reason): array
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
            if ($this->sameValue($key, $oldRaw, $value)) {
                continue;
            }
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
            ->addSelect([
                'actor_name' => User::query()
                    ->select('name')
                    ->whereColumn('users.id', 'platform_setting_histories.actor_id')
                    ->limit(1),
            ])
            ->whereIn('key', array_keys($this->definitions()))
            ->orderByDesc('id')
            ->get()
            ->map(fn (PlatformSettingHistory $entry) => [
                'id' => $entry->id,
                'key' => $entry->key,
                'old_value' => $this->publicHistoryValue($entry->key, $entry->is_secret, $entry->old_value),
                'new_value' => $this->publicHistoryValue($entry->key, $entry->is_secret, $entry->new_value),
                'is_secret' => $entry->is_secret,
                'actor_id' => $entry->actor_id,
                'actor_name' => $entry->getAttribute('actor_name'),
                'reason' => $entry->reason,
                'created_at' => $entry->created_at?->toIso8601String(),
            ])
            ->all();
    }

    public function restore(int $historyId, User $actor, ?string $reason = null): array
    {
        $entry = PlatformSettingHistory::query()->findOrFail($historyId);
        if ($entry->key === 'platform.maintenance') {
            return $this->withMaintenanceLock($actor, fn (): array => $this->restoreEntry($entry, $actor, $reason));
        }

        return $this->restoreEntry($entry, $actor, $reason);
    }

    private function restoreEntry(PlatformSettingHistory $entry, User $actor, ?string $reason): array
    {
        $definition = $this->definitions()[$entry->key] ?? null;

        if ($definition === null) {
            throw ValidationException::withMessages(['history' => ['Cấu hình gốc không còn tồn tại.']]);
        }

        $target = $this->decodeValue($definition, $entry->old_value);
        if ($entry->key === 'platform.maintenance') {
            $this->validateValue($entry->key, $definition, $target);
        }

        $current = $this->get($entry->key);
        if ($this->sameValue($entry->key, $current, $target)) {
            return $this->publicSettings();
        }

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

        if (is_string($value) && filter_var($value, FILTER_VALIDATE_EMAIL) !== false) {
            return $value;
        }

        $default = $this->definitions()['platform.support_email']['default'] ?? '';

        return is_string($default) ? $default : '';
    }

    /** @param Closure(): array $write */
    private function withMaintenanceLock(User $actor, Closure $write): array
    {
        $key = 'platform.maintenance';
        $definition = $this->definitions()[$key];

        return (new PlatformSetting)->getConnection()->transaction(function () use ($key, $definition, $actor, $write): array {
            // A new deployment can still be using the config default (no row to lock).
            PlatformSetting::query()->firstOrCreate(['key' => $key], [
                'value' => $this->encodeForStorage($definition, $definition['default']),
                'is_secret' => false,
                'updated_by' => $actor->id,
            ]);
            PlatformSetting::query()->where('key', $key)->lockForUpdate()->firstOrFail();

            return $write();
        }, 3);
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
            if (! is_array($value) || ! is_bool($value['enabled'] ?? null)
                || array_diff(array_keys($value), ['enabled', 'scopes', 'message']) !== []) {
                $fail('Cấu hình bảo trì không hợp lệ.');
            }

            $scopes = $value['scopes'] ?? [];
            if (! is_array($scopes) || ! array_is_list($scopes) || ($value['enabled'] && $scopes === [])) {
                $fail('Vui lòng chọn phạm vi bảo trì.');
            }
            foreach ($scopes as $scope) {
                if (! in_array($scope, ['storefront', 'merchant_admin'], true)) {
                    $fail('Phạm vi bảo trì không hợp lệ.');
                }
            }

            if (isset($value['message']) && (! is_string($value['message']) || mb_strlen($value['message']) > 500)) {
                $fail('Thông báo bảo trì tối đa 500 ký tự.');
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

    private function sameValue(string $key, mixed $a, mixed $b): bool
    {
        if ($key === 'platform.maintenance' && is_array($a) && is_array($b)) {
            if (isset($a['scopes']) && is_array($a['scopes'])) {
                $a['scopes'] = array_unique($a['scopes']);
                sort($a['scopes']);
            }

            if (isset($b['scopes']) && is_array($b['scopes'])) {
                $b['scopes'] = array_unique($b['scopes']);
                sort($b['scopes']);
            }

            ksort($a);
            ksort($b);
        }

        return $a === $b;
    }
}
