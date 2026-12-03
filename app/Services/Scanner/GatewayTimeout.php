<?php

declare(strict_types=1);

namespace App\Services\Scanner;

use GuzzleHttp\TransferStats;
use Illuminate\Support\Facades\Context;

/** A single validator attempt can make several requests. Keep only the last transfer. */
final class GatewayTimeout
{
    public ?array $details = null;

    public static function middleware(callable $handler): \Closure
    {
        return static function ($request, array $options) use ($handler) {
            $proxy = $options['proxy'] ?? null;
            $observation = Context::getHidden(self::class);
            if (! $observation instanceof self) {
                return $handler($request, $options);
            }
            $observation->details = null;
            if (is_string($proxy) && strtolower((string) parse_url($proxy, PHP_URL_HOST)) === OxylabsGatewayTrial::HOST) {
                $wire = OxylabsGatewayTrial::wireProxy($proxy);
                $options['proxy'] = $wire;
                $previous = $options['on_stats'] ?? null;
                $options['on_stats'] = static function (TransferStats $stats) use ($observation, $wire, $previous) {
                    $observation->record($wire, $stats->getHandlerErrorData(), $stats->getHandlerStats());
                    if ($previous !== null) {
                        $previous($stats);
                    }
                };
            }

            return $handler($request, $options);
        };
    }

    public function record(string $wireProxy, mixed $errno, array $stats): void
    {
        $this->details = null;
        $host = strtolower((string) parse_url($wireProxy, PHP_URL_HOST));
        $pinned = in_array($host, OxylabsGatewayTrial::HEALTHY_CANDIDATES, true);
        if ($errno !== 28 || (! $pinned && $host !== OxylabsGatewayTrial::HOST)) {
            return;
        }

        $peer = $stats['primary_ip'] ?? null;
        // A bypassed proxy can report a destination IP. Only retain known gateway addresses.
        $observed = in_array($peer, [...OxylabsGatewayTrial::HEALTHY_CANDIDATES, '79.127.200.9'], true);
        $this->details = [
            'gateway_ip' => $observed ? $peer : ($pinned ? $host : null),
            'ip_source' => $observed ? 'connected_peer' : ($pinned ? 'selected' : 'unknown'),
            'stage' => match (true) {
                ($stats['starttransfer_time'] ?? 0) > 0 => 'response_started',
                ($stats['pretransfer_time'] ?? 0) > 0 => 'before_first_byte',
                ($stats['connect_time'] ?? 0) > 0 => 'tcp_connected',
                ($stats['namelookup_time'] ?? 0) > 0 => 'name_resolved',
                default => 'unknown',
            },
        ];
    }
}
