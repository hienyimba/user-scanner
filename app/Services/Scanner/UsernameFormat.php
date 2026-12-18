<?php

declare(strict_types=1);

namespace App\Services\Scanner;

use App\Contracts\ValidatorContract;
use App\DTO\ScanResult;

final class UsernameFormat
{
    public static function unsupported(string $mode, string $key, string $target): bool
    {
        if ($mode !== 'username') {
            return false;
        }

        return match ($key) {
            'x' => preg_match('/\A[A-Za-z0-9_]{1,15}\z/', $target) !== 1,
            'px500' => preg_match('/\A[\p{L}\p{N}_]+\z/u', $target) !== 1,
            // Only exclude the punctuation these connectors consistently reject.
            'medal', 'donatealerts', 'chaturbate' => strpbrk($target, '.-') !== false,
            'pedsovet', 'livejasmin', 'xhamster' => str_contains($target, '.'),
            default => false,
        };
    }

    public static function rejection(ValidatorContract $validator, string $target): ?ScanResult
    {
        if (! self::unsupported($validator->mode(), $validator->key(), $target)) {
            return null;
        }

        return new ScanResult($target, $validator->category(), $validator->siteName(), $validator->siteUrl(),
            'Skipped', 'Unsupported username format', mode: $validator->mode(), key: $validator->key());
    }
}
