<?php

declare(strict_types=1);

namespace App\Services\Scanner\Validators\Generated\User;

use App\DTO\ScanResult;
use App\Services\Scanner\Validators\Generated\BaseGeneratedValidator;
use Illuminate\Http\Client\Response;

final class SnapchatValidator extends BaseGeneratedValidator
{
    public function key(): string
    {
        return 'snapchat';
    }

    public function category(): string
    {
        return 'social';
    }

    public function mode(): string
    {
        return 'username';
    }

    public function siteName(): string
    {
        return 'Snapchat';
    }

    public function siteUrl(): string
    {
        return 'https://www.snapchat.com/@';
    }

    protected function requestMethod(): string
    {
        return 'GET';
    }

    protected function requestUrl(string $target): string
    {
        return "https://www.snapchat.com/@{$target}";
    }

    protected function followRedirects(): bool
    {
        return true;
    }

    protected function timeoutSeconds(): int
    {
        return 10;
    }

    protected function requestHeaders(): array
    {
        return [
            // No connector-specific headers inferred.
        ];
    }

    public function check(string $target, array $options = []): ScanResult
    {
        if (!preg_match('/\A[a-z][a-z0-9._-]{1,13}[a-z0-9]\z/i', $target)) {
            return new ScanResult($target, $this->category(), $this->siteName(), $this->siteUrl(),
                'Skipped', 'Unsupported Snapchat username format', mode: $this->mode(), key: $this->key());
        }

        return parent::check($target, $options);
    }

    protected function parseConnectorResponse(Response $response, string $target): array
    {
        if (in_array($response->status(), [200, 404], true) && trim($response->body()) !== '') {
            $document = new \DOMDocument;
            if (@$document->loadHTML($response->body(), LIBXML_NONET)) {
                $xpath = new \DOMXPath($document);
                if ($response->status() === 404 && trim($xpath->evaluate('string(//title)')) === 'Snapchat') {
                    return ['Available', ''];
                }
                if ($response->status() === 200) {
                    $profile = $xpath->evaluate('string(//link[@rel="canonical"]/@href)');
                    if (strcasecmp($profile, $this->requestUrl($target)) === 0) {
                        return ['Taken', ''];
                    }
                    $username = data_get($this->extractNextData($response->body()), 'props.pageProps.userProfile.userInfo.username');
                    if (is_string($username) && strcasecmp($username, $target) === 0) {
                        return ['Taken', ''];
                    }
                }
            }
        }

        return ['Error', 'Snapchat profile lookup was inconclusive (HTTP '.$response->status().')'];
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildStructuredMetadata(Response $response, string $target, string $status): array
    {
        $fallback = parent::buildStructuredMetadata($response, $target, $status);
        if (!in_array($status, ['Taken', 'Found'], true)) {
            return $fallback;
        }

        $nextData = $this->extractNextData($response->body());
        $userInfo = is_array(data_get($nextData, 'props.pageProps.userProfile.userInfo'))
            ? data_get($nextData, 'props.pageProps.userProfile.userInfo')
            : [];

        if (!is_array($userInfo) || $userInfo === []) {
            return $fallback;
        }

        $metadata = [
            'username' => $target,
            'sources' => $this->mergeSources($fallback['sources'] ?? [], ['html_hydration']),
        ];

        $displayName = $this->cleanString($userInfo['displayName'] ?? null);
        if ($displayName !== null) {
            $metadata['display_name'] = $displayName;
        }

        $snapcodeUrl = $this->cleanString($userInfo['snapcodeImageUrl'] ?? null);
        if ($snapcodeUrl !== null) {
            $metadata['snapcode_url'] = $snapcodeUrl;
        }

        return array_replace($fallback, $metadata);
    }

    protected function buildExtraMetadata(Response $response, string $target, string $status): string
    {
        if (!in_array($status, ['Taken', 'Found'], true)) {
            return '';
        }

        $metadata = $this->buildStructuredMetadata($response, $target, $status);
        $summary = [];

        if (is_string($metadata['display_name'] ?? null) && $metadata['display_name'] !== '') {
            $summary['Name'] = $metadata['display_name'];
        }
        if (is_string($metadata['snapcode_url'] ?? null) && $metadata['snapcode_url'] !== '') {
            $summary['Snapcode'] = $metadata['snapcode_url'];
        }

        return $this->metadataSummary($summary);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function extractNextData(string $html): ?array
    {
        if (preg_match('/<script[^>]*id="__NEXT_DATA__"[^>]*>(.*?)<\/script>/is', $html, $matches) !== 1) {
            return null;
        }

        $decoded = json_decode($matches[1], true);

        return is_array($decoded) ? $decoded : null;
    }

    private function cleanString(mixed $value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }

        $normalized = trim((string) $value);

        return $normalized !== '' ? $normalized : null;
    }

    /**
     * @param mixed $existing
     * @param array<int, string> $newSources
     * @return array<int, string>
     */
    private function mergeSources(mixed $existing, array $newSources): array
    {
        $sources = is_array($existing) ? $existing : [];
        $merged = [];

        foreach (array_merge($sources, $newSources) as $source) {
            if (!is_string($source) || trim($source) === '') {
                continue;
            }

            $merged[] = trim($source);
        }

        return array_values(array_unique($merged));
    }
}
