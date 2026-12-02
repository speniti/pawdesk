<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class MagicLinkService
{
    public const int TTL_MINUTES = 15;

    public function consume(string $token): ?User
    {
        // Il pull su store database non è atomico: il lock chiude la race del
        // double-consume (due tab sullo stesso link, #76). Il secondo concorrente
        // attende, trova il token già estratto e riceve null — identico a
        // "link già usato", messaggio neutro a valle.
        $lock = Cache::lock('magic-link:consume:'.hash('sha256', $token), 5);

        try {
            return $lock->block(3, function () use ($token): ?User {
                if (! $userId = Cache::pull($this->cacheKey($token))) {
                    return null;
                }

                return User::find($userId);
            });
        } catch (LockTimeoutException) {
            return null;
        }
    }

    public function issueLink(User $user): string
    {
        $token = Str::random(64);

        Cache::put(
            $this->cacheKey($token),
            $user->id, now()->addMinutes(self::TTL_MINUTES)
        );

        return route(Filament::getDefaultPanel()->generateRouteName('auth.magic-link.verify'), $token);
    }

    public function isValid(string $token): bool
    {
        return Cache::has($this->cacheKey($token));
    }

    public function resolve(string $token): ?User
    {
        $userId = Cache::get($this->cacheKey($token));

        return is_int($userId) ? User::find($userId) : null;
    }

    private function cacheKey(string $token): string
    {
        return 'magic-link:token:'.hash('sha256', $token);
    }
}
