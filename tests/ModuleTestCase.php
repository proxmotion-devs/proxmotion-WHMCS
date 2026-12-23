<?php

namespace Proxmotion\Whmcs\Tests;

use PHPUnit\Framework\TestCase;
use Proxmotion\Whmcs\ApiClient;
use Proxmotion\Whmcs\Module;

/**
 * WHMCS module tests with the Proxmotion API faked (FakeTransport).
 */
abstract class ModuleTestCase extends TestCase
{
    const SERVER_ID = '9b2f2c1e-0000-4000-8000-000000000001';

    const PACKAGE_ID = '9b2f2c1e-0000-4000-8000-0000000000a1';

    /** @var FakeTransport */
    protected $api;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freshApi();
        $GLOBALS['whmcs_calls'] = ['logModuleCall' => [], 'localAPI' => [], 'logActivity' => []];
        unset($GLOBALS['CONFIG']);
    }

    /**
     * A new fake API; the client area of an active server always shows its
     * firewall (docs/adr/0035) and SSH keys (docs/adr/0049), so empty ones
     * are there by default.
     */
    protected function freshApi(): void
    {
        $this->api = new FakeTransport();
        $this->api->on('GET /servers/' . self::SERVER_ID . '/firewall', 200, ['data' => ['default_policy' => 'accept', 'rules' => [], 'app_rules' => []]]);
        $this->api->on('GET /firewall-rulesets', 200, ['data' => []]);
        $this->api->on('GET /servers/' . self::SERVER_ID . '/ssh-keys', 200, ['data' => ['ssh_keys' => [], 'max_keys' => 20]]);
        // And its snapshots (docs/adr/0051), here none allowed.
        $this->api->on('GET /servers/' . self::SERVER_ID . '/snapshots', 200, ['data' => ['snapshots' => [], 'slots' => 0, 'unavailable_reason' => 'Snapshots are not part of this server\'s plan.']]);
        // And its backups (docs/adr/0051 §4), here none allowed.
        $this->api->on('GET /servers/' . self::SERVER_ID . '/backups', 200, ['data' => ['backups' => [], 'slots' => 0, 'unavailable_reason' => 'Backups are not part of this server\'s plan.']]);
        // And its usage history (docs/adr/0050), here with nothing recorded.
        $this->api->on('GET /servers/' . self::SERVER_ID . '/usage?range=day', 200, ['data' => ['range' => 'day', 'interval_seconds' => 300, 'from' => '2026-10-14T12:00:00+03:00', 'to' => '2026-10-15T12:00:00+03:00', 'points' => [], 'traffic' => ['interval' => 'hour', 'buckets' => []]]]);
    }

    /**
     * WHMCS module parameters of service 42.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    protected function params(array $overrides = []): array
    {
        return array_replace([
            'serviceid' => 42,
            'userid' => 7,
            'domain' => 'web1.example.com',
            'password' => 'a-long-whmcs-password',
            'serverhostname' => 'panel.example.com',
            'serverip' => '',
            'serversecure' => 'on',
            'serverport' => '',
            'serverpassword' => 'pmx_secret-token-value',
            'serveraccesshash' => '',
            'configoption1' => self::PACKAGE_ID,
            'configoption2' => 'location-uuid',
            'configoption3' => 'os-uuid',
            'configoption4' => 'default',
            'configoptions' => [],
            'customfields' => [],
            'clientsdetails' => ['language' => 'english'],
        ], $overrides);
    }

    /**
     * @param array<string, mixed> $params
     */
    protected function module(array $params = []): Module
    {
        $params = $this->params($params);

        return new Module($params, new ApiClient(Module::baseUrl($params) . '/api/v1', 'pmx_secret-token-value', $this->api), function () {
        });
    }

    /**
     * GET /servers?external_id=42 answering with this server (or none).
     *
     * @param array<string, mixed>|null $server
     */
    protected function serviceHas(?array $server): void
    {
        $this->api->on('GET /servers?external_id=42', 200, ['data' => $server === null ? [] : [$server]]);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    protected function server(array $overrides = []): array
    {
        return array_replace([
            'id' => self::SERVER_ID,
            'external_id' => '42',
            'hostname' => 'web1.example.com',
            'status' => 'active',
            'power_state' => 'running',
            'location' => ['id' => 'location-uuid', 'name' => 'Istanbul'],
            'os_template' => ['id' => 'os-uuid', 'name' => 'Ubuntu 24.04'],
            'resources' => ['cpu_cores' => 2, 'memory_mib' => 4096, 'disk_mib' => 40960, 'port_speed_mbps' => 1000, 'traffic_bytes' => null],
            'addresses' => [['address' => '203.0.113.10', 'version' => 4, 'prefix' => 24, 'gateway' => '203.0.113.1', 'ptr' => null]],
            'root_password_available' => false,
        ], $overrides);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    protected function task(string $type, string $status = 'queued', array $overrides = []): array
    {
        return ['data' => array_replace([
            'id' => 'task-uuid',
            'type' => $type,
            'status' => $status,
            'server' => ['id' => self::SERVER_ID, 'external_id' => '42', 'status' => 'active'],
            'steps' => [],
            'error' => null,
        ], $overrides)];
    }

    /**
     * @return list<array{command: string, values: array<string, mixed>}>
     */
    protected function localApiCalls(): array
    {
        return $GLOBALS['whmcs_calls']['localAPI'];
    }
}
