<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\OpsMetricsService;
use App\Support\ScanRunStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ValidatorErrorMetricsTest extends TestCase
{
    use RefreshDatabase;

    public function test_cooldowns_are_separate_from_attempted_checks_in_every_breakdown(): void
    {
        $this->freezeTime();
        $run = app(ScanRunStore::class)->createRun('username', ['test_01']);
        foreach ([
            ['first', 'Found', null],
            ['first', 'Skipped', null],
            ['first', 'Error', ['http_status' => 429, 'module_proxy_cooldown_until' => now()->timestamp + 60]],
            ['first', 'Error', ['module_proxy_cooldown' => true]],
            ['second', 'Error', ['module_proxy_cooldown' => true]],
        ] as [$key, $status, $metadata]) {
            DB::table('scan_run_results')->insert([
                'scan_run_id' => $run, 'target' => 'test_01', 'mode' => 'username', 'key' => $key,
                'status' => $status, 'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
                'created_at' => $key === 'first' ? now() : now()->subHour(),
            ]);
        }

        $metrics = app(OpsMetricsService::class)->dashboard('6h')['validator_errors'];
        self::assertSame(2, $metrics['total_results']);
        self::assertSame(1, $metrics['total_errors']);
        self::assertSame(2, $metrics['total_deferred']);
        self::assertSame(50.0, $metrics['overall_rate']);
        self::assertSame([50.0, null], $metrics['chart']['rates']);
        self::assertSame([1, 1], array_column($metrics['modules'], 'deferred'));
        self::assertSame([null, 50.0], array_slice($metrics['percentage_chart']['rates'], -2));
        self::assertSame([0, 2], array_slice($metrics['percentage_chart']['total'], -2));
        $this->get(route('ops.metrics', ['window' => '6h']))->assertOk()->assertSee('2 deferred by proxy cooldowns');
    }
}
