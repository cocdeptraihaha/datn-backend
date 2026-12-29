<?php

namespace App\Services\Ai;

use App\Models\CustomerAccount;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * A short-lived, encrypted, server-issued receipt for the last search scope and result list.
 * An empty result list preserves only the scope, never previous product IDs.
 * No transcript, account attributes, price snapshots or server-side session
 * records are stored. Product IDs are resolved afresh by the storefront.
 */
final class AiStorefrontContext
{
    public const TTL_SECONDS = 900;

    public const MAX_TOKEN_LENGTH = 4096;

    public const MAX_RESULTS = 8;

    public function __construct(private readonly AiGuard $guard) {}

    public function actor(Request $request): string
    {
        if ($request->bearerToken() === null) {
            return 'guest';
        }

        $account = $request->user('sanctum');
        abort_if($account === null, 401, 'Unauthenticated.');
        abort_unless($account instanceof CustomerAccount, 403, 'Forbidden.');

        $token = $this->persistedToken($account->currentAccessToken());
        $abilities = $token->abilities ?? [];
        abort_unless(in_array('customer', $abilities, true) && in_array('tenant:'.(string) tenant('id'), $abilities, true), 403, 'Forbidden.');

        // Token identity (not the raw token, name, email or customer number).
        // A different or refreshed login session cannot reuse this receipt.
        return 'customer:'.hash('sha256', (string) $account->getAuthIdentifier().':'.(string) $token->getKey());
    }

    /** Reject transient cookie/session tokens even if the trait's PHPDoc says PersonalAccessToken. */
    private function persistedToken(mixed $token): PersonalAccessToken
    {
        abort_unless($token instanceof PersonalAccessToken, 403, 'Forbidden.');

        return $token;
    }

    /**
     * @param  array<int, int>  $ids
     * @param  array{min_price:?int,max_price:?int,min_exclusive:bool,max_exclusive:bool}  $budget
     */
    public function issue(string $session, string $actor, array $ids, string $query, array $budget, ?int $categoryId = null): ?string
    {
        $ids = array_values(array_unique($ids));
        if (! $this->validIds($ids) || ! $this->validQuery($query) || ! AiStorefrontBudget::validFilter($budget) || ($categoryId !== null && $categoryId <= 0)) {
            return null;
        }

        return Crypt::encryptString(json_encode([
            'v' => 1,
            'tenant' => (string) tenant('id'),
            'session' => $session,
            'actor' => $actor,
            'expires' => now()->timestamp + self::TTL_SECONDS,
            'ids' => $ids,
            'query' => $query,
            'budget' => $budget,
            'category_id' => $categoryId,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Unrecognized, tampered, wrong-tenant/account/session or expired
     * receipts are treated as missing context, never trusted as IDs.
     *
     * @return array{ids: array<int, int>, query: string, budget: array{min_price:?int,max_price:?int,min_exclusive:bool,max_exclusive:bool}, category_id:?int}|null
     */
    public function read(?string $receipt, string $session, string $actor): ?array
    {
        if ($receipt === null || $receipt === '' || strlen($receipt) > self::MAX_TOKEN_LENGTH) {
            return null;
        }

        try {
            $data = json_decode(Crypt::decryptString($receipt), true, 8, JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            return null;
        }

        if (! is_array($data) || ($data['v'] ?? null) !== 1
            || ($data['tenant'] ?? null) !== (string) tenant('id')
            || ($data['session'] ?? null) !== $session
            || ($data['actor'] ?? null) !== $actor
            || ! is_int($data['expires'] ?? null)
            || $data['expires'] <= now()->timestamp
            || $data['expires'] > now()->timestamp + self::TTL_SECONDS
            || ! $this->validIds($data['ids'] ?? null)
            || ! $this->validQuery($data['query'] ?? null)
            || ! array_key_exists('budget', $data)
            || (($data['category_id'] ?? null) !== null && (! is_int($data['category_id']) || $data['category_id'] <= 0))) {
            return null;
        }

        // Previously issued max-only receipts can still be read safely.
        $budget = $data['budget'];
        if ($budget === null) {
            $budget = AiStorefrontBudget::filter();
        } elseif (is_array($budget) && count($budget) === 2 && is_int($budget['amount'] ?? null) && is_bool($budget['exclusive'] ?? null)) {
            $budget = AiStorefrontBudget::filter(null, $budget['amount'], false, $budget['exclusive']);
        }
        if (! AiStorefrontBudget::validFilter($budget)) {
            return null;
        }

        return ['ids' => $data['ids'], 'query' => $data['query'], 'budget' => $budget, 'category_id' => $data['category_id'] ?? null];
    }

    private function validIds(mixed $ids): bool
    {
        if (! is_array($ids) || ! array_is_list($ids) || count($ids) > self::MAX_RESULTS) {
            return false;
        }

        foreach ($ids as $id) {
            if (! is_int($id) || $id <= 0) {
                return false;
            }
        }

        return count(array_unique($ids)) === count($ids);
    }

    private function validQuery(mixed $query): bool
    {
        return is_string($query) && mb_strlen($query) <= 200
            && ($query === '' || $this->guard->fieldIsSafe($query));
    }
}
