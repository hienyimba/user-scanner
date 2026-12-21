<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DTO\ScanResult;
use App\Services\Scanner\GatewayTimeout;
use App\Services\Scanner\NativeTransportException;
use App\Services\Scanner\ProxyExecutionPolicy;
use App\Services\Scanner\ProxyManagerService;
use App\Services\Scanner\Validators\Generated\Manual\Email\UnavatarEmailValidator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class UnavatarDiagnosticsTest extends TestCase
{
    public static function timeoutStages(): array
    {
        return [
            [[], 'Request timeout'],
            [['namelookup_time' => 0.001], 'Request timeout'],
            [['connect_time' => 0.01], 'Request timeout'],
            [['pretransfer_time' => 0.02], 'Request timeout while waiting for the first response byte'],
            [['starttransfer_time' => 0.03], 'Request timeout while receiving the response'],
        ];
    }

    #[DataProvider('timeoutStages')]
    public function test_timeout_reason_uses_observed_stage_and_preserves_diagnostics(array $stats, string $reason): void
    {
        $target = 'private+fixture@example.test';
        $proxy = 'http://disp.oxylabs.io:8060';
        $attempts = 0;
        Http::fake(function () use ($stats, $proxy, $target, &$attempts) {
            $attempts++;
            Context::getHidden(GatewayTimeout::class)->record($proxy, 28, $stats);
            throw new NativeTransportException('Operation timed out for '.$target, [
                'curl_code' => 28, 'route' => 'proxy', 'failure_phase' => 'transfer', 'detail' => 'timed_out',
            ]);
        });
        config(['scanner.proxies.behavior.max_retry_per_module' => 0]);
        $manager = new ProxyManagerService;
        $result = ProxyExecutionPolicy::runExplicit($manager, $proxy,
            fn ($wire) => (new UnavatarEmailValidator)->check($target, ['proxy' => $wire]),
            fn ($message) => new ScanResult($target, 'social', 'Unavatar', '', 'Error', $message, mode: 'email', key: 'unavatar'),
            ['mode' => 'email', 'module' => 'unavatar']);

        self::assertSame('Error', $result->status);
        self::assertSame($reason, $result->reason);
        self::assertSame(28, $result->metadata['transport_error']['curl_code']);
        self::assertSame('transfer', $result->metadata['transport_error']['failure_phase']);
        self::assertSame(null, $result->metadata['gateway_timeout']['gateway_ip']);
        self::assertSame('unknown', $result->metadata['gateway_timeout']['ip_source']);
        self::assertStringNotContainsString($target, json_encode([$result->reason, $result->metadata]));
        self::assertSame(1, $attempts);
    }

    public function test_timeout_without_observation_is_neutral_and_other_failures_are_redacted(): void
    {
        $target = 'private+fixture@example.test';
        $messages = ['timeout', 'Operation timed out', 'Could not connect to '.$target];
        Http::fake(function () use (&$messages) {
            throw new ConnectionException(array_shift($messages));
        });
        foreach (['Request timeout', 'Request timeout', 'Could not connect to [TARGET]'] as $expected) {
            $result = (new UnavatarEmailValidator)->check($target);
            self::assertSame('Error', $result->status);
            self::assertSame($expected, $result->reason);
            self::assertArrayNotHasKey('http_status', $result->metadata);
            self::assertArrayNotHasKey('transport_error', $result->metadata);
        }
    }

    public function test_rate_limit_keeps_retry_after_and_success_contract_is_unchanged(): void
    {
        Http::fakeSequence()->push('', 429, ['Retry-After' => '3600'])
            ->push(['url' => 'https://avatars.githubusercontent.com/u/1'])
            ->push('', 404)->push('<html>Welcome</html>');
        $validator = new UnavatarEmailValidator;
        $result = $validator->check('fixture@example.test');
        self::assertSame('Error', $result->status);
        self::assertSame(429, $result->metadata['http_status']);
        self::assertSame(3600, $result->metadata['retry_after_seconds']);
        self::assertSame('Registered', $validator->check('fixture@example.test')->status);
        self::assertSame('Not Registered', $validator->check('fixture@example.test')->status);
        self::assertSame('Error', $validator->check('fixture@example.test')->status);
        Http::assertSentCount(4);
    }
}
