<?php

declare(strict_types=1);

namespace App\Services\Scanner\Validators\Generated;

use App\DTO\ScanResult;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** Identified, serial access to a provider's public profile API across queue workers. */
abstract class PublicProfileApiValidator extends BaseGeneratedValidator
{
    public const USER_AGENT = 'UserScannerBot/1.0 (+https://github.com/hienyimba/user-scanner)';

    protected function makeRequest(string $target, array $options = []): Response
    {
        return Http::acceptJson()
            ->withUserAgent(self::USER_AGENT)
            ->withHeaders($this->requestHeaders())
            ->timeout($this->timeoutSeconds())
            ->withoutRedirecting()
            ->withOptions(['verify' => true] + array_intersect_key($options, ['proxy' => true]))
            ->get($this->requestUrl($target), $this->requestQuery($target));
    }

    public function check(string $target, array $options = []): ScanResult
    {
        $key = 'scanner:public-api:'.$this->key();
        try {
            return Cache::lock($key.':lock', $this->timeoutSeconds() + 10)->block(3, function () use ($key, $target, $options) {
                $remaining = (int) Cache::get($key) - now()->timestamp;
                if ($remaining > 0) {
                    return $this->apiError($target, 'Provider cooldown active', [
                        'throttle_backoff' => 'module', 'retry_after_seconds' => $remaining,
                    ]);
                }

                $result = parent::check($target, $options);
                $http = $result->metadata['http_status'] ?? null;
                $delay = (int) ($result->metadata['retry_after_seconds'] ?? 0);
                if (! in_array($http, [403, 429], true) && ($result->status !== 'Error' || $delay <= 0)) {
                    return $result;
                }

                $delay = $delay > 0 ? $delay : max(1, (int) config('scanner.proxies.behavior.module_cooldown_seconds', 300));
                // Bound arithmetic even if a provider sends an oversized numeric header.
                $now = now()->timestamp;
                $until = $now + min($delay, PHP_INT_MAX - $now);
                if (! Cache::forever($key, $until)) {
                    return $this->apiError($target, 'Could not persist provider cooldown', ['module_proxy_cooldown_persisted' => false] + $result->metadata);
                }

                return $this->apiError($target, $result->reason, [
                    'throttle_backoff' => 'module', 'retry_after_seconds' => $delay,
                ] + $result->metadata);
            });
        } catch (LockTimeoutException) {
            return $this->apiError($target, 'Another request to this provider is in progress');
        } catch (\Throwable $error) {
            report($error);

            return $this->apiError($target, 'Public API request coordination failed');
        }
    }

    private function apiError(string $target, string $reason, array $metadata = []): ScanResult
    {
        return new ScanResult($target, $this->category(), $this->siteName(), $this->siteUrl(), 'Error', $reason,
            mode: $this->mode(), key: $this->key(), metadata: $metadata);
    }
}
