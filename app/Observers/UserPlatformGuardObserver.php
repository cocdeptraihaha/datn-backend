<?php

namespace App\Observers;

use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Keeps is_super_admin truthful with platform_role and blocks demoting or
 * locking the last active super admin through any path (API or Filament).
 */
class UserPlatformGuardObserver
{
    public function saving(User $user): void
    {
        $role = $user->platform_role;

        if ($role === 'super_admin') {
            $user->is_super_admin = true;
        } elseif ($role !== null) {
            $user->is_super_admin = false;
        }
    }

    public function updating(User $user): void
    {
        $originalRole = $user->getOriginal('platform_role');
        $wasSuper = (bool) $user->getOriginal('is_super_admin')
            && ($originalRole === null || $originalRole === 'super_admin');

        if (! $wasSuper) {
            return;
        }

        $newSuper = (bool) $user->is_super_admin
            && ($user->platform_role === null || $user->platform_role === 'super_admin');
        $wasLocked = $user->getOriginal('locked_at') !== null;
        $newLocked = $user->locked_at !== null;
        $beingLockedNow = ! $wasLocked && $newLocked;

        if ($newSuper && ! $beingLockedNow) {
            return;
        }

        $anotherActiveSuperAdmin = User::query()
            ->whereKeyNot($user->getKey())
            ->whereNull('locked_at')
            ->where(function ($query) {
                $query->where('platform_role', 'super_admin')
                    ->orWhere(function ($inner) {
                        $inner->whereNull('platform_role')->where('is_super_admin', true);
                    });
            })
            ->exists();

        if (! $anotherActiveSuperAdmin) {
            throw ValidationException::withMessages([
                'user' => ['Không thể hạ hoặc khóa super admin đang hoạt động cuối cùng.'],
            ]);
        }
    }
}
