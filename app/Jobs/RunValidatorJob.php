<?php

declare(strict_types=1);

namespace App\Jobs;

use App\DTO\ScanResult;
use App\Services\Scanner\PhpFfiTransport;
use App\Services\Scanner\ProxyExecutionPolicy;
use App\Services\Scanner\ProxyManagerService;
use App\Services\Scanner\ScanJobScheduler;
use App\Services\Scanner\ScannerDiagnostics;
use App\Services\Scanner\ScannerEngineService;
use App\Services\Scanner\UsernameFormat;
use App\Support\ScanRunStore;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

final class RunValidatorJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout;

    public int $tries;

    // A default preserves compatibility with jobs serialized before scheduling.
    public ?int $scheduledTaskId = null;

    private ?int $executionDeadlineNs = null;

    /**
     * @param  array<string, mixed>  $validatorMeta
     * @param  array<string, mixed>  $options
     */
    public function __construct(
        public readonly string $runId,
        public readonly string $mode,
        public readonly string $validatorKey,
        public readonly array $validatorMeta,
        public readonly string $target,
        public readonly int $targetIndex,
        public readonly int $validatorIndex,
        public readonly array $options = [],
        public readonly int $proxyOffset = 0,
    ) {
        $this->timeout = (int) config('scanner.async.job_timeout', 45);
        $this->tries = (int) config('scanner.async.job_tries', 1);
    }

    public function handle(ScannerEngineService $engine, ProxyManagerService $proxyManager, ScanRunStore $store): void
    {
        if (PhpFfiTransport::selected($this->mode, $this->validatorKey)) {
            $this->executionDeadlineNs = hrtime(true) + max(1, $this->timeout - 5) * 1_000_000_000;
        }
        $scheduler = app(ScanJobScheduler::class);
        if ($this->scheduledTaskId !== null) {
            if (! $scheduler->start($this, $store)) {
                return;
            }
        } else {
            $store->markJobStarted($this->runId);
        }

        try {
            $result = $this->runWithProxyPolicy($engine, $proxyManager);
        } catch (Throwable $e) {
            $result = $this->errorResult(ScannerDiagnostics::exception($e, 'validator.job', $this->diagnosticContext()));
        }

        if ($result->status === 'Error') {
            if (trim($result->reason) === '') {
                $result = $this->errorResult('Validator returned Error without a reason');
            }
            ScannerDiagnostics::event('validator_error', 'validator.result', $this->diagnosticContext() + ['message' => $result->reason]);
        }

        if ($this->scheduledTaskId !== null) {
            $scheduler->finish($this, $store, $result->toArray());
        } else {
            $store->appendResult($this->runId, $result->toArray(), $this->targetIndex, $this->validatorIndex);
        }
    }

    public function failed(?Throwable $exception): void
    {
        if ($exception === null) {
            return;
        }

        $reason = ScannerDiagnostics::exception($exception, 'queue.failed', $this->diagnosticContext());

        if ($this->scheduledTaskId !== null) {
            app(ScanJobScheduler::class)->finish($this, app(ScanRunStore::class), $this->errorResult($reason)->toArray());

            return;
        }

        app(ScanRunStore::class)->appendFailedResult(
            $this->runId,
            $this->errorResult($reason)->toArray(),
            $this->targetIndex,
            $this->validatorIndex,
        );
    }

    private function runWithProxyPolicy(ScannerEngineService $engine, ProxyManagerService $proxyManager): ScanResult
    {
        if (empty($this->options['use_proxy']) || empty($this->options['proxy_list'])
            || UsernameFormat::unsupported($this->mode, $this->validatorKey, $this->target)) {
            return $this->attemptValidator($engine, null);
        }

        return ProxyExecutionPolicy::run(
            proxyManager: $proxyManager,
            options: [...$this->options, '_scanner_deadline_ns' => $this->executionDeadlineNs],
            offset: $this->proxyOffset,
            attempt: fn (?string $proxy): ScanResult => $this->attemptValidator($engine, $proxy),
            errorResult: fn (string $reason): ScanResult => $this->errorResult($reason),
            context: $this->diagnosticContext(),
        );
    }

    private function attemptValidator(ScannerEngineService $engine, ?string $proxy): ScanResult
    {
        try {
            return $engine->runPlannedValidator(
                mode: $this->mode,
                validatorKey: $this->validatorKey,
                target: $this->target,
                options: [
                    ...$this->options,
                    'proxy' => $proxy,
                    '_scanner_deadline_ns' => $this->executionDeadlineNs,
                ],
                proxyLeaseManaged: $proxy !== null,
            );
        } catch (Throwable $e) {
            return $this->errorResult(ScannerDiagnostics::exception($e, 'validator.request', $this->diagnosticContext()));
        }
    }

    private function diagnosticContext(): array
    {
        return ['run_id' => $this->runId, 'mode' => $this->mode, 'module' => $this->validatorKey,
            'target_hash' => hash_hmac('sha256', $this->target, (string) config('app.key', 'scanner')),
            'redact_values' => [$this->target]];
    }

    private function errorResult(string $reason): ScanResult
    {
        return ScanResult::fromArray([
            'target' => $this->target,
            'category' => (string) ($this->validatorMeta['category'] ?? ''),
            'site_name' => (string) ($this->validatorMeta['site_name'] ?? $this->validatorKey),
            'url' => (string) ($this->validatorMeta['url'] ?? ''),
            'status' => 'Error',
            'reason' => $reason,
            'mode' => $this->mode,
            'key' => $this->validatorKey,
        ]);
    }
}
