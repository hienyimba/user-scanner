<?php

declare(strict_types=1);

namespace App\Services\Scanner;

use Illuminate\Support\Facades\Cache;

final class OxylabsGatewayTrial
{
    public const HOST = 'disp.oxylabs.io';
    public const HEALTHY_CANDIDATES = ['79.127.200.10', '79.127.200.15'];
    public const CACHE_KEY = 'scanner:oxylabs-gateway-trial:v1';

    /** Only replace the HTTP proxy's wire address. The lease still identifies the original hostname and port. */
    public static function wireProxy(string $proxy): string
    {
        $authority = '~^http://(?:[^/?#]*@)?('.preg_quote(self::HOST, '~').')(?::[0-9]+)?(?:[/?#]|$)~i';
        if (! preg_match($authority, $proxy, $match, PREG_OFFSET_CAPTURE)) {
            return $proxy;
        }

        $current = Cache::store('file')->get(self::CACHE_KEY, []);
        $addresses = is_array($current) ? array_intersect(self::HEALTHY_CANDIDATES, $current) : [];

        return $addresses === [] ? $proxy
            : substr_replace($proxy, $addresses[array_rand($addresses)], $match[1][1], strlen(self::HOST));
    }

    /** Publish only addresses still in DNS and reachable. Never extend a DNS answer or the trial deadline. */
    public static function refresh(array $records, callable $reachable, int $deadline): int
    {
        $now = now()->timestamp;
        $expires = min($deadline, $now + 30);
        $addresses = [];
        foreach ($records as $record) {
            $recordExpires = $now + (int) ($record['ttl'] ?? 0);
            if (($record['type'] ?? null) === 'CNAME') {
                $expires = min($expires, $recordExpires);
            }
            $ip = $record['ip'] ?? null;
            if ($recordExpires > $now && in_array($ip, self::HEALTHY_CANDIDATES, true) && $reachable($ip)) {
                $expires = min($expires, $recordExpires);
                $addresses[] = $ip;
            }
        }

        $seconds = $expires - now()->timestamp;
        $cache = Cache::store('file');
        if ($seconds <= 0 || $addresses === []) {
            $cache->forget(self::CACHE_KEY);

            return 0;
        }
        if (! $cache->put(self::CACHE_KEY, $addresses, $seconds)) {
            throw new \RuntimeException('Could not publish the gateway trial to the local cache.');
        }

        return $seconds;
    }
}
