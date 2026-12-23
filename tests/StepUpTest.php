<?php

namespace Proxmotion\Whmcs\Tests;

require_once __DIR__ . '/bootstrap.php';

use Proxmotion\Whmcs\ApiException;
use Proxmotion\Whmcs\ClientAreaPresenter;
use Proxmotion\Whmcs\Lang;
use Proxmotion\Whmcs\Module;
use Proxmotion\Whmcs\StepUp;
use Proxmotion\Whmcs\VerificationRequired;

/**
 * Sensitive customer actions need an emailed one-time code (docs/adr/0075).
 */
class StepUpTest extends ModuleTestCase
{
    /** @var FakeStepUpStore */
    private $store;

    /** @var int */
    private $now = 1800000000;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = new FakeStepUpStore();
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $context
     */
    private function stepUp(array $input = [], array $context = []): StepUp
    {
        return new StepUp($this->store, Lang::forParams($this->params()), 'server-secret', array_replace(['client' => 7, 'service' => 42, 'session' => 'session-a', 'address' => '192.0.2.10'], $context), $input, function () {
            return $this->now;
        });
    }

    /**
     * The challenge a refused request leaves, with what the customer reads.
     *
     * @return array{0: string, 1: string}
     */
    private function refused(callable $request): array
    {
        try {
            $request();
        } catch (VerificationRequired $e) {
            return [$e->challenge(), $e->getMessage()];
        } catch (ApiException $e) {
            return ['', $e->getMessage()];
        }

        $this->fail('The action was not refused.');
    }

    /**
     * A sent challenge and its code.
     *
     * @return array{pmx_challenge: string, pmx_code: string}
     */
    private function challenge(string $operation = 'reinstall', array $parameters = ['os' => 'a']): array
    {
        list($id) = $this->refused(function () use ($operation, $parameters) {
            $this->stepUp()->authorize($operation, $parameters);
        });
        $sent = end($this->store->sent);

        return ['pmx_challenge' => $id, 'pmx_code' => $sent['code']];
    }

    public function test_a_code_is_emailed_and_opens_the_action_once()
    {
        $form = $this->challenge();
        $mail = $this->store->sent[0];

        $this->assertSame([7, 42], [$mail['client'], $mail['service']]);
        $this->assertMatchesRegularExpression('/^\d{8}$/', $mail['code']);
        $this->assertStringContainsString($mail['code'], $mail['message']);
        $this->assertStringContainsString('reinstall the server (service #42)', $mail['message']);
        $this->assertStringNotContainsString($mail['code'], $mail['subject']);

        $key = $this->stepUp($form)->authorize('reinstall', ['os' => 'a']);
        $this->assertSame('whmcs-42-reinstall-' . $form['pmx_challenge'], $key);

        // The answer got lost: the same key again, but only for a while and only for repeatable actions.
        $this->assertSame($key, $this->stepUp($form)->authorize('reinstall', ['os' => 'a']));
        $this->refused(function () use ($form) {
            $this->stepUp($form)->authorize('reinstall', ['os' => 'a'], false);
        });
        $this->refused(function () use ($form) {
            $this->stepUp(['pmx_code' => '00000000x'] + $form)->authorize('reinstall', ['os' => 'a']);
        });
        $this->now += StepUp::RECEIPT_SECONDS;
        $this->refused(function () use ($form) {
            $this->stepUp($form)->authorize('reinstall', ['os' => 'a']);
        });
        $this->assertCount(1, $this->store->sent);
    }

    public function test_neither_the_code_nor_the_inputs_are_stored_or_logged()
    {
        $form = $this->challenge('password-change', ['password' => 'very-secret-password']);
        $this->stepUp($form)->authorize('password-change', ['password' => 'very-secret-password']);
        $kept = json_encode([$this->store->rows, $this->store->log]);

        foreach ([$form['pmx_code'], 'very-secret-password', 'customer@example.com', '192.0.2.10', 'session-a'] as $secret) {
            $this->assertStringNotContainsString($secret, $kept);
        }

        $row = $this->store->rows[$form['pmx_challenge']];
        $log = json_encode($this->store->log);
        $this->assertStringNotContainsString($row['verifier'], $log);
        $this->assertStringNotContainsString($row['digest'], $log);
    }

    public function test_a_code_counts_only_for_the_same_action_inputs_customer_service_session_and_address_of_email()
    {
        $form = $this->challenge();
        $others = [
            [[], 'reinstall', ['os' => 'b']],
            [[], 'backup-restore', ['os' => 'a']],
            [['client' => 8], 'reinstall', ['os' => 'a']],
            [['service' => 43], 'reinstall', ['os' => 'a']],
            [['session' => 'session-b'], 'reinstall', ['os' => 'a']],
        ];

        foreach ($others as $other) {
            $this->refused(function () use ($form, $other) {
                $this->stepUp($form, $other[0])->authorize($other[1], $other[2]);
            });
        }

        $this->store->email = 'changed@example.com';
        $this->refused(function () use ($form) {
            $this->stepUp($form)->authorize('reinstall', ['os' => 'a']);
        });
        $this->store->email = 'customer@example.com';
        $this->assertSame(0, $this->store->rows[$form['pmx_challenge']]['attempts']);
        $this->assertNotSame('', $this->stepUp($form)->authorize('reinstall', ['os' => 'a']));
    }

    public function test_five_wrong_codes_end_the_challenge()
    {
        $form = $this->challenge();
        $wrong = ['pmx_code' => $form['pmx_code'] === '00000000' ? '00000001' : '00000000'] + $form;

        for ($i = 0; $i < StepUp::ATTEMPTS; $i++) {
            $this->assertStringContainsString('not right', $this->refused(function () use ($wrong) {
                $this->stepUp($wrong)->authorize('reinstall', ['os' => 'a']);
            })[1]);
        }

        list($id, $message) = $this->refused(function () use ($form) {
            $this->stepUp($form)->authorize('reinstall', ['os' => 'a']);
        });
        $this->assertSame('', $id);
        $this->assertStringContainsString('ask for a new one', $message);
    }

    public function test_a_code_expires()
    {
        $form = $this->challenge();
        $this->now += StepUp::CODE_SECONDS;

        $this->assertSame('', $this->refused(function () use ($form) {
            $this->stepUp($form)->authorize('reinstall', ['os' => 'a']);
        })[0]);
    }

    public function test_only_one_of_two_requests_with_the_code_opens_the_action()
    {
        $form = $this->challenge();
        // The other request used the code after this one had read the challenge as open.
        $this->store->losesRace = true;

        $this->assertSame('', $this->refused(function () use ($form) {
            $this->stepUp($form)->authorize('reinstall', ['os' => 'a']);
        })[0]);
    }

    public function test_a_new_code_replaces_the_old_one_after_a_minute()
    {
        $form = $this->challenge();
        list($id) = $this->refused(function () use ($form) {
            $this->stepUp(['pmx_resend' => '1'] + $form)->authorize('reinstall', ['os' => 'a']);
        });
        $this->assertSame($form['pmx_challenge'], $id, 'The code is on its way.');
        $this->assertSame('', $this->refused(function () {
            $this->stepUp()->authorize('backup-delete', ['backup' => 'x']);
        })[0]);
        $this->assertCount(1, $this->store->sent);

        $this->now += StepUp::COOLDOWN_SECONDS;
        $this->refused(function () use ($form) {
            $this->stepUp(['pmx_resend' => '1'] + $form)->authorize('reinstall', ['os' => 'a']);
        });
        $this->assertCount(2, $this->store->sent);
        $this->refused(function () use ($form) {
            $this->stepUp($form)->authorize('reinstall', ['os' => 'a']);
        });
    }

    public function test_sends_are_limited_per_service_session_and_address()
    {
        $limits = [
            [StepUp::SENDS_PER_SERVICE, function ($i) {
                return ['session' => 's' . $i, 'address' => 'a' . $i];
            }],
            [StepUp::SENDS_PER_SESSION, function ($i) {
                return ['service' => 100 + $i, 'address' => 'a' . $i];
            }],
            [StepUp::SENDS_PER_ADDRESS, function ($i) {
                return ['service' => 100 + $i, 'client' => 100 + $i, 'session' => 's' . $i];
            }],
        ];

        foreach ($limits as $limit) {
            $this->store = new FakeStepUpStore();

            for ($i = 0; $i < $limit[0] + 2; $i++) {
                $this->now += StepUp::COOLDOWN_SECONDS;
                $message = $this->refused(function () use ($limit, $i) {
                    $this->stepUp([], $limit[1]($i))->authorize('reinstall', ['os' => 'a']);
                })[1];
            }

            $this->assertCount($limit[0], $this->store->sent);
            $this->assertStringContainsString('Too many codes', $message);
        }

        $this->now += 3600;
        $this->challenge();
    }

    public function test_without_a_delivered_email_nothing_happens()
    {
        $this->store->delivers = false;
        list($id, $message) = $this->refused(function () {
            $this->stepUp()->authorize('reinstall', ['os' => 'a']);
        });
        $this->assertSame('', $id);
        $this->assertStringContainsString('nothing was done', $message);
        $this->assertSame('void', current($this->store->rows)['status']);

        $this->store->email = null;
        $this->assertStringContainsString('not verified', $this->refused(function () {
            $this->stepUp()->authorize('reinstall', ['os' => 'a']);
        })[1]);
    }

    /**
     * @return array<string, array{0: callable(Module): string, 1: bool}>
     */
    private function actions(): array
    {
        $accept = ['action' => 'accept', 'protocol' => 'tcp', 'port' => '22', 'source' => null, 'comment' => null];
        $drop = ['action' => 'drop'] + $accept;
        $hash = ClientAreaPresenter::firewallStateHash('accept', [$accept, $drop]);
        $noKeys = ClientAreaPresenter::sshKeysStateHash([]);
        $firewall = function (array $input) use ($hash) {
            return function (Module $module) use ($input, $hash) {
                return $module->firewall($input + ['state_hash' => $hash]);
            };
        };

        return [
            'reinstall' => [function (Module $m) {
                return $m->reinstall(['confirm' => '1', 'os_template' => 'os']);
            }, true],
            'stop' => [function (Module $m) {
                return $m->power('stop');
            }, true],
            'reboot' => [function (Module $m) {
                return $m->power('reboot');
            }, true],
            'start' => [function (Module $m) {
                return $m->power('start');
            }, false],
            'reset password' => [function (Module $m) {
                return $m->resetPassword();
            }, true],
            'change password' => [function (Module $m) {
                return $m->changePassword();
            }, true],
            'add key' => [function (Module $m) use ($noKeys) {
                return $m->sshKeys(['op' => 'add', 'public_key' => 'ssh-ed25519 AAAA', 'state_hash' => $noKeys]);
            }, true],
            'restore' => [function (Module $m) {
                return $m->backups(['op' => 'restore', 'backup' => 'b']);
            }, true],
            'delete backup' => [function (Module $m) {
                return $m->backups(['op' => 'delete', 'backup' => 'b']);
            }, true],
            'download' => [function (Module $m) {
                return $m->backupDownloadUrl(['backup' => 'b']);
            }, true],
            'take backup' => [function (Module $m) {
                return $m->backups(['op' => 'take']);
            }, false],
            'rollback' => [function (Module $m) {
                return $m->snapshots(['op' => 'rollback', 'snapshot' => 's']);
            }, true],
            'delete snapshot' => [function (Module $m) {
                return $m->snapshots(['op' => 'delete', 'snapshot' => 's']);
            }, true],
            'uninstall' => [function (Module $m) {
                return $m->uninstallApp(['installation' => 'i']);
            }, true],
            'upgrade' => [function (Module $m) {
                return $m->upgradeApp(['installation' => 'i']);
            }, true],
            'app action' => [function (Module $m) {
                return $m->runAppAction(['installation' => 'i', 'app_action' => 'revoke_client']);
            }, true],
            'block the rest' => [$firewall(['op' => 'policy', 'default_policy' => 'drop']), true],
            'allow the rest' => [$firewall(['op' => 'policy', 'default_policy' => 'accept']), false],
            'delete allow rule' => [$firewall(['op' => 'delete', 'index' => '0']), true],
            'delete block rule' => [$firewall(['op' => 'delete', 'index' => '1']), false],
            'add block rule' => [$firewall(['op' => 'add', 'rule_action' => 'drop', 'port' => '80']), true],
            'add allow rule' => [$firewall(['op' => 'add', 'rule_action' => 'accept', 'port' => '80']), false],
            'move past block rule' => [$firewall(['op' => 'down', 'index' => '0']), true],
            'rule set' => [$firewall(['op' => 'ruleset', 'ruleset' => 'r', 'mode' => 'append']), true],
        ];
    }

    public function test_every_sensitive_action_waits_for_its_code()
    {
        foreach ($this->actions() as $name => $action) {
            $this->store = new FakeStepUpStore();
            $this->api = new AnyWrite();
            $rule = ['protocol' => 'tcp', 'port' => '22', 'source' => null, 'comment' => null];
            $this->api->on('GET /servers/' . self::SERVER_ID . '/firewall', 200, ['data' => ['default_policy' => 'accept', 'rules' => [['action' => 'accept'] + $rule, ['action' => 'drop'] + $rule], 'app_rules' => []]]);
            $this->api->on('GET /servers/' . self::SERVER_ID . '/ssh-keys', 200, ['data' => ['ssh_keys' => [], 'max_keys' => 20]]);
            $this->api->on('GET /servers/' . self::SERVER_ID . '/backups', 200, ['data' => ['backups' => [], 'slots' => 1, 'replaces' => null]]);
            $this->serviceHas($this->server());
            $writes = function () {
                return array_values(array_filter($this->api->requests, function (array $request) {
                    return $request['method'] !== 'GET';
                }));
            };

            // Nobody to verify: refused, not let through.
            $module = $this->module();
            $module->requireVerification(null);

            if (!$action[1]) {
                $action[0]($module);
                $this->assertCount(1, $writes(), $name);
                $this->assertSame([], $this->store->sent, $name);

                continue;
            }

            $this->refused(function () use ($action, $module) {
                $action[0]($module);
            });
            $module = $this->module();
            $module->requireVerification($this->stepUp());
            list($id) = $this->refused(function () use ($action, $module) {
                $action[0]($module);
            });
            $this->assertNotSame('', $id, $name);
            $this->assertSame([], $writes(), $name);
            $this->assertStringNotContainsString('verify_op_', $this->store->sent[0]['message'], $name);

            $module = $this->module();
            $module->requireVerification($this->stepUp(['pmx_challenge' => $id, 'pmx_code' => $this->store->sent[0]['code']]));
            $action[0]($module);
            $sent = $writes();
            $this->assertCount(1, $sent, $name);

            if ($name !== 'download') {
                $this->assertStringEndsWith($id, $sent[0]['headers']['Idempotency-Key'], $name);
            }

            // Administrators, WHMCS's API and its cron need no code.
            $action[0]($this->module());
            $this->assertCount(2, $writes(), $name);
        }
    }

    public function test_no_code_is_sent_during_maintenance()
    {
        $this->serviceHas($this->server(['maintenance' => ['active' => true, 'message' => null, 'until' => null]]));
        $module = $this->module();
        $module->requireVerification($this->stepUp());

        try {
            $module->power('stop');
            $this->fail('Not refused.');
        } catch (ApiException $e) {
            $this->assertStringContainsString('maintenance', $module->customerMessage($e));
        }

        $this->assertSame([], $this->store->sent);
    }

    public function test_a_confirmed_password_is_stored_on_the_service()
    {
        $this->serviceHas($this->server());
        $this->api->on('POST /servers/' . self::SERVER_ID . '/password', 202, $this->task('reset_password'));

        $this->assertStringContainsString('12', $this->module()->setPassword('short'));
        $this->assertSame([], $this->localApiCalls());
        $this->assertSame('success', $this->module()->setPassword('another-long-password'));
        $this->assertSame(['serviceid' => 42, 'servicepassword' => 'another-long-password'], $this->localApiCalls()[0]['values']);
        $this->assertStringNotContainsString('another-long-password', (string) json_encode($GLOBALS['whmcs_calls']['logModuleCall']));
    }

    public function test_the_overview_gets_the_form_with_the_same_fields()
    {
        $_SESSION = ['uid' => 7];
        $seen = [];
        $command = function (Module $module) use (&$seen) {
            $seen[] = $module;

            throw new VerificationRequired('Enter the code.', 'challenge-id');
        };
        $fields = proxmotion_postedFields(['op' => 'delete', 'backup' => 'b', 'inputs' => ['name' => 'laptop', 'deep' => ['x']], 'token' => 'csrf', 'pmx_code' => '1', 'new_password' => 'x']);

        $this->assertSame(['op' => 'delete', 'backup' => 'b', 'inputs[name]' => 'laptop'], $fields);
        $this->assertSame('Enter the code.', proxmotion_runVerified($this->params(), $command, 'Backups', $fields));
        $this->assertCount(1, $seen);
        $this->assertSame(['action' => 'Backups', 'challenge' => 'challenge-id', 'message' => 'Enter the code.', 'fields' => $fields, 'password' => false], proxmotion_pendingVerification());
        unset($GLOBALS['_SESSION']);
    }

    public function test_an_api_call_within_a_customers_request_is_the_customer()
    {
        unset($GLOBALS['_SESSION']);
        $this->assertTrue(proxmotion_isStaff(true, false));
        $this->assertTrue(proxmotion_isStaff(false, true));
        $this->assertFalse(proxmotion_isStaff(false, false));

        $_SESSION = ['uid' => 7];
        $this->assertFalse(proxmotion_isStaff(false, true));
        $this->assertTrue(proxmotion_isStaff(true, true));
        unset($GLOBALS['_SESSION']);
    }

    public function test_a_failing_database_refuses_without_showing_its_error()
    {
        $this->serviceHas($this->server());
        $this->store->failure = 'SQLSTATE[42000] insert into mod_proxmotion_challenges values (verifier)';
        $module = $this->module();
        $module->requireVerification($this->stepUp());

        $message = $this->refused(function () use ($module) {
            $module->power('stop');
        })[1];
        $this->assertStringContainsString('could not be verified', $message);
        $this->assertStringNotContainsString('SQLSTATE', (string) json_encode($GLOBALS['whmcs_calls']));
        $this->assertSame([], $this->store->sent);
    }

    public function test_only_the_owner_of_the_service_can_be_verified()
    {
        $lang = Lang::forParams([]);

        foreach ([['uid' => 8], [], null] as $session) {
            if ($session === null) {
                unset($GLOBALS['_SESSION']);
            } else {
                $_SESSION = $session;
            }

            $this->assertNull(proxmotion_stepUp($this->params(), $lang));
        }

        $_SESSION = ['uid' => 7];
        $this->assertNotNull(proxmotion_stepUp($this->params(), $lang));
        $this->assertNull(proxmotion_stepUp($this->params(['serverpassword' => '']), $lang), 'No secret to protect the codes with.');
        unset($GLOBALS['_SESSION']);
    }
}

/**
 * Accepts every write that has no answer of its own.
 */
class AnyWrite extends FakeTransport
{
    public function send(string $method, string $url, array $headers, ?string $body): array
    {
        if ($method !== 'GET') {
            $this->on($method . ' ' . preg_replace('#^https?://[^/]+/api/v1#', '', $url), 202, ['data' => ['id' => 'task-uuid', 'status' => 'queued', 'url' => 'https://panel.example.com/x']]);
        } elseif (strpos($url, '/tasks/') !== false) {
            $this->on('GET /tasks/task-uuid', 200, ['data' => ['id' => 'task-uuid', 'status' => 'queued']]);
        }

        return parent::send($method, $url, $headers, $body);
    }
}
