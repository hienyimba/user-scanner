<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DTO\ScanResult;
use App\Services\Scanner\GatewayTimeout;
use App\Services\Scanner\OxylabsGatewayTrial as Trial;
use App\Services\Scanner\ProxyExecutionPolicy;
use App\Services\Scanner\ProxyManagerService;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\TransferStats;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class OxylabsGatewayTrialTest extends TestCase
{
    private const PROXY = 'http://user:p%40ss@disp.oxylabs.io:8060';

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.stores.file.driver' => 'array']);
    }

    public function test_only_advertised_healthy_candidates_are_used_until_dns_or_trial_expiry(): void
    {
        $this->freezeTime();
        $records = [
            ['ip' => '79.127.200.9', 'ttl' => 0],
            ['ip' => '79.127.200.10', 'ttl' => 9],
            ['ip' => '79.127.200.15', 'ttl' => 60],
            ['ip' => '192.0.2.1', 'ttl' => 60],
        ];
        $checked = [];
        $reachable = static function ($ip) use (&$checked) {
            $checked[] = $ip;

            return $ip === '79.127.200.10';
        };
        $this->assertSame(9, Trial::refresh($records, $reachable, now()->timestamp + 3600));
        $this->assertSame(Trial::HEALTHY_CANDIDATES, $checked);
        $this->assertSame('http://user:p%40ss@79.127.200.10:8060', Trial::wireProxy(self::PROXY));
        $this->assertSame('http://79.127.200.10:80', Trial::wireProxy('http://disp.oxylabs.io:80'));
        foreach (['', 'http://disp.oxylabs.io:secret@other.example:8060', 'https://disp.oxylabs.io:8060'] as $proxy) {
            $this->assertSame($proxy, Trial::wireProxy($proxy));
        }
        $this->travel(9)->seconds();
        $this->assertSame(self::PROXY, Trial::wireProxy(self::PROXY));
        $this->assertSame(2, Trial::refresh($records, $reachable, now()->timestamp + 2));
        $this->travel(2)->seconds();
        $this->assertSame(self::PROXY, Trial::wireProxy(self::PROXY));
        Trial::refresh($records, $reachable, now()->timestamp + 60);
        $this->assertSame(0, Trial::refresh([], $reachable, now()->timestamp + 60));
        $this->assertSame(self::PROXY, Trial::wireProxy(self::PROXY));
        $deadline = now()->timestamp + 4;
        $this->travel(3)->seconds();
        $this->assertSame(1, Trial::refresh($records, $reachable, $deadline));
        $this->travel(1)->seconds();
        $this->assertSame(0, Trial::refresh($records, $reachable, $deadline));
        $this->assertSame(self::PROXY, Trial::wireProxy(self::PROXY));
    }

    public function test_normal_laravel_timeout_preserves_the_lease_and_records_only_observed_fields(): void
    {
        Trial::refresh([['ip' => '79.127.200.10', 'ttl' => 60]], fn () => true, now()->timestamp + 3600);
        $manager = new ProxyManagerService;
        $manager->loadFromText(self::PROXY);
        $observedStats = 0;
        $result = ProxyExecutionPolicy::run($manager, [], 0, function ($proxy) use (&$observedStats) {
            $this->assertSame(self::PROXY, $proxy);
            $client = Http::withOptions(['proxy' => $proxy, 'on_stats' => function () use (&$observedStats) {
                $observedStats++;
            }]);
            $client->setHandler(function ($request, $options) {
                $this->assertSame('http://user:p%40ss@79.127.200.10:8060', $options['proxy']);
                $options['on_stats'](new TransferStats($request, null, 10, 28, [
                    'namelookup_time' => 0.001, 'connect_time' => 0, 'primary_ip' => '',
                    'url' => 'https://private.invalid/secret',
                ]));

                return new RejectedPromise(new ConnectException('Request timed out', $request));
            });
            try {
                $client->get('https://fixture.invalid');
                $this->fail('Expected the fixture timeout');
            } catch (ConnectionException) {
                return new ScanResult('fixture', 'test', 'fixture', '', 'Error', 'Request timeout');
            }
        }, fn ($reason) => new ScanResult('fixture', 'test', 'fixture', '', 'Error', $reason));
        $this->assertSame(1, $observedStats);
        $this->assertCount(1, $result->metadata['attempts']);
        $expected = ['gateway_ip' => '79.127.200.10', 'ip_source' => 'selected', 'stage' => 'name_resolved'];
        $this->assertSame($expected, $result->metadata['gateway_timeout']);
        $this->assertSame($expected, $result->metadata['attempts'][0]['gateway_timeout']);
        $this->assertSame(sha1('disp.oxylabs.io:8060'), $result->metadata['attempts'][0]['proxy_id']);
    }

    public function test_unpinned_timeouts_do_not_guess_the_ip_or_retain_a_previous_transfer(): void
    {
        $timeout = new GatewayTimeout;
        $timeout->record(self::PROXY, 28, ['primary_ip' => '79.127.200.9', 'connect_time' => 0.1, 'pretransfer_time' => 0.2]);
        $this->assertSame(['gateway_ip' => '79.127.200.9', 'ip_source' => 'connected_peer', 'stage' => 'before_first_byte'], $timeout->details);
        $timeout->record(self::PROXY, 28, ['primary_ip' => '192.0.2.3']);
        $this->assertSame(['gateway_ip' => null, 'ip_source' => 'unknown', 'stage' => 'unknown'], $timeout->details);
        $timeout->record(self::PROXY, 0, []);
        $this->assertNull($timeout->details);
        $timeout->record('', 28, ['primary_ip' => '79.127.200.9']);
        $this->assertNull($timeout->details);
    }
}
