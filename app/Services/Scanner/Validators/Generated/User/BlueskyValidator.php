<?php

declare(strict_types=1);

namespace App\Services\Scanner\Validators\Generated\User;

use App\DTO\ScanResult;
use App\Services\Scanner\Validators\Generated\BaseGeneratedValidator;
use Illuminate\Http\Client\Response;

final class BlueskyValidator extends BaseGeneratedValidator
{
    public function key(): string
    {
        return 'bluesky';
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
        return 'Bluesky';
    }

    public function siteUrl(): string
    {
        return 'https://bsky.app/profile/{user}.bsky.social';
    }

    protected function timeoutSeconds(): int
    {
        return 15;
    }

    private function handle(string $target): string
    {
        return strtolower(str_contains($target, '.') ? $target : $target.'.bsky.social');
    }

    public function publicProfileUrl(string $target): string
    {
        return 'https://bsky.app/profile/'.$this->handle($target);
    }

    public function check(string $target, array $options = []): ScanResult
    {
        $handle = $this->handle($target);
        if (strlen($handle) > 253 || !filter_var($handle, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || !preg_match('/\.[a-z][a-z0-9-]*\z/', $handle)) {
            return new ScanResult($target, $this->category(), $this->siteName(), $this->siteUrl(),
                'Skipped', 'Invalid Bluesky handle', mode: $this->mode(), key: $this->key());
        }

        return parent::check($target, $options);
    }

    protected function requestUrl(string $target): string
    {
        return 'https://public.api.bsky.app/xrpc/app.bsky.actor.getProfile';
    }

    protected function requestQuery(string $target): array
    {
        return ['actor' => $this->handle($target)];
    }

    protected function parseConnectorResponse(Response $response, string $target): array
    {
        $handle = $response->json('handle');
        if ($response->status() === 200 && is_string($handle) && strcasecmp($handle, $this->handle($target)) === 0) {
            return ['Taken', ''];
        }
        if (in_array($response->status(), [400, 404], true) && $response->json('error') === 'InvalidRequest'
            && $response->json('message') === 'Profile not found') {
            return ['Available', ''];
        }

        return ['Error', 'Bluesky profile lookup was inconclusive (HTTP '.$response->status().')'];
    }

    protected function buildStructuredMetadata(Response $response, string $target, string $status): array
    {
        if ($status !== 'Taken') {
            return [];
        }

        $data = $response->json();
        $metadata = ['username' => $target, 'handle' => $data['handle'], 'sources' => ['api_json']];
        foreach (['displayName' => 'display_name', 'description' => 'bio', 'avatar' => 'avatar_url'] as $field => $key) {
            if (is_string($data[$field] ?? null) && trim($data[$field]) !== '') {
                $metadata[$key] = trim($data[$field]);
            }
        }
        foreach (['followersCount' => 'followers', 'followsCount' => 'following', 'postsCount' => 'posts_count'] as $field => $key) {
            if (is_numeric($data[$field] ?? null)) {
                $metadata[$key] = (int) $data[$field];
            }
        }

        return $metadata;
    }

    protected function buildExtraMetadata(Response $response, string $target, string $status): string
    {
        $metadata = $this->buildStructuredMetadata($response, $target, $status);
        $summary = [];
        foreach (['display_name' => 'Display Name', 'bio' => 'Bio', 'followers' => 'Followers', 'following' => 'Following', 'posts_count' => 'Posts'] as $key => $label) {
            if (isset($metadata[$key])) {
                $summary[$label] = $metadata[$key];
            }
        }

        return $this->metadataSummary($summary);
    }
}
