<?php

declare(strict_types=1);

namespace App\Services\Scanner\Validators\Generated\User;

use App\Services\Scanner\Validators\Generated\PublicProfileApiValidator;
use Illuminate\Http\Client\Response;

final class DiscogsValidator extends PublicProfileApiValidator
{
    public function key(): string
    {
        return 'discogs';
    }

    public function category(): string
    {
        return 'music';
    }

    public function mode(): string
    {
        return 'username';
    }

    public function siteName(): string
    {
        return 'Discogs';
    }

    public function siteUrl(): string
    {
        return 'https://www.discogs.com/user/{user}';
    }

    protected function requestUrl(string $target): string
    {
        return 'https://api.discogs.com/users/'.rawurlencode($target);
    }

    protected function requestHeaders(): array
    {
        $token = trim((string) config('services.discogs.token'));

        return $token === '' ? [] : ['Authorization' => 'Discogs token='.$token];
    }

    protected function detectBlockedOrChallenged(Response $response): ?array
    {
        if ($response->unauthorized()) {
            return ['Error', 'Discogs API authentication required; check DISCOGS_TOKEN (HTTP 401)'];
        }

        return parent::detectBlockedOrChallenged($response);
    }

    protected function parseConnectorResponse(Response $response, string $target): array
    {
        $username = $response->json('username');
        if ($response->ok() && is_string($username) && $username !== '' && strcasecmp($username, $target) === 0) {
            return ['Taken', ''];
        }
        if ($response->notFound() && $response->json('message') === 'User does not exist or may have been deleted.') {
            return ['Available', ''];
        }

        return ['Error', 'Discogs returned no matching user evidence (HTTP '.$response->status().')'];
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildStructuredMetadata(Response $response, string $target, string $status): array
    {
        if (!in_array($status, ['Taken', 'Found'], true)) {
            return [];
        }

        $data = $response->json();
        if (!is_array($data)) {
            return [];
        }

        $metadata = [
            'username' => $target,
            'sources' => ['api_json'],
        ];

        if (isset($data['id']) && is_numeric($data['id'])) {
            $metadata['discogs_id'] = (int) $data['id'];
        }

        $displayName = trim((string) ($data['name'] ?? ''));
        if ($displayName !== '') {
            $metadata['display_name'] = $displayName;
        }

        $location = trim((string) ($data['location'] ?? ''));
        if ($location !== '') {
            $metadata['location'] = $location;
        }

        $bio = trim((string) ($data['profile'] ?? ''));
        if ($bio !== '') {
            $metadata['bio'] = $bio;
        }

        $joined = trim((string) ($data['registered'] ?? ''));
        if ($joined !== '') {
            try {
                $metadata['created_at'] = (new \DateTimeImmutable($joined))
                    ->setTimezone(new \DateTimeZone('UTC'))
                    ->format(DATE_ATOM);
            } catch (\Throwable) {
                $metadata['created_at'] = $joined;
            }
        }

        $website = trim((string) ($data['home_page'] ?? ''));
        if ($website !== '') {
            $metadata['website_url'] = $website;
            $metadata['external_links'] = [$website];
        }

        $avatar = trim((string) ($data['avatar_url'] ?? ''));
        if ($avatar !== '') {
            $metadata['avatar_url'] = $avatar;
        }

        foreach ([
            'releases_contributed' => 'releases_contributed',
            'releases_rated' => 'releases_rated',
            'num_lists' => 'lists',
            'num_collection' => 'collection_items',
            'num_wantlist' => 'wantlist_items',
        ] as $sourceKey => $targetKey) {
            if (isset($data[$sourceKey]) && is_numeric($data[$sourceKey])) {
                $metadata[$targetKey] = (int) $data[$sourceKey];
            }
        }

        return $metadata;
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
        if (is_string($metadata['location'] ?? null) && $metadata['location'] !== '') {
            $summary['Location'] = $metadata['location'];
        }
        if (isset($metadata['releases_contributed'])) {
            $summary['Releases Contributed'] = (string) $metadata['releases_contributed'];
        }
        if (isset($metadata['collection_items'])) {
            $summary['Collection Items'] = (string) $metadata['collection_items'];
        }

        return $this->metadataSummary($summary);
    }
}
