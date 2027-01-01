<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UsedUsername extends Model
{
    protected $fillable = [
        'username',
        'user_id',
    ];

    /**
     * Normalize a username for case-insensitive storage and comparison.
     */
    public static function normalize(?string $username): ?string
    {
        if ($username === null) {
            return null;
        }

        $normalized = strtolower(trim($username));

        return $normalized === '' ? null : $normalized;
    }

    /**
     * Return true if the username is already taken by another user OR was
     * previously used by any account (including deleted accounts or prior usernames).
     */
    public static function isUnavailable(?string $username, ?int $ignoreUserId = null): bool
    {
        $normalized = self::normalize($username);
        if ($normalized === null) {
            return false;
        }

        $activeUserQuery = User::withoutGlobalScopes()
            ->whereRaw('LOWER(username) = ?', [$normalized]);
        if ($ignoreUserId !== null) {
            $activeUserQuery->where('id', '!=', $ignoreUserId);
        }
        if ($activeUserQuery->exists()) {
            return true;
        }

        $historyQuery = self::query()->where('username', $normalized);
        if ($ignoreUserId !== null) {
            // Only the user who CURRENTLY holds this username can keep it.
            // Any vacated/deleted username has user_id = null and stays blocked for everyone.
            $historyQuery->where(function ($q) use ($ignoreUserId) {
                $q->whereNull('user_id')->orWhere('user_id', '!=', $ignoreUserId);
            });
        }

        return $historyQuery->exists();
    }

    /**
     * Permanently record a claimed username for a user, and detach user_id from
     * any previous username they held so the old username cannot be reused.
     */
    public static function claim(?string $username, int $userId): void
    {
        $normalized = self::normalize($username);

        // Detach any old usernames previously held by this user (keep rows so they remain permanently blocked)
        self::query()
            ->where('user_id', $userId)
            ->when($normalized !== null, fn ($q) => $q->where('username', '!=', $normalized))
            ->update(['user_id' => null]);

        if ($normalized === null) {
            return;
        }

        $existing = self::query()->where('username', $normalized)->first();
        if ($existing) {
            if ($existing->user_id !== $userId) {
                $existing->update(['user_id' => $userId]);
            }
            return;
        }

        self::query()->create([
            'username' => $normalized,
            'user_id'  => $userId,
        ]);
    }

    /**
     * Detach user ownership when a user is deleted while keeping every
     * previously used username permanently reserved.
     */
    public static function releaseOwner(int $userId): void
    {
        self::query()
            ->where('user_id', $userId)
            ->update(['user_id' => null]);
    }
}
