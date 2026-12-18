<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunValidatorJob;
use App\Services\Scanner\ModuleSkipService;
use App\Services\Scanner\ProxyManagerService;
use App\Services\Scanner\ScannerEngineService;
use App\Services\Scanner\Validators\Generated\Manual\User\XValidator;
use App\Services\Scanner\Validators\Generated\User\DonatealertsValidator;
use App\Support\ScanRunStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ModuleRecoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_bad_formats_are_quiet_skips_before_proxy_selection_or_http(): void
    {
        Http::fake();
        foreach ([new XValidator, new DonatealertsValidator] as $validator) {
            self::assertSame('Skipped', $validator->check('test.name')->status);
        }

        $engine = app(ScannerEngineService::class);
        $options = ['use_proxy' => true, 'proxy_list' => 'proxy.invalid:8080'];
        foreach (['x', 'px500', 'medal', 'donatealerts', 'pedsovet', 'chaturbate', 'livejasmin', 'xhamster'] as $key) {
            $result = $engine->runPlannedValidator('username', $key, 'test.name', $options);
            self::assertSame('Skipped', $result->status, $key);
            self::assertSame('skipped', $result->normalizedStatus);
            self::assertNull($result->error);
            self::assertSame('test.name', $result->target);
        }

        $store = app(ScanRunStore::class);
        $run = $store->createRun('username', ['test-name'], validatorCount: 1, expectedResults: 1);
        $pool = new ProxyManagerService;
        $job = new RunValidatorJob($run, 'username', 'medal', [], 'test-name', 0, 0, $options);
        $job->handle($engine, $pool, $store);
        self::assertSame(0, $pool->count());
        $this->assertDatabaseHas('scan_run_results', ['scan_run_id' => $run, 'status' => 'Skipped']);
        $this->assertDatabaseHas('scan_runs', ['id' => $run, 'processed' => 1, 'status' => 'completed']);
        Http::assertNothingSent();
    }

    public function test_a_repaired_forum_still_respects_an_operator_pause(): void
    {
        Http::fake();
        app(ModuleSkipService::class)->setSkip('username', 'murmurs', 'permanent');
        $result = app(ScannerEngineService::class)->runPlannedValidator('username', 'murmurs', 'test_01');
        self::assertSame('Skipped', $result->status);
        Http::assertNothingSent();
    }

    public function test_medal_distinguishes_explicit_rejection_from_broken_responses(): void
    {
        Http::fakeSequence()->push(['valid' => false])->push(['exists' => false])->push(['valid' => true, 'exists' => false]);
        $engine = app(ScannerEngineService::class);
        foreach (['Skipped', 'Error', 'Not Found'] as $status) {
            self::assertSame($status, $engine->runPlannedValidator('username', 'medal', 'test_01')->status);
        }
        Http::assertSentCount(3);
    }

    public static function forums(): array
    {
        return [
            ['macscripter_net', 'www.macscripter.net'],
            ['murmurs', 'www.murmurs.com'],
            ['horlogeforum', 'www.horlogeforum.nl'],
            ['museeminitel', 'forum.museeminitel.fr'],
            ['geocommuns', 'forum.geocommuns.fr'],
        ];
    }

    #[DataProvider('forums')]
    public function test_forum_checks_use_the_canonical_host_and_require_clear_evidence(string $key, string $host): void
    {
        $url = "https://$host/u/test_01";
        Http::preventStrayRequests();
        Http::fake([$url.'.json' => Http::sequence()
            ->push(['user' => ['username' => 'Test_01']])
            ->push(['error_type' => 'not_found'], 404)
            ->push(['user' => ['username' => 'other']])
            ->push('<html>Welcome</html>')
            ->push('Page missing', 404)
            ->push('Maintenance', 503),
        ]);
        $engine = app(ScannerEngineService::class);
        foreach (['Found', 'Not Found', 'Error', 'Error', 'Error', 'Error'] as $expected) {
            $result = $engine->runPlannedValidator('username', $key, 'test_01', ['enrich_metadata' => false]);
            self::assertSame($expected, $result->status, $key.' '.$result->reason);
            if ($expected === 'Found') {
                self::assertSame($url, $result->profileUrl);
            }
        }
        Http::assertSentCount(6);
    }
}
