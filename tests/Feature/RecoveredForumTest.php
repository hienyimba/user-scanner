<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class RecoveredForumTest extends TestCase
{
    public static function profiles(): array
    {
        return [
            ['bnebrak_com', '<h2>Test_01</h2><meta property="og:title" content="test_01">', '<h2>לא נמצא</h2>', 'test_01'],
            ['bnebrak_com', '<h2>בדיקה</h2><meta property="og:title" content="בדיקה">', '<h2>לא נמצא</h2>', 'בדיקה'],
            ['dubstepforum_com', '<h2>Viewing profile - Test_01</h2><dl class="details"><dt>Joined</dt><dd>2005</dd></dl>', '<div id="message">Information<p>The requested user does not exist.</p></div>', 'test_01'],
        ];
    }

    #[DataProvider('profiles')]
    public function test_recovered_forums_require_profile_and_missing_user_evidence(string $key, string $found, string $missing, string $target): void
    {
        Http::preventStrayRequests();
        Http::fakeSequence()->push($found)->push($missing, 404)
            ->push('<html>Welcome '.$target.'</html>')
            ->push('Page missing', 404)->push($found, 503)
            ->push(str_replace([$target, 'Test_01'], 'somebody_else', $found))
            ->push($missing)->push($found, 404);
        $validator = collect(app('scanner.validators'))->first(fn ($v) => $v->mode() === 'username' && $v->key() === $key);
        foreach (['Taken', 'Available', 'Error', 'Error', 'Error', 'Error', 'Error', 'Error'] as $expected) {
            self::assertSame($expected, $validator->check($target)->status, $key);
        }
        Http::assertSentCount(8);
    }

    public function test_other_recovered_apis_keep_strict_identity_checks(): void
    {
        foreach (['pekaway', 'lemmy_unryzer_eu'] as $key) {
            $bodies = $key === 'pekaway'
                ? [['user' => ['username' => 'test_01']], ['error_type' => 'not_found'], ['user' => ['username' => 'other']]]
                : [['person_view' => ['person' => ['name' => 'test_01']]], ['error' => 'couldnt_find_person'], ['person_view' => ['person' => ['name' => 'other']]]];
            $sequence = Http::sequence()->push($bodies[0])->push($bodies[1], 404)->push($bodies[2])
                ->push('<html>Welcome test_01</html>')->push('Missing', 404)->push('Unavailable', 503);
            $validator = collect(app('scanner.validators'))->first(fn ($v) => $v->mode() === 'username' && $v->key() === $key);
            Http::fake(['*'.parse_url($validator->siteUrl(), PHP_URL_HOST).'/*' => $sequence]);
            foreach (['Taken', 'Available', 'Error', 'Error', 'Error', 'Error'] as $expected) {
                self::assertSame($expected, $validator->check('test_01')->status, $key);
            }
            Http::assertSentCount(6);
        }
    }
}
