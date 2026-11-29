<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Nguồn duy nhất cho các nhóm quyền staff và việc quy đổi nhóm -> permission.
 *
 * Nhóm được khai báo trong `config/tenant_permissions.php` và chỉ chứa
 * permission nằm trong allowlist `staff`. Nhờ vậy không thể cấp quyền tuỳ ý
 * hay vượt phạm vi staff qua API mời/ cập nhật.
 */
class StaffPermissionCatalog
{
    /**
     * @return array<string, array{label: string, permissions: array<int, string>}>
     */
    public static function groups(): array
    {
        return (array) config('tenant_permissions.staff_groups', []);
    }

    /**
     * @return array<int, string>
     */
    public static function groupKeys(): array
    {
        return array_keys(self::groups());
    }

    /**
     * Quy đổi danh sách nhóm đã chọn thành tập permission tường minh.
     * Ném lỗi khi gặp nhóm không tồn tại để chặn cấp quyền tuỳ ý.
     *
     * @param  array<int, string>  $groupKeys
     * @return array<int, string>
     */
    public static function permissionsForGroups(array $groupKeys): array
    {
        $groups = self::groups();
        $permissions = [];

        foreach ($groupKeys as $key) {
            if (! isset($groups[$key])) {
                throw new InvalidArgumentException("Unknown staff permission group [{$key}].");
            }

            foreach ($groups[$key]['permissions'] as $permission) {
                $permissions[$permission] = true;
            }
        }

        return array_keys($permissions);
    }

    /**
     * Suy ra các nhóm đang được cấp từ một tập permission tường minh.
     * Trả `null` khi membership không có phạm vi tường minh (legacy).
     *
     * @param  array<int, string>|null  $permissions
     * @return array<int, string>|null
     */
    public static function groupsForPermissions(?array $permissions): ?array
    {
        if ($permissions === null) {
            return null;
        }

        $granted = array_flip($permissions);
        $groupKeys = [];

        foreach (self::groups() as $key => $group) {
            foreach ($group['permissions'] as $permission) {
                if (isset($granted[$permission])) {
                    $groupKeys[] = $key;
                    break;
                }
            }
        }

        return $groupKeys;
    }

    /**
     * Nhãn tiếng Việt của các nhóm tương ứng với tập permission.
     *
     * @param  array<int, string>|null  $permissions
     * @return array<int, string>
     */
    public static function labelsForPermissions(?array $permissions): array
    {
        $groups = self::groups();
        $labels = [];

        foreach (self::groupsForPermissions($permissions) ?? [] as $key) {
            if (isset($groups[$key]['label'])) {
                $labels[] = $groups[$key]['label'];
            }
        }

        return $labels;
    }
}
