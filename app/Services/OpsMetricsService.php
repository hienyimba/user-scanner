<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\Scanner\ModuleSkipService;
use App\Services\Scanner\ScanJobScheduler;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class OpsMetricsService
{
    public const WINDOW_PRESETS = [
        '30d' => ['label' => '30-day window', 'hours' => 24 * 30, 'bucket' => 'day'],
        '7d' => ['label' => '7-day window', 'hours' => 24 * 7, 'bucket' => 'day'],
        '1d' => ['label' => '1-day window', 'hours' => 24, 'bucket' => 'hour'],
        '6h' => ['label' => '6hrs', 'hours' => 6, 'bucket' => 'hour'],
    ];

    public function __construct(
        private readonly ModuleSkipService $moduleSkips,
    ) {}

    public function recordPublicScanRequest(
        string $mode,
        string $target,
        ?string $category,
        ?string $runId,
        bool $ok,
        bool $reused,
        bool $cached,
        ?string $error = null,
    ): void {
        DB::table('public_scan_request_events')->insert([
            'run_id' => $runId,
            'mode' => $mode,
            'category' => $category,
            'target_hash' => hash('sha256', strtolower(trim($target))),
            'ok' => $ok,
            'reused' => $reused,
            'cached' => $cached,
            'error' => $error,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @return array<string, int|string|null>
     */
    public function captureQueueSnapshot(): array
    {
        $queue = (string) config('scanner.async.queue', 'scanner');
        $queues = app(ScanJobScheduler::class)->queues();

        $queuedJobs = DB::table('jobs')
            ->whereIn('queue', $queues)
            ->whereNull('reserved_at')
            ->count();

        // Include work held outside jobs by the bounded per-run scheduler.
        $queuedJobs += DB::table('scan_run_tasks')->whereIn('queue', $queues)->whereNull('dispatched_at')->count();

        $reservedJobs = DB::table('jobs')
            ->whereIn('queue', $queues)
            ->whereNotNull('reserved_at')
            ->count();

        $activeRuns = DB::table('scan_runs')
            ->whereIn('status', ['queued', 'running'])
            ->get(['status', 'expected_results', 'processed']);

        $queuedRuns = 0;
        $runningRuns = 0;
        $outstandingResults = 0;

        foreach ($activeRuns as $run) {
            if (($run->status ?? null) === 'queued') {
                $queuedRuns++;
            }

            if (($run->status ?? null) === 'running') {
                $runningRuns++;
            }

            $outstandingResults += max(0, (int) ($run->expected_results ?? 0) - (int) ($run->processed ?? 0));
        }

        $snapshot = [
            'queue_name' => $queue,
            'queued_jobs' => $queuedJobs,
            'reserved_jobs' => $reservedJobs,
            'active_runs' => $queuedRuns + $runningRuns,
            'queued_runs' => $queuedRuns,
            'running_runs' => $runningRuns,
            'outstanding_results' => $outstandingResults,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        DB::table('ops_queue_snapshots')->insert($snapshot);

        return [
            'queued_jobs' => $queuedJobs,
            'reserved_jobs' => $reservedJobs,
            'active_runs' => $queuedRuns + $runningRuns,
            'queued_runs' => $queuedRuns,
            'running_runs' => $runningRuns,
            'outstanding_results' => $outstandingResults,
            'captured_at' => $snapshot['created_at']->toIso8601String(),
        ];
    }

    public function ensureRecentQueueSnapshot(int $maxAgeMinutes = 15): void
    {
        $queue = (string) config('scanner.async.queue', 'scanner');
        $latest = DB::table('ops_queue_snapshots')
            ->where('queue_name', $queue)
            ->orderByDesc('created_at')
            ->value('created_at');

        if ($latest === null) {
            $this->captureQueueSnapshot();

            return;
        }

        $latestTime = Carbon::parse((string) $latest);
        if ($latestTime->lt(now()->subMinutes($maxAgeMinutes))) {
            $this->captureQueueSnapshot();
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function dashboard(string $window = '30d'): array
    {
        $windowConfig = $this->resolveWindow($window);
        $range = $this->buildBucketRange($windowConfig['bucket'], $windowConfig['hours']);

        $completion = $this->completionMetrics($range);
        $p95 = $this->p95Metrics($range);
        $reuse = $this->reuseMetrics($range);
        $validatorErrors = $this->validatorErrorMetrics($range);
        $storage = $this->storageMetrics($range);
        $queue = $this->queueBacklogMetrics($range);

        return [
            'window' => $windowConfig['key'],
            'window_label' => $windowConfig['label'],
            'window_hours' => $windowConfig['hours'],
            'bucket' => $windowConfig['bucket'],
            'completion' => $completion,
            'p95' => $p95,
            'reuse' => $reuse,
            'validator_errors' => $validatorErrors,
            'storage' => $storage,
            'queue' => $queue,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function completionMetrics(array $range): array
    {
        $series = [];
        foreach ($range['keys'] as $key) {
            $series[$key] = ['completed' => 0, 'failed' => 0];
        }

        $settledExpression = "CASE WHEN status = 'completed' THEN COALESCE(completed_at, updated_at) ELSE updated_at END";
        $bucketExpression = $this->bucketExpression($settledExpression, $range['bucket']);
        $rows = DB::table('scan_runs')
            ->whereIn('status', ['completed', 'failed'])
            ->where('updated_at', '>=', $range['start'])
            ->whereRaw($settledExpression.' >= ?', [$range['start']])
            ->selectRaw($bucketExpression.' AS bucket_key')
            ->selectRaw("SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS completed")
            ->selectRaw("SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed")
            ->groupByRaw($bucketExpression)
            ->get();

        foreach ($rows as $row) {
            $bucketKey = (string) ($row->bucket_key ?? '');
            if (! isset($series[$bucketKey])) {
                continue;
            }

            $series[$bucketKey]['completed'] = (int) ($row->completed ?? 0);
            $series[$bucketKey]['failed'] = (int) ($row->failed ?? 0);
        }

        $completed = array_sum(array_column($series, 'completed'));
        $failed = array_sum(array_column($series, 'failed'));
        $settled = $completed + $failed;

        return [
            'completed' => $completed,
            'failed' => $failed,
            'settled' => $settled,
            'rate' => $settled > 0 ? round(($completed / $settled) * 100, 1) : null,
            'chart' => [
                'labels' => $range['labels'],
                'completed' => array_map(static fn (string $key): int => $series[$key]['completed'], $range['keys']),
                'failed' => array_map(static fn (string $key): int => $series[$key]['failed'], $range['keys']),
                'rate' => array_map(
                    static function (string $key) use ($series): ?float {
                        $total = $series[$key]['completed'] + $series[$key]['failed'];

                        return $total > 0 ? round(($series[$key]['completed'] / $total) * 100, 1) : null;
                    },
                    $range['keys'],
                ),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function p95Metrics(array $range): array
    {
        $bucketDurations = [];
        foreach ($range['keys'] as $key) {
            $bucketDurations[$key] = [];
        }

        $allDurations = [];

        $rows = DB::table('scan_runs')
            ->where('status', 'completed')
            ->whereNotNull('completed_at')
            ->where('completed_at', '>=', $range['start'])
            ->select(['created_at', 'completed_at'])
            ->cursor();

        foreach ($rows as $row) {
            $createdAt = $this->parseDate($row->created_at);
            $completedAt = $this->parseDate($row->completed_at);
            if ($createdAt === null || $completedAt === null) {
                continue;
            }

            $durationSeconds = max(0, $createdAt->diffInSeconds($completedAt));
            $bucketKey = $this->bucketKey($completedAt, $range['bucket']);
            if (! isset($bucketDurations[$bucketKey])) {
                continue;
            }

            $allDurations[] = $durationSeconds;
            $bucketDurations[$bucketKey][] = $durationSeconds;
        }

        $overall = $this->percentile($allDurations, 95);

        return [
            'seconds' => $overall,
            'display' => $this->formatDuration($overall),
            'samples' => count($allDurations),
            'chart' => [
                'labels' => $range['labels'],
                'seconds' => array_map(
                    fn (string $key): ?int => $this->percentile($bucketDurations[$key], 95),
                    $range['keys'],
                ),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function reuseMetrics(array $range): array
    {
        $series = [];
        foreach ($range['keys'] as $key) {
            $series[$key] = ['total' => 0, 'reused' => 0, 'cached' => 0];
        }

        $bucketExpression = $this->bucketExpression('created_at', $range['bucket']);
        $rows = DB::table('public_scan_request_events')
            ->where('ok', true)
            ->where('created_at', '>=', $range['start'])
            ->selectRaw($bucketExpression.' AS bucket_key')
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw('SUM(CASE WHEN reused = 1 THEN 1 ELSE 0 END) AS reused')
            ->selectRaw('SUM(CASE WHEN cached = 1 THEN 1 ELSE 0 END) AS cached')
            ->groupByRaw($bucketExpression)
            ->get();

        foreach ($rows as $row) {
            $bucketKey = (string) ($row->bucket_key ?? '');
            if (! isset($series[$bucketKey])) {
                continue;
            }

            $series[$bucketKey]['total'] = (int) ($row->total ?? 0);
            $series[$bucketKey]['reused'] = (int) ($row->reused ?? 0);
            $series[$bucketKey]['cached'] = (int) ($row->cached ?? 0);
        }

        $total = array_sum(array_column($series, 'total'));
        $reused = array_sum(array_column($series, 'reused'));
        $cached = array_sum(array_column($series, 'cached'));

        return [
            'total' => $total,
            'reused' => $reused,
            'cached' => $cached,
            'rate' => $total > 0 ? round(($reused / $total) * 100, 1) : null,
            'cached_rate' => $total > 0 ? round(($cached / $total) * 100, 1) : null,
            'chart' => [
                'labels' => $range['labels'],
                'total' => array_map(static fn (string $key): int => $series[$key]['total'], $range['keys']),
                'reused' => array_map(static fn (string $key): int => $series[$key]['reused'], $range['keys']),
                'cached' => array_map(static fn (string $key): int => $series[$key]['cached'], $range['keys']),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validatorErrorMetrics(array $range): array
    {
        $series = [];
        foreach ($range['keys'] as $key) {
            $series[$key] = ['total' => 0, 'errors' => 0];
        }

        // Only the local refusal carries this flag. A real 429 can set cooldown_until.
        $cooldown = DB::connection()->getQueryGrammar()->wrap('metadata->module_proxy_cooldown');
        $results = DB::table('scan_run_results')
            ->where('created_at', '>=', $range['start'])
            ->whereNotNull('key')
            ->where('key', '!=', '')
            ->where('status', '!=', 'Skipped')
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw("SUM(CASE WHEN status = 'Error' THEN 1 ELSE 0 END) AS errors")
            ->selectRaw("SUM(CASE WHEN status = 'Error' AND CAST($cooldown AS CHAR(5)) IN ('true', '1') THEN 1 ELSE 0 END) AS deferred");

        $moduleRows = (clone $results)
            ->addSelect(['mode', 'key'])
            ->selectRaw('MAX(site_name) AS label')
            ->groupBy('mode', 'key')
            ->get();

        $modules = [];
        foreach ($moduleRows as $row) {
            $key = trim((string) ($row->key ?? ''));
            $mode = trim((string) ($row->mode ?? ''));
            if ($key === '') {
                continue;
            }

            $groupKey = ($mode !== '' ? $mode : 'unknown').':'.$key;
            if (! isset($modules[$groupKey])) {
                $modules[$groupKey] = [
                    'mode' => $mode !== '' ? $mode : 'unknown',
                    'key' => $key,
                    'label' => trim((string) ($row->label ?? '')) ?: $key,
                    'total' => 0,
                    'errors' => 0,
                    'deferred' => 0,
                ];
            }

            $modules[$groupKey]['total'] += $row->total - $row->deferred;
            $modules[$groupKey]['errors'] += $row->errors - $row->deferred;
            $modules[$groupKey]['deferred'] += (int) $row->deferred;
        }

        $bucketExpression = $this->bucketExpression('created_at', $range['bucket']);
        $bucketRows = $results
            ->selectRaw($bucketExpression.' AS bucket_key')
            ->groupByRaw($bucketExpression)
            ->get();

        foreach ($bucketRows as $row) {
            $bucketKey = (string) ($row->bucket_key ?? '');
            if (isset($series[$bucketKey])) {
                $series[$bucketKey]['total'] = $row->total - $row->deferred;
                $series[$bucketKey]['errors'] = $row->errors - $row->deferred;
            }
        }

        $totalResults = array_sum(array_column($modules, 'total'));
        $totalErrors = array_sum(array_column($modules, 'errors'));
        $moduleKeysByMode = [];
        foreach ($modules as $module) {
            if ($module['mode'] !== 'unknown') {
                $moduleKeysByMode[$module['mode']][] = $module['key'];
            }
        }

        $activeSkipsByMode = [];
        foreach ($moduleKeysByMode as $mode => $moduleKeys) {
            $activeSkipsByMode[$mode] = $this->moduleSkips->activeSkipsForMany($mode, $moduleKeys);
        }

        foreach ($modules as $groupKey => $module) {
            $modules[$groupKey]['rate'] = $module['total'] > 0
                ? round(($module['errors'] / $module['total']) * 100, 1)
                : null;

            $skip = $module['mode'] !== 'unknown'
                ? ($activeSkipsByMode[$module['mode']][$module['key']] ?? null)
                : null;
            $modules[$groupKey]['skip_active'] = $skip !== null;
            $modules[$groupKey]['skip_label'] = $skip['label'] ?? null;
            $modules[$groupKey]['skip_reason'] = $skip['reason'] ?? null;
            $modules[$groupKey]['skip_expires_at'] = $skip['expires_at'] ?? null;
            $modules[$groupKey]['skip_duration'] = $skip['duration'] ?? null;
        }

        usort($modules, static function (array $left, array $right): int {
            return [$right['rate'], $right['errors'], $right['total']]
                <=> [$left['rate'], $left['errors'], $left['total']];
        });

        $topModules = array_slice($modules, 0, 12);

        return [
            'overall_rate' => $totalResults > 0 ? round(($totalErrors / $totalResults) * 100, 1) : null,
            'total_results' => $totalResults,
            'total_errors' => $totalErrors,
            'total_deferred' => array_sum(array_column($modules, 'deferred')),
            'modules' => array_slice($modules, 0, 15),
            'chart' => [
                'labels' => array_map(static fn (array $module): string => $module['label'], $topModules),
                'rates' => array_map(static fn (array $module): ?float => $module['rate'], $topModules),
                'errors' => array_map(static fn (array $module): int => $module['errors'], $topModules),
            ],
            'percentage_chart' => [
                'labels' => $range['labels'],
                'rates' => array_map(
                    static function (string $key) use ($series): ?float {
                        return $series[$key]['total'] > 0
                            ? round(($series[$key]['errors'] / $series[$key]['total']) * 100, 1)
                            : null;
                    },
                    $range['keys'],
                ),
                'errors' => array_map(static fn (string $key): int => $series[$key]['errors'], $range['keys']),
                'total' => array_map(static fn (string $key): int => $series[$key]['total'], $range['keys']),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function storageMetrics(array $range): array
    {
        $runBuckets = $this->bucketedCounts('scan_runs', $range);
        $resultBuckets = $this->bucketedCounts('scan_run_results', $range);

        $runBaseline = DB::table('scan_runs')->where('created_at', '<', $range['start'])->count();
        $resultBaseline = DB::table('scan_run_results')->where('created_at', '<', $range['start'])->count();

        $runCumulative = [];
        $resultCumulative = [];
        $runTotal = $runBaseline;
        $resultTotal = $resultBaseline;

        foreach ($range['keys'] as $key) {
            $runTotal += $runBuckets[$key];
            $resultTotal += $resultBuckets[$key];
            $runCumulative[] = $runTotal;
            $resultCumulative[] = $resultTotal;
        }

        return [
            'total_runs' => DB::table('scan_runs')->count(),
            'total_results' => DB::table('scan_run_results')->count(),
            'window_runs' => array_sum($runBuckets),
            'window_results' => array_sum($resultBuckets),
            'chart' => [
                'labels' => $range['labels'],
                'runs_daily' => array_map(static fn (string $key): int => $runBuckets[$key], $range['keys']),
                'results_daily' => array_map(static fn (string $key): int => $resultBuckets[$key], $range['keys']),
                'runs_cumulative' => $runCumulative,
                'results_cumulative' => $resultCumulative,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function queueBacklogMetrics(array $range): array
    {
        $bucketRows = [];
        foreach ($range['keys'] as $key) {
            $bucketRows[$key] = null;
        }

        $queue = (string) config('scanner.async.queue', 'scanner');
        $rows = DB::table('ops_queue_snapshots')
            ->where('queue_name', $queue)
            ->where('created_at', '>=', $range['start'])
            ->orderBy('created_at')
            ->select([
                'created_at',
                'queued_jobs',
                'reserved_jobs',
                'active_runs',
                'queued_runs',
                'running_runs',
                'outstanding_results',
            ])
            ->cursor();

        $latest = null;

        foreach ($rows as $row) {
            $capturedAt = $this->parseDate($row->created_at);
            if ($capturedAt === null) {
                continue;
            }

            $bucketKey = $this->bucketKey($capturedAt, $range['bucket']);
            if (isset($bucketRows[$bucketKey])) {
                $bucketRows[$bucketKey] = $row;
            }

            $latest = [
                'queued_jobs' => (int) ($row->queued_jobs ?? 0),
                'reserved_jobs' => (int) ($row->reserved_jobs ?? 0),
                'active_runs' => (int) ($row->active_runs ?? 0),
                'queued_runs' => (int) ($row->queued_runs ?? 0),
                'running_runs' => (int) ($row->running_runs ?? 0),
                'outstanding_results' => (int) ($row->outstanding_results ?? 0),
                'captured_at' => $capturedAt->toIso8601String(),
                'captured_label' => $capturedAt->format('M j, H:i'),
            ];
        }

        $queuedJobs = [];
        $reservedJobs = [];
        $activeRuns = [];
        $outstandingResults = [];

        foreach ($range['keys'] as $key) {
            $row = $bucketRows[$key];
            $queuedJobs[] = (int) ($row->queued_jobs ?? 0);
            $reservedJobs[] = (int) ($row->reserved_jobs ?? 0);
            $activeRuns[] = (int) ($row->active_runs ?? 0);
            $outstandingResults[] = (int) ($row->outstanding_results ?? 0);
        }

        return [
            'latest' => $latest,
            'chart' => [
                'labels' => $range['labels'],
                'queued_jobs' => $queuedJobs,
                'reserved_jobs' => $reservedJobs,
                'active_runs' => $activeRuns,
                'outstanding_results' => $outstandingResults,
            ],
        ];
    }

    /**
     * @return array<string, int>
     */
    private function bucketedCounts(string $table, array $range): array
    {
        $counts = array_fill_keys($range['keys'], 0);
        $bucketExpression = $this->bucketExpression('created_at', $range['bucket']);
        $rows = DB::table($table)
            ->where('created_at', '>=', $range['start'])
            ->selectRaw($bucketExpression.' AS bucket_key')
            ->selectRaw('COUNT(*) AS aggregate_count')
            ->groupByRaw($bucketExpression)
            ->get();

        foreach ($rows as $row) {
            $bucketKey = (string) ($row->bucket_key ?? '');
            if (isset($counts[$bucketKey])) {
                $counts[$bucketKey] = (int) ($row->aggregate_count ?? 0);
            }
        }

        return $counts;
    }

    private function bucketExpression(string $column, string $bucket): string
    {
        $driver = DB::connection()->getDriverName();

        return match ($driver) {
            'mysql', 'mariadb' => $bucket === 'hour'
                ? "DATE_FORMAT({$column}, '%Y-%m-%d %H:00:00')"
                : "DATE_FORMAT({$column}, '%Y-%m-%d')",
            'pgsql' => $bucket === 'hour'
                ? "TO_CHAR(DATE_TRUNC('hour', {$column}), 'YYYY-MM-DD HH24:00:00')"
                : "TO_CHAR(DATE_TRUNC('day', {$column}), 'YYYY-MM-DD')",
            default => $bucket === 'hour'
                ? "STRFTIME('%Y-%m-%d %H:00:00', {$column})"
                : "STRFTIME('%Y-%m-%d', {$column})",
        };
    }

    /**
     * @return array<int, string>
     */
    private function buildBucketRange(string $bucket, int $hours): array
    {
        $now = now();
        $start = $bucket === 'hour'
            ? $now->copy()->subHours($hours - 1)->startOfHour()
            : $now->copy()->subDays((int) ceil($hours / 24) - 1)->startOfDay();

        $end = $bucket === 'hour'
            ? $now->copy()->startOfHour()
            : $now->copy()->startOfDay();

        $keys = [];
        $labels = [];
        $cursor = $start->copy();

        while ($cursor->lte($end)) {
            $keys[] = $this->bucketKey($cursor, $bucket);
            $labels[] = $bucket === 'hour' ? $cursor->format('M j H:i') : $cursor->format('M j');
            $cursor = $bucket === 'hour' ? $cursor->addHour() : $cursor->addDay();
        }

        return [
            'bucket' => $bucket,
            'hours' => $hours,
            'start' => $start,
            'keys' => $keys,
            'labels' => $labels,
        ];
    }

    /**
     * @return array{key:string,label:string,hours:int,bucket:string}
     */
    private function resolveWindow(string $window): array
    {
        $key = array_key_exists($window, self::WINDOW_PRESETS) ? $window : '30d';
        $config = self::WINDOW_PRESETS[$key];

        return [
            'key' => $key,
            'label' => (string) $config['label'],
            'hours' => (int) $config['hours'],
            'bucket' => (string) $config['bucket'],
        ];
    }

    private function bucketKey(CarbonInterface $date, string $bucket): string
    {
        return $bucket === 'hour'
            ? $date->copy()->startOfHour()->format('Y-m-d H:00:00')
            : $date->copy()->startOfDay()->toDateString();
    }

    private function percentile(array $values, int $percentile): ?int
    {
        $values = array_values(array_filter($values, static fn (mixed $value): bool => is_numeric($value)));
        if ($values === []) {
            return null;
        }

        sort($values);
        $index = (int) ceil(($percentile / 100) * count($values)) - 1;
        $index = max(0, min($index, count($values) - 1));

        return (int) round((float) $values[$index]);
    }

    private function formatDuration(?int $seconds): string
    {
        if ($seconds === null) {
            return 'n/a';
        }

        if ($seconds < 60) {
            return $seconds.'s';
        }

        if ($seconds < 3600) {
            return round($seconds / 60, 1).'m';
        }

        return round($seconds / 3600, 1).'h';
    }

    private function parseDate(mixed $value): ?CarbonInterface
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Carbon::parse((string) $value);
    }
}
