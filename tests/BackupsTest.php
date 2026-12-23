<?php

namespace Proxmotion\Whmcs\Tests;

require_once __DIR__ . '/bootstrap.php';

use Proxmotion\Whmcs\ApiException;

/**
 * Backups in the client area (docs/adr/0051 §4): listed with the slots, and
 * taken, restored and deleted through Proxmotion.
 */
class BackupsTest extends ModuleTestCase
{
    const BACKUP = '0199a000-0000-7000-8000-00000000000b';

    /**
     * The overview of an active server whose backups Proxmotion answers with $backups.
     *
     * @param array<string, mixed> $backups
     */
    private function showsBackups(array $backups, int $status = 200): void
    {
        $this->serviceHas($this->server());
        $this->api = new FakeTransport();
        $this->api->on('GET /servers?external_id=42', 200, ['data' => [$this->server()]]);
        $this->api->on('GET /servers/' . self::SERVER_ID, 200, ['data' => $this->server()]);
        $this->api->on('GET /os-templates?server=' . self::SERVER_ID, 200, ['data' => []]);
        $this->api->on('GET /servers/' . self::SERVER_ID . '/apps', 200, ['data' => []]);
        $this->api->on('GET /apps?server=' . self::SERVER_ID, 200, ['data' => []]);
        $this->api->on('GET /servers/' . self::SERVER_ID . '/firewall', 200, ['data' => ['default_policy' => 'accept', 'rules' => [], 'app_rules' => []]]);
        $this->api->on('GET /firewall-rulesets', 200, ['data' => []]);
        $this->api->on('GET /servers/' . self::SERVER_ID . '/ssh-keys', 200, ['data' => ['ssh_keys' => [], 'max_keys' => 20]]);
        $this->api->on('GET /servers/' . self::SERVER_ID . '/usage?range=day', 404, ['message' => 'Not found.']);
        $this->api->on('GET /servers/' . self::SERVER_ID . '/snapshots', 404, ['message' => 'Not found.']);
        $this->api->on('GET /servers/' . self::SERVER_ID . '/backups', $status, $status === 200 ? ['data' => $backups] : ['message' => 'Not found.']);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function backup(array $overrides = []): array
    {
        return array_merge([
            'id' => self::BACKUP,
            'kind' => 'manual',
            'label' => 'Before PHP 8.4',
            'size_bytes' => 2500000000,
            'os_template' => 'Ubuntu 24.04',
            'created_at' => '2026-10-29T01:05:00+03:00',
            'restorable' => true,
            'unrestorable_reason' => null,
        ], $overrides);
    }

    public function test_the_overview_lists_the_backups_with_the_slots()
    {
        $this->showsBackups([
            'backups' => [$this->backup(), $this->backup(['id' => 'other', 'label' => null, 'restorable' => false, 'unrestorable_reason' => 'Bu yedek sunucudan farklı bir cluster\'da.'])],
            'slots' => 3,
            'unavailable_reason' => null,
        ]);

        $backups = $this->module(['clientsdetails' => ['language' => 'turkish']])->clientArea()['templateVariables']['pmx']['backups'];

        $this->assertSame('2 / 3', $backups['count']);
        $this->assertTrue($backups['canTake']);
        $this->assertSame([
            'id' => self::BACKUP,
            'label' => 'Before PHP 8.4',
            'time' => '2026-10-29 01:05',
            'size' => '2.5 GB',
            'system' => 'Ubuntu 24.04',
            'restorable' => true,
            'reason' => '',
            'downloadable' => false,
            'exports' => [],
            'exportTargets' => [],
        ], $backups['items'][0]);
        $this->assertSame('Etiket yok', $backups['items'][1]['label']);
        $this->assertFalse($backups['items'][1]['restorable']);
        $this->assertSame('Bu yedek sunucudan farklı bir cluster\'da.', $backups['items'][1]['reason']);
    }

    public function test_the_schedule_and_automatic_backups_are_shown()
    {
        $this->showsBackups([
            'backups' => [$this->backup(['kind' => 'scheduled', 'label' => null])],
            'slots' => 2,
            'unavailable_reason' => null,
            'schedule' => 'daily',
            'next_scheduled_at' => '2026-11-03T01:10:00+00:00',
        ]);

        $backups = $this->module()->clientArea()['templateVariables']['pmx']['backups'];

        $this->assertSame('Automatic backup', $backups['items'][0]['label']);
        $this->assertStringStartsWith('The server is backed up automatically every day', $backups['schedule']);
        $this->assertSame('Next: 2026-11-03 01:10', $backups['next']);

        // No schedule, or a panel before schedules: nothing about it.
        $this->showsBackups(['backups' => [], 'slots' => 2, 'unavailable_reason' => null, 'schedule' => 'none', 'next_scheduled_at' => null]);
        $backups = $this->module()->clientArea()['templateVariables']['pmx']['backups'];
        $this->assertSame('', $backups['schedule']);
        $this->assertSame('', $backups['next']);
    }

    public function test_full_slots_and_unavailable_backups_hide_the_form()
    {
        $this->showsBackups(['backups' => [$this->backup()], 'slots' => 1, 'unavailable_reason' => null]);
        $this->assertFalse($this->module()->clientArea()['templateVariables']['pmx']['backups']['canTake']);

        $this->showsBackups(['backups' => [], 'slots' => 2, 'unavailable_reason' => 'No storage that this server\'s node reaches is marked for backups.']);
        $backups = $this->module()->clientArea()['templateVariables']['pmx']['backups'];
        $this->assertFalse($backups['canTake']);
        $this->assertSame('No storage that this server\'s node reaches is marked for backups.', $backups['unavailable']);
    }

    public function test_the_section_is_hidden_without_slots_or_on_an_older_panel()
    {
        $this->showsBackups(['backups' => [], 'slots' => 0, 'unavailable_reason' => 'Backups are not part of this server\'s plan.']);
        $this->assertNull($this->module()->clientArea()['templateVariables']['pmx']['backups']);

        foreach ([404, 500] as $status) {
            // An older panel, or an error: the rest of the page still shows.
            $this->showsBackups([], $status);
            $vars = $this->module()->clientArea()['templateVariables']['pmx'];
            $this->assertNull($vars['backups']);
            $this->assertNull($vars['error']);
            $this->assertNotNull($vars['server']);
        }
    }

    public function test_backups_are_taken_restored_and_deleted()
    {
        $task = ['data' => ['id' => 'task-uuid', 'status' => 'queued']];
        $this->serviceHas($this->server());
        $this->api->on('GET /servers?external_id=42', 200, ['data' => [$this->server()]]);
        $this->api->on('GET /servers/' . self::SERVER_ID . '/backups', 200, ['data' => ['backups' => [], 'slots' => 2, 'replaces' => null]]);
        $this->api->on('POST /servers/' . self::SERVER_ID . '/backups', 202, $task);
        $this->api->on('POST /servers/' . self::SERVER_ID . '/backups/' . self::BACKUP . '/restore', 202, $task);
        $this->api->on('DELETE /servers/' . self::SERVER_ID . '/backups/' . self::BACKUP, 202, $task);

        $this->assertSame('success', $this->module()->backups(['op' => 'take', 'label' => ' Before PHP 8.4 ']));
        $taken = $this->api->last('POST /servers/' . self::SERVER_ID . '/backups');
        $this->assertSame(['label' => 'Before PHP 8.4'], $taken['body']);
        $this->assertStringStartsWith('whmcs-42-backup-', $taken['headers']['Idempotency-Key']);

        $this->assertSame('success', $this->module()->backups(['op' => 'restore', 'backup' => self::BACKUP]));
        $this->assertStringStartsWith('whmcs-42-backup-restore-', $this->api->last('POST /servers/' . self::SERVER_ID . '/backups/' . self::BACKUP . '/restore')['headers']['Idempotency-Key']);
        $this->assertSame('success', $this->module()->backups(['op' => 'delete', 'backup' => self::BACKUP]));
        $this->assertSame('This backup action is not possible.', $this->module()->backups(['op' => 'restore']));
    }

    public function test_the_panel_s_refusal_is_passed_on()
    {
        $this->serviceHas($this->server());
        $this->api->on('GET /servers?external_id=42', 200, ['data' => [$this->server()]]);
        $this->api->on('GET /servers/' . self::SERVER_ID . '/backups', 200, ['data' => ['backups' => [], 'slots' => 2, 'replaces' => null]]);
        $this->api->on('POST /servers/' . self::SERVER_ID . '/backups', 422, ['message' => 'No storage that this server\'s node reaches is marked for backups.', 'error' => 'no_backup_storage']);

        try {
            $this->module()->backups(['op' => 'take', 'label' => '']);
            $this->fail('The refusal was not passed on.');
        } catch (ApiException $e) {
            $this->assertStringContainsString('marked for backups', $e->describe());
        }

        $this->assertSame(['label' => null], $this->api->last('POST /servers/' . self::SERVER_ID . '/backups')['body']);
    }

    public function test_a_monthly_schedule_is_shown()
    {
        $this->showsBackups(['backups' => [], 'slots' => 1, 'unavailable_reason' => null, 'schedule' => 'monthly', 'next_scheduled_at' => '2027-01-05T01:10:00+00:00']);
        $backups = $this->module()->clientArea()['templateVariables']['pmx']['backups'];

        $this->assertStringContainsString('every month', $backups['schedule']);
        $this->assertSame('Next: 2027-01-05 01:10', $backups['next']);
    }

    public function test_full_slots_warn_about_the_automatic_backup_a_new_one_replaces()
    {
        $this->showsBackups([
            'backups' => [$this->backup(['kind' => 'scheduled', 'label' => null])],
            'slots' => 1,
            'unavailable_reason' => null,
            'replaces' => ['id' => self::BACKUP, 'label' => null, 'created_at' => '2026-10-29T01:05:00+03:00'],
        ]);
        $backups = $this->module()->clientArea()['templateVariables']['pmx']['backups'];

        $this->assertTrue($backups['canTake']);
        $this->assertSame(self::BACKUP, $backups['replaces']['id']);
        $this->assertStringContainsString('(Automatic backup, 2026-10-29 01:05)', $backups['replaces']['warning']);
        $this->assertStringEndsWith('Continue?', $backups['replaces']['confirm']);
    }

    public function test_only_the_announced_backup_is_replaced()
    {
        $this->showsBackups(['backups' => [], 'slots' => 1, 'replaces' => ['id' => self::BACKUP]]);
        $this->api->on('POST /servers/' . self::SERVER_ID . '/backups', 202, ['data' => ['id' => 'task-uuid', 'status' => 'queued']]);

        foreach (['', 'another'] as $announced) {
            $this->assertStringContainsString('Nothing was done', $this->module()->backups(['op' => 'take', 'label' => '', 'replaces' => $announced]));
        }

        $this->assertNotContains('POST', array_column($this->api->requests, 'method'));
        $this->assertSame('success', $this->module()->backups(['op' => 'take', 'label' => '', 'replaces' => self::BACKUP]));
    }

    public function test_copies_are_shown_with_their_progress()
    {
        $target = ['id' => 'target-a', 'name' => 'Archive'];
        $other = ['id' => 'target-b', 'name' => 'Second archive'];
        $this->showsBackups([
            'backups' => [$this->backup(['downloadable' => true])],
            'export_targets' => [$target, $other],
            'slots' => 2,
            'unavailable_reason' => null,
        ]);
        $this->api->on('GET /servers/' . self::SERVER_ID . '/backups/' . self::BACKUP . '/exports', 200, ['data' => [
            ['id' => 'e5', 'target' => $target, 'status' => 'running', 'bytes_done' => 50, 'size_bytes' => 200, 'expires_at' => null],
            ['id' => 'e4', 'target' => $target, 'status' => 'completed', 'bytes_done' => 200, 'size_bytes' => 200, 'expires_at' => '2999-01-01T00:00:00+00:00'],
            ['id' => 'e3', 'target' => $target, 'status' => 'failed', 'bytes_done' => 0, 'size_bytes' => 200, 'expires_at' => null],
            ['id' => 'e2', 'target' => $other, 'status' => 'deleted', 'bytes_done' => 200, 'size_bytes' => 200, 'expires_at' => null],
            ['id' => 'e1', 'target' => $other, 'status' => 'completed', 'bytes_done' => 200, 'size_bytes' => 200, 'expires_at' => '2020-01-01T00:00:00+00:00'],
        ]]);

        $item = $this->module()->clientArea()['templateVariables']['pmx']['backups']['items'][0];

        $this->assertTrue($item['downloadable']);
        $this->assertSame(['e5', 'e4'], array_column($item['exports'], 'id'));
        $this->assertSame('copying, 25%', $item['exports'][0]['status']);
        $this->assertFalse($item['exports'][0]['ready']);
        $this->assertTrue($item['exports'][1]['ready']);
        $this->assertSame('(until 2999-01-01 00:00)', $item['exports'][1]['expires']);
        $this->assertSame([$other], $item['exportTargets'], 'Not the target it is being copied to.');
    }

    public function test_a_backup_that_is_only_downloaded_offers_no_copy()
    {
        $this->showsBackups([
            'backups' => [$this->backup(['downloadable' => true, 'exportable' => false])],
            'export_targets' => [['id' => 'target-a', 'name' => 'Archive']],
            'slots' => 2,
            'unavailable_reason' => null,
        ]);
        $this->api->on('GET /servers/' . self::SERVER_ID . '/backups/' . self::BACKUP . '/exports', 200, ['data' => []]);

        $item = $this->module()->clientArea()['templateVariables']['pmx']['backups']['items'][0];

        $this->assertTrue($item['downloadable']);
        $this->assertSame([], $item['exportTargets']);
    }

    public function test_a_backup_is_exported()
    {
        $path = 'POST /servers/' . self::SERVER_ID . '/backups/' . self::BACKUP . '/exports';
        $this->serviceHas($this->server());
        $this->api->on($path, 202, ['data' => ['id' => 'e1', 'status' => 'queued']]);

        $this->assertSame('success', $this->module()->backups(['op' => 'export', 'backup' => self::BACKUP, 'target' => 'target-a']));
        $this->assertSame(['target' => 'target-a'], $this->api->last($path)['body']);
        $this->assertStringStartsWith('whmcs-42-backup-export-', $this->api->last($path)['headers']['Idempotency-Key']);
        $this->assertSame('This backup action is not possible.', $this->module()->backups(['op' => 'export', 'backup' => self::BACKUP]));
    }

    public function test_a_download_link_is_never_logged()
    {
        $path = 'POST /servers/' . self::SERVER_ID . '/backups/' . self::BACKUP . '/download';
        $link = 'https://panel.example.com/backup-download?nonce=once&signature=abc';
        $this->serviceHas($this->server());
        $this->api->on($path, 201, ['data' => ['url' => $link, 'expires_at' => '2026-12-23T10:00:00+00:00']]);

        $this->assertSame($link, $this->module()->backupDownloadUrl(['backup' => self::BACKUP, 'export' => 'e1']));
        $this->assertSame(['export' => 'e1'], $this->api->last($path)['body']);
        $this->assertStringNotContainsString('nonce=once', (string) json_encode($GLOBALS['whmcs_calls']));
        $this->module()->backupDownloadUrl(['backup' => self::BACKUP]);
        $this->assertEmpty($this->api->last($path)['body']);
        $this->assertSame('', $this->module()->backupDownloadUrl([]));
    }

    public function test_refusals_that_are_only_codes_are_put_into_words()
    {
        $refused = new ApiException('backup_export_not_ready', 409, [], ['message' => 'backup_export_not_ready', 'error' => 'backup_export_not_ready']);

        $this->assertStringContainsString('still being copied', $this->module()->customerMessage($refused));
    }
}
