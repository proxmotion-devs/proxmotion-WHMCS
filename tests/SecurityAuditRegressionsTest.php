<?php

namespace Proxmotion\Whmcs\Tests;

require_once __DIR__ . '/bootstrap.php';

use Proxmotion\Whmcs\ApiClient;
use Proxmotion\Whmcs\ApiException;
use Proxmotion\Whmcs\Module;
use Proxmotion\Whmcs\Transport;
use Proxmotion\Whmcs\WebhookReceiver;
use Proxmotion\Whmcs\WebhookSignature;

/**
 * Regression tests for post-audit security and bug fixes in the WHMCS module.
 */
class SecurityAuditRegressionsTest extends ModuleTestCase
{
    public function test_client_area_custom_actions_reject_get_requests_outside_admin_area()
    {
        $previousMethod = $_SERVER['REQUEST_METHOD'] ?? null;
        $_SERVER['REQUEST_METHOD'] = 'GET';

        try {
            $params = $this->params();
            $expected = 'This request is not valid. Reload the page and try again.';

            $this->assertSame($expected, proxmotion_Start($params));
            $this->assertSame($expected, proxmotion_Stop($params));
            $this->assertSame($expected, proxmotion_Reboot($params));
            $this->assertSame($expected, proxmotion_Shutdown($params));
            $this->assertSame($expected, proxmotion_ResetPassword($params));
            $this->assertSame($expected, proxmotion_Console($params));
            $this->assertSame($expected, proxmotion_Firewall($params));
            $this->assertSame($expected, proxmotion_SshKeys($params));
            $this->assertSame($expected, proxmotion_Snapshots($params));
            $this->assertSame($expected, proxmotion_Backups($params));
        } finally {
            if ($previousMethod === null) {
                unset($_SERVER['REQUEST_METHOD']);
            } else {
                $_SERVER['REQUEST_METHOD'] = $previousMethod;
            }
        }
    }

    public function test_webhook_routes_to_matching_whmcs_server_by_service_server_id()
    {
        $secret = 'whsec_0123456789abcdefghijklmnopqrstuvwxyzABCD';
        $now = 1800000000;

        $store = new FakeWebhookStore();
        $store->servers = [
            ['serverid' => 3, 'serverhostname' => 'panel1.example.com', 'serversecure' => true, 'serverport' => '', 'serverpassword' => 'pmx_token1', 'serveraccesshash' => $secret],
            ['serverid' => 4, 'serverhostname' => 'panel2.example.com', 'serversecure' => true, 'serverport' => '', 'serverpassword' => 'pmx_token2', 'serveraccesshash' => $secret],
        ];
        $store->services[99] = ['id' => 99, 'userid' => 7, 'domain' => 'web2.example.com', 'status' => 'Pending', 'server' => 4];

        $this->api->on('GET /servers?external_id=99', 200, ['data' => [$this->server(['external_id' => '99'])]]);

        $calledHosts = [];
        $receiver = new WebhookReceiver(
            $store,
            function (array $serverParams) use (&$calledHosts) {
                $calledHosts[] = $serverParams['serverhostname'];

                return new ApiClient(Module::baseUrl($serverParams) . '/api/v1', (string) $serverParams['serverpassword'], $this->api);
            },
            function () use ($now) {
                return $now;
            }
        );

        $body = (string) json_encode([
            'id' => 'evt-multi-server-1',
            'event' => 'server.provisioned',
            'data' => [
                'server' => ['id' => self::SERVER_ID, 'external_id' => '99'],
            ],
        ]);

        $response = $receiver->handle('POST', [
            'proxmotion-signature' => WebhookSignature::header($secret, $body, $now),
        ], $body);

        $this->assertSame(200, $response['status']);
        $this->assertSame(['panel2.example.com'], $calledHosts);
    }

    public function test_webhook_rejects_empty_event_id_or_name()
    {
        $secret = 'whsec_0123456789abcdefghijklmnopqrstuvwxyzABCD';
        $now = 1800000000;

        $store = new FakeWebhookStore();
        $store->servers = [
            ['serverid' => 3, 'serverhostname' => 'panel.example.com', 'serversecure' => true, 'serverport' => '', 'serverpassword' => 'pmx_token', 'serveraccesshash' => $secret],
        ];

        $receiver = new WebhookReceiver(
            $store,
            function (array $serverParams) {
                return new ApiClient(Module::baseUrl($serverParams) . '/api/v1', (string) $serverParams['serverpassword'], $this->api);
            },
            function () use ($now) {
                return $now;
            }
        );

        foreach ([
            ['id' => '   ', 'event' => 'ping', 'data' => []],
            ['id' => 'evt-1', 'event' => '   ', 'data' => []],
        ] as $payload) {
            $body = (string) json_encode($payload);
            $response = $receiver->handle('POST', [
                'proxmotion-signature' => WebhookSignature::header($secret, $body, $now),
            ], $body);
            $this->assertSame(400, $response['status']);
        }
    }

    public function test_reset_password_throws_when_task_fails()
    {
        $this->serviceHas($this->server());
        $this->api->on('POST /servers/' . self::SERVER_ID . '/password', 202, ['data' => ['id' => 'task-1', 'status' => 'queued']]);
        $this->api->on('GET /tasks/task-1', 200, ['data' => ['id' => 'task-1', 'status' => 'failed', 'error' => 'Guest agent timed out']]);

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('Guest agent timed out');

        $this->module()->resetPassword();
    }

    public function test_client_area_degrades_gracefully_when_optional_endpoints_fail()
    {
        $this->api = new FakeTransport();
        $this->serviceHas($this->server());
        $this->api->on('GET /servers/' . self::SERVER_ID, 200, ['data' => $this->server()]);
        $this->api->on('GET /os-templates?server=' . self::SERVER_ID, 403, ['message' => 'Missing scope']);
        $this->api->on('GET /servers/' . self::SERVER_ID . '/apps', 403, ['message' => 'Missing scope']);
        $this->api->on('GET /apps?server=' . self::SERVER_ID, 403, ['message' => 'Missing scope']);
        $this->api->on('GET /servers/' . self::SERVER_ID . '/firewall', 500, ['message' => 'Server error']);
        $this->api->on('GET /servers/' . self::SERVER_ID . '/ssh-keys', 500, ['message' => 'Server error']);
        $this->api->on('GET /servers/' . self::SERVER_ID . '/snapshots', 500, ['message' => 'Server error']);
        $this->api->on('GET /servers/' . self::SERVER_ID . '/backups', 500, ['message' => 'Server error']);
        $this->api->on('GET /servers/' . self::SERVER_ID . '/usage?range=day', 500, ['message' => 'Server error']);

        $result = $this->module()->clientArea();

        $this->assertSame('templates/overview.tpl', $result['tabOverviewReplacementTemplate']);
        $this->assertNull($result['templateVariables']['pmx']['error']);
        $this->assertSame('web1.example.com', $result['templateVariables']['pmx']['server']['hostname']);
        $this->assertNull($result['templateVariables']['pmx']['firewall']);
        $this->assertNull($result['templateVariables']['pmx']['sshKeys']);
    }

    public function test_ssh_keys_rejects_stale_state_hash()
    {
        $this->serviceHas($this->server());
        $this->api->on('GET /servers/' . self::SERVER_ID . '/ssh-keys', 200, [
            'data' => [
                'ssh_keys' => [
                    ['public_key' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIMockKey user@host', 'fingerprint' => 'SHA256:abc'],
                ],
                'max_keys' => 20,
            ],
        ]);

        $result = $this->module()->sshKeys([
            'op' => 'add',
            'public_key' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOtherKey other@host',
            'state_hash' => 'stale-hash-value',
        ]);

        $this->assertSame('The SSH keys changed in the meantime. Reload the page and try again.', $result);
    }

    public function test_base_url_handles_string_falsy_serversecure_values()
    {
        $this->assertSame('http://panel.example.com', Module::baseUrl($this->params(['serversecure' => '0'])));
        $this->assertSame('http://panel.example.com', Module::baseUrl($this->params(['serversecure' => 'off'])));
        $this->assertSame('http://panel.example.com', Module::baseUrl($this->params(['serversecure' => ''])));
        $this->assertSame('https://panel.example.com', Module::baseUrl($this->params(['serversecure' => 'on'])));
        $this->assertSame('https://panel.example.com', Module::baseUrl($this->params(['serversecure' => '1'])));
    }

    public function test_api_client_rejects_invalid_json_on_200_and_masks_fallback_secrets()
    {
        $rawTransport = new class () implements Transport {
            public function send(string $method, string $url, array $headers, ?string $body): array
            {
                return [
                    'status' => 200,
                    'body' => '{"root_password":"p1","inputs":{"db_pass":"p2"},"value":"p3","content_base64":"cDQ="} trailing',
                ];
            }
        };

        $client = new ApiClient('https://panel.example.com/api/v1', 'pmx_token', $rawTransport);

        try {
            $client->locations();
            $this->fail('Expected ApiException on malformed JSON response');
        } catch (ApiException $e) {
            $this->assertStringContainsString('invalid JSON', $e->getMessage());
        }

        $logged = (string) $GLOBALS['whmcs_calls']['logModuleCall'][0]['response'];
        $this->assertStringNotContainsString('p1', $logged);
        $this->assertStringNotContainsString('p2', $logged);
        $this->assertStringNotContainsString('p3', $logged);
        $this->assertStringNotContainsString('cDQ=', $logged);
    }

    public function test_all_servers_yields_lazily_as_generator()
    {
        $this->api->on('GET /servers?page=1', 200, [
            'data' => [$this->server(['id' => 'srv-1'])],
            'meta' => ['current_page' => 1, 'last_page' => 2],
        ]);
        $this->api->on('GET /servers?page=2', 200, [
            'data' => [$this->server(['id' => 'srv-2'])],
            'meta' => ['current_page' => 2, 'last_page' => 2],
        ]);

        $client = new ApiClient('https://panel.example.com/api/v1', 'pmx_token', $this->api);
        $gen = $client->allServers();

        $this->assertInstanceOf(\Generator::class, $gen);
        $ids = [];
        foreach ($gen as $server) {
            $ids[] = $server['id'];
        }
        $this->assertSame(['srv-1', 'srv-2'], $ids);
    }

    public function test_app_file_falls_back_to_download_when_filename_is_only_dots()
    {
        $this->serviceHas($this->server());
        $this->api->on('GET /servers/' . self::SERVER_ID . '/apps/inst-1', 200, [
            'data' => [
                'id' => 'inst-1',
                'outputs' => [
                    [
                        'key' => 'config',
                        'filename' => '....',
                        'content_base64' => base64_encode('hello'),
                    ],
                ],
            ],
        ]);

        $file = $this->module()->appFile('inst-1', 'config');

        $this->assertNotNull($file);
        $this->assertSame('download', $file['filename']);
        $this->assertSame('hello', $file['content']);
    }

    public function test_overview_template_escapes_all_confirm_attributes_for_html_and_js()
    {
        $template = (string) file_get_contents(__DIR__ . '/../modules/servers/proxmotion/templates/overview.tpl');
        preg_match_all('/confirm\([^)]+\)/', $template, $matches);

        $this->assertNotEmpty($matches[0]);
        foreach ($matches[0] as $confirm) {
            $this->assertStringContainsString("|escape:'javascript'|escape", $confirm, 'Confirm expression missing HTML escape: ' . $confirm);
        }
    }
}
