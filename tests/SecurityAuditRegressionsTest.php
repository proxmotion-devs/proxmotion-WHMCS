<?php

namespace Proxmotion\Whmcs\Tests;

require_once __DIR__ . '/bootstrap.php';

use Proxmotion\Whmcs\ApiClient;
use Proxmotion\Whmcs\ApiException;
use Proxmotion\Whmcs\BatchTransport;
use Proxmotion\Whmcs\Module;
use Proxmotion\Whmcs\Transport;
use Proxmotion\Whmcs\UsageChart;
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

    public function test_firewall_and_ssh_keys_require_non_empty_state_hash_for_destructive_mutations()
    {
        $this->serviceHas($this->server());
        $this->api->on('GET /servers/' . self::SERVER_ID . '/firewall', 200, ['data' => ['default_policy' => 'drop', 'rules' => [['action' => 'accept', 'protocol' => 'tcp', 'port' => '22', 'source' => null, 'comment' => null]], 'app_rules' => []]]);
        $this->api->on('GET /servers/' . self::SERVER_ID . '/ssh-keys', 200, ['data' => ['ssh_keys' => [['type' => 'ssh-ed25519', 'fingerprint' => 'SHA256:ed', 'comment' => '', 'public_key' => 'ssh-ed25519 AAAA test@example.com']], 'max_keys' => 20]]);

        $this->assertSame(
            'The firewall rules changed in the meantime. Reload the page and try again.',
            $this->module()->firewall(['op' => 'delete', 'index' => '0'])
        );
        $this->assertSame(
            'The firewall rules changed in the meantime. Reload the page and try again.',
            $this->module()->firewall(['op' => 'ruleset', 'ruleset' => 'rs-1', 'mode' => 'replace'])
        );
        $this->assertSame(
            'The SSH keys changed in the meantime. Reload the page and try again.',
            $this->module()->sshKeys(['op' => 'delete', 'fingerprint' => 'SHA256:ed'])
        );
        $this->assertNotContains('PUT /servers/' . self::SERVER_ID . '/firewall', $this->api->sent());
        $this->assertNotContains('POST /servers/' . self::SERVER_ID . '/firewall/ruleset', $this->api->sent());
        $this->assertNotContains('PUT /servers/' . self::SERVER_ID . '/ssh-keys', $this->api->sent());
    }

    public function test_create_syncs_pending_active_paid_addons_when_service_store_is_attached()
    {
        $this->serviceHas(null);
        $this->api->on('POST /servers', 202, [
            'data' => [
                'id' => 'task-uuid',
                'type' => 'create',
                'status' => 'queued',
                'server' => ['id' => self::SERVER_ID, 'hostname' => 'web1.example.com'],
            ],
        ]);
        $this->api->on('POST /servers/' . self::SERVER_ID . '/app-entitlements', 201, ['data' => ['id' => 'ent-1', 'active' => true]]);

        $store = new FakeServiceStore();
        $store->activeAddons = [42 => [501 => 12]];

        $module = $this->module(['configoption6' => '12=cpanel']);
        $module->setServiceStore($store);

        $this->assertSame('success', $module->create());
        $this->assertSame(['app' => 'cpanel', 'reference' => 'whmcs-addon-501'], $this->api->last('POST /servers/' . self::SERVER_ID . '/app-entitlements')['body']);
    }

    public function test_non_scalar_inputs_and_empty_installation_return_clean_errors()
    {
        $this->serviceHas($this->server());

        $this->assertSame('Please choose an app installation.', $this->module()->cancelApp(['installation' => ['nested']]));
        $this->assertSame('Please choose an app installation.', $this->module()->retryApp(['installation' => '']));
        $this->assertNull($this->module()->appFile('', 'config'));
    }

    public function test_client_area_survives_fetch_password_api_failure()
    {
        $server = $this->server(['root_password_available' => true]);
        $this->serviceHas($server);
        $this->api->on('GET /servers/' . self::SERVER_ID, 200, ['data' => $server]);
        $this->api->on('GET /os-templates?server=' . self::SERVER_ID, 200, ['data' => []]);
        $this->api->on('GET /servers/' . self::SERVER_ID . '/apps', 200, ['data' => []]);
        $this->api->on('GET /apps?server=' . self::SERVER_ID, 200, ['data' => []]);
        $this->api->on('GET /servers/' . self::SERVER_ID . '/password', 500, ['message' => 'Internal error.']);

        $vars = $this->module()->clientArea()['templateVariables']['pmx'];

        $this->assertNull($vars['error']);
        $this->assertNotNull($vars['server']);
        $this->assertContains('GET /servers/' . self::SERVER_ID . '/password', $this->api->sent());
    }

    public function test_usage_chart_handles_missing_point_timestamps_without_warnings()
    {
        $format = function (float $value): string {
            return (string) $value;
        };
        $time = function (string $iso): string {
            return $iso;
        };

        $line = UsageChart::line([['cpu_percent' => 12.5]], ['cpu_percent' => 'CPU'], '2026-10-14T12:00:00Z', '2026-10-15T12:00:00Z', 300, 100.0, $format, $time);
        $bars = UsageChart::bars([['rx_bytes' => 1024, 'tx_bytes' => 2048]], ['rx_bytes' => 'In', 'tx_bytes' => 'Out'], '2026-10-14T12:00:00Z', '2026-10-15T12:00:00Z', $format, $time);

        $this->assertStringContainsString('<svg', $line);
        $this->assertStringContainsString('<svg', $bars);
    }

    public function test_api_client_get_many_uses_batch_transport()
    {
        $transport = new class () implements Transport, BatchTransport {
            /** @var bool */
            public $batchCalled = false;

            public function send(string $method, string $url, array $headers, ?string $body): array
            {
                return ['status' => 500, 'body' => ''];
            }

            public function sendMany(array $requests): array
            {
                $this->batchCalled = true;
                $results = [];
                foreach ($requests as $key => $request) {
                    $results[$key] = ['status' => 200, 'body' => (string) json_encode(['data' => ['path' => $request['url']]])];
                }

                return $results;
            }
        };

        $client = new ApiClient('https://panel.example.com/api/v1', 'pmx_token', $transport);
        $responses = $client->getMany(['a' => '/locations', 'b' => '/packages']);

        $this->assertTrue($transport->batchCalled);
        $this->assertIsArray($responses['a']);
        $this->assertIsArray($responses['b']);
        $this->assertSame('https://panel.example.com/api/v1/locations', $responses['a']['data']['path']);
        $this->assertSame('https://panel.example.com/api/v1/packages', $responses['b']['data']['path']);
    }

    public function test_a_redirect_is_an_error_not_a_success()
    {
        $this->serviceHas($this->server());
        $this->api->on('POST /servers/' . self::SERVER_ID . '/suspend', 301);

        try {
            $this->module()->suspend();
            $this->fail('A redirect must not count as done.');
        } catch (ApiException $e) {
            $this->assertSame(301, $e->getCode());
        }
    }

    public function test_the_create_succeeds_when_steps_after_it_fail()
    {
        $this->serviceHas(null);
        $this->api->on('POST /servers', 202, $this->task('create'));
        $this->api->on('GET /servers/' . self::SERVER_ID . '/password', 403, ['message' => 'This token lacks the servers:secrets scope.']);

        $this->assertSame('success', $this->module(['password' => 'short'])->create());
        $this->assertCount(1, $GLOBALS['whmcs_calls']['logActivity']);
        $this->assertStringContainsString('could not store the root password', $GLOBALS['whmcs_calls']['logActivity'][0]['message']);
    }

    public function test_the_console_redirect_only_goes_to_the_panel()
    {
        $base = 'https://panel.example.com/api/v1';

        $this->assertTrue(proxmotion_isPanelUrl('https://panel.example.com/console/abc?signature=x', $base));
        $this->assertFalse(proxmotion_isPanelUrl('https://evil.example\\@panel.example.com/console', $base));
        $this->assertFalse(proxmotion_isPanelUrl('https://user:pass@panel.example.com/console', $base));
        $this->assertFalse(proxmotion_isPanelUrl('http://panel.example.com/console', $base));
        $this->assertFalse(proxmotion_isPanelUrl('https://panel.example.com:8443/console', $base));
        $this->assertFalse(proxmotion_isPanelUrl('https://other.example.com/console', $base));
        $this->assertFalse(proxmotion_isPanelUrl("https://panel.example.com/a\nb", $base));
    }

    public function test_a_download_may_have_an_address_of_its_own()
    {
        $base = 'https://panel.example.com';
        $path = '/0199a000-0000-7000-8000-000000000001/0199a000-0000-7000-8000-00000000000b';
        $signed = $path . '?expires=1&nonce=n&signature=s';

        foreach (['https://panel.example.com', 'https://mirror.example.com', 'https://mirror.example.com:8443'] as $address) {
            $this->assertTrue(proxmotion_isDownloadUrl($address . $signed, $base), $address);
            // The console keeps to the panel.
            $this->assertSame($address === $base, proxmotion_isPanelUrl($address . $signed, $base), $address);
        }

        $this->assertTrue(proxmotion_isDownloadUrl('http://mirror.example.com' . $signed, 'http://panel.example.com'));
        $this->assertTrue(proxmotion_isDownloadUrl('https://panel.example.com/backup-download?nonce=n&signature=s', $base), 'Panels before 1.0.9.');

        foreach ([
            'http://mirror.example.com' . $signed,
            'https://user:pass@mirror.example.com' . $signed,
            'https://evil.example\\@mirror.example.com' . $signed,
            'https://mirror.example.com' . $path,
            'https://mirror.example.com/login?signature=s',
            'https://mirror.example.com/x' . $signed,
            "https://mirror.example.com" . $signed . "\nX: y",
            'javascript:alert(1)',
        ] as $url) {
            $this->assertFalse(proxmotion_isDownloadUrl($url, $base), $url);
        }
    }

    public function test_a_refused_link_is_explained_in_the_module_log_without_the_link()
    {
        proxmotion_logRefusedUrl('console', 'https://panel.example.com:8443/console/abc?signature=secret', 'https://internal.example.com');

        $logged = (string) json_encode($GLOBALS['whmcs_calls']['logModuleCall'], JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('https://panel.example.com:8443,', $logged);
        $this->assertStringContainsString('https://internal.example.com', $logged);
        $this->assertStringNotContainsString('signature', $logged);
    }

    public function test_the_api_used_within_a_customers_request_is_still_the_customer()
    {
        $this->assertTrue(proxmotion_isStaff(true, false));
        $this->assertTrue(proxmotion_isStaff(false, true));
        $this->assertFalse(proxmotion_isStaff(false, false));

        $_SESSION['uid'] = 7;

        try {
            $this->assertFalse(proxmotion_isStaff(false, true));
            $this->assertTrue(proxmotion_isStaff(true, true));
        } finally {
            unset($_SESSION['uid']);
        }
    }

    public function test_a_password_reset_is_given_time_to_finish()
    {
        $this->serviceHas($this->server());
        $this->api->on('POST /servers/' . self::SERVER_ID . '/password', 202, $this->task('reset_password'));

        for ($poll = 0; $poll < 5; $poll++) {
            $this->api->on('GET /tasks/task-uuid', 200, $this->task('reset_password', 'running'));
        }

        $this->api->on('GET /tasks/task-uuid', 200, $this->task('reset_password', 'succeeded'));
        $this->api->on('GET /servers/' . self::SERVER_ID . '/password', 200, ['data' => ['root_password' => 'random-from-proxmotion']]);

        $this->assertSame('success', $this->module()->resetPassword());
        $this->assertSame('random-from-proxmotion', $this->localApiCalls()[0]['values']['servicepassword']);
    }

    public function test_a_bare_ipv6_server_address_gets_brackets()
    {
        $this->assertSame('https://[2001:db8::10]', Module::baseUrl($this->params(['serverhostname' => '2001:db8::10'])));
        $this->assertSame('https://[2001:db8::10]:8443', Module::baseUrl($this->params(['serverhostname' => '2001:db8::10', 'serverport' => '8443'])));
        $this->assertSame('https://panel.example.com:8443', Module::baseUrl($this->params(['serverport' => '8443'])));
    }

    public function test_secrets_in_a_cut_off_answer_never_reach_the_module_log()
    {
        $transport = new class implements Transport {
            public function send(string $method, string $url, array $headers, ?string $body): array
            {
                return ['status' => 200, 'body' => '{"data":{"root_password":"abc}def-secret'];
            }
        };

        try {
            (new ApiClient('https://panel.example.com/api/v1', 'pmx_token', $transport))->fetchPassword(self::SERVER_ID);
        } catch (ApiException $e) {
        }

        $logged = json_encode($GLOBALS['whmcs_calls']['logModuleCall']);
        $this->assertStringNotContainsString('def-secret', (string) $logged);
    }

    public function test_a_password_of_twelve_turkish_letters_is_long_enough()
    {
        $this->assertSame(12, \Proxmotion\Whmcs\ServerOrder::characters('çğıöşüÇĞİÖŞÜ'));
    }
}
