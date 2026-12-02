<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Scanner\Validators\Generated\User\ChessComValidator;
use App\Services\Scanner\Validators\Generated\User\DiscogsValidator;
use App\Services\Scanner\Validators\Generated\User\PicsartValidator;
use App\Services\Scanner\Validators\Generated\User\WikipediaValidator;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class PublicProfileApiRecoveryTest extends TestCase
{
    public function test_workers_share_retry_after_across_routes_and_resume_after_expiry(): void
    {
        Http::preventStrayRequests();
        Http::fakeSequence()
            ->push([], 429, ['Retry-After' => '90'])
            ->push(['username' => 'other'])
            ->push(['query' => ['users' => [['name' => 'Alice', 'userid' => 42]]]]);

        $blocked = (new WikipediaValidator)->check('Alice', ['proxy' => 'http://proxy-one.test']);
        $this->assertSame('Error', $blocked->status);
        $this->assertSame(90, $blocked->metadata['retry_after_seconds']);
        $this->assertSame(429, $blocked->metadata['http_status']);
        $this->assertSame('Taken', (new ChessComValidator)->check('other')->status);
        $this->travel(30)->seconds();
        $waiting = (new WikipediaValidator)->check('Bob', ['proxy' => 'http://proxy-two.test']);
        $this->assertSame('Error', $waiting->status);
        $this->assertSame('module', $waiting->metadata['throttle_backoff']);
        $this->assertEqualsWithDelta(60, $waiting->metadata['retry_after_seconds'], 1);
        Http::assertSentCount(2);
        $this->travel(61)->seconds();
        $this->assertSame('Taken', (new WikipediaValidator)->check('Alice')->status);
        Http::assertSentCount(3);
    }

    public function test_wikipedia_binds_one_name_and_encodes_the_query(): void
    {
        Http::fakeSequence()
            ->push(['query' => ['users' => [['name' => 'A&B C', 'missing' => true]]]])
            ->push(['query' => ['users' => [['name' => 'Unrelated', 'userid' => 42]]]])
            ->push(['query' => ['users' => [['name' => 'Alice', 'invalid' => true]]]]);
        $wiki = new WikipediaValidator;
        $this->assertSame('Available', $wiki->check('a&B_C')->status);
        Http::assertSent(function (Request $request) {
            parse_str($request->toPsrRequest()->getUri()->getQuery(), $query);

            return $query['ususers'] === 'a&B_C' && $request->hasHeader('User-Agent', 'UserScannerBot/1.0 (+https://github.com/hienyimba/user-scanner)');
        });
        $this->assertSame('Error', $wiki->check('Alice')->status);
        $this->assertSame('Error', $wiki->check('Alice')->status);
        $this->assertSame('Error', $wiki->check('Alice|Bob')->status);
        Http::assertSentCount(3);
    }

    public function test_chess_requires_matching_player_or_missing_player_message(): void
    {
        Http::fakeSequence()
            ->push(['username' => 'someone_else'])
            ->push('<html>Not found</html>', 404)
            ->push(['message' => 'User "alice" not found.'], 404)
            ->push([], 403);
        $validator = new ChessComValidator;
        foreach (['Error', 'Error', 'Available', 'Error'] as $status) {
            $this->assertSame($status, $validator->check('alice')->status);
        }
        $later = (new ChessComValidator)->check('different');
        $this->assertSame('Error', $later->status);
        $this->assertGreaterThan(0, $later->metadata['retry_after_seconds']);
        Http::assertSentCount(4);
    }

    public function test_discogs_reports_authentication_failure_and_sends_the_configured_token_only_as_a_header(): void
    {
        Http::fakeSequence()->push([], 401)->push(['username' => 'someone_else'])
            ->push(['message' => 'User does not exist or may have been deleted.'], 404);
        config(['services.discogs.token' => null]);
        $validator = new DiscogsValidator;
        $unauthorized = $validator->check('alice');
        $this->assertSame('Error', $unauthorized->status);
        $this->assertStringContainsString('DISCOGS_TOKEN', $unauthorized->reason);
        Http::assertSent(fn (Request $request) => ! $request->hasHeader('Authorization'));
        config(['services.discogs.token' => 'test-only']);
        $this->assertSame('Error', $validator->check('alice')->status);
        $this->assertSame('Available', $validator->check('alice')->status);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.discogs.com/users/alice'
            && $request->hasHeader('Authorization', 'Discogs token=test-only'));
    }

    public function test_picsart_needs_the_api_error_to_confirm_a_missing_profile(): void
    {
        Http::fakeSequence()->push('<html>Not Found</html>', 404)
            ->push(['status' => 'error', 'reason' => 'user_not_found'], 404);
        $validator = new PicsartValidator;
        $this->assertSame('Error', $validator->check('alice')->status);
        $this->assertSame('Available', $validator->check('alice')->status);
    }
}
