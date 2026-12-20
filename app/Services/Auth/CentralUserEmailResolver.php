<?php

namespace App\Services\Auth;

use App\Models\User;

class CentralUserEmailResolver
{
    public function resolve(string $email): ?User
    {
        $trimmed = trim($email);
        $normalized = mb_strtolower($trimmed);

        if ($normalized === '') {
            return null;
        }

        $candidates = User::query()
            ->whereRaw('LOWER(TRIM(email)) = ?', [$normalized])
            ->get();

        if ($candidates->count() <= 1) {
            return $candidates->first();
        }

        $exact = $candidates->filter(
            fn (User $user) => trim((string) $user->email) === $trimmed,
        );

        return $exact->count() === 1 ? $exact->first() : null;
    }
}
