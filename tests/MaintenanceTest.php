<?php

namespace Proxmotion\Whmcs\Tests;

require_once __DIR__ . '/bootstrap.php';

use Proxmotion\Whmcs\ApiException;

/**
 * Maintenance (docs/adr/0078): customer operations paused, or the panel down.
 */
class MaintenanceTest extends ModuleTestCase
{
    /** @var string */
    private $timezone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->timezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Istanbul');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezone);
        parent::tearDown();
    }

    /**
     * @param array<string, mixed>|null $maintenance
     * @return array<string, mixed>
     */
    private function overviewOf(?array $maintenance): array
    {
        $server = $this->server($maintenance === null ? [] : ['maintenance' => $maintenance]);
        $this->freshApi();
        $this->serviceHas($server);
        $this->api->on('GET /servers/' . self::SERVER_ID, 200, ['data' => $server]);
        $this->api->on('GET /os-templates?server=' . self::SERVER_ID, 200, ['data' => []]);
        $this->api->on('GET /servers/' . self::SERVER_ID . '/apps', 200, ['data' => []]);
        $this->api->on('GET /apps?server=' . self::SERVER_ID, 200, ['data' => []]);

        return $this->module()->clientArea()['templateVariables']['pmx'];
    }

    /**
     * @return array<string, mixed>
     */
    private function refusal(?string $message = null, ?string $until = null): array
    {
        return ['message' => 'Down for maintenance.', 'error' => 'maintenance', 'maintenance' => ['message' => $message, 'until' => $until]];
    }

    public function test_the_overview_shows_the_notice_and_the_server()
    {
        $pmx = $this->overviewOf(['active' => true, 'message' => ' New <b>switches</b> ', 'until' => '2026-12-23T15:00:00+00:00']);

        $this->assertSame('Actions on your server are paused because of maintenance until 2026-12-23 18:00 (+03:00).', $pmx['maintenance']['notice']);
        $this->assertSame('New <b>switches</b>', $pmx['maintenance']['message'], 'The template escapes it.');
        $this->assertNotNull($pmx['server']);
        $this->assertNull($pmx['error']);
    }

    public function test_the_end_and_the_message_are_optional()
    {
        $maintenance = $this->overviewOf(['active' => true, 'message' => null, 'until' => null])['maintenance'];

        $this->assertStringEndsWith('Please try again later.', $maintenance['notice']);
        $this->assertNull($maintenance['message']);
    }

    public function test_no_notice_without_maintenance_or_on_an_older_panel()
    {
        $this->assertNull($this->overviewOf(['active' => false, 'message' => null, 'until' => null])['maintenance']);
        $this->assertNull($this->overviewOf(null)['maintenance']);
    }

    public function test_a_panel_that_is_down_for_maintenance_is_not_an_error()
    {
        $this->api->on('GET /servers?external_id=42', 503, $this->refusal());
        $pmx = $this->module()->clientArea()['templateVariables']['pmx'];

        $this->assertStringContainsString('maintenance', $pmx['maintenance']['notice']);
        $this->assertNull($pmx['error']);
        $this->assertNull($pmx['server']);
    }

    public function test_an_unreachable_proxmox_is_not_maintenance()
    {
        $this->api->on('GET /servers?external_id=42', 503, ['message' => 'Proxmox could not be reached.']);
        $pmx = $this->module()->clientArea()['templateVariables']['pmx'];

        $this->assertNull($pmx['maintenance']);
        $this->assertSame('The server details cannot be shown right now. Please try again later.', $pmx['error']);
    }

    public function test_a_refused_action_tells_the_customer_without_the_administrators_text()
    {
        $this->serviceHas($this->server());
        $this->api->on('POST /servers/' . self::SERVER_ID . '/power', 503, $this->refusal('<script>', '2026-12-23T15:00:00+00:00'));
        $module = $this->module(['clientsdetails' => ['language' => 'turkish']]);

        try {
            $module->power('reboot');
            $this->fail('The refusal was not passed on.');
        } catch (ApiException $e) {
            $this->assertSame('Bakım nedeniyle sunucunuzdaki işlemler 2026-12-23 18:00 (+03:00) tarihine kadar durduruldu.', $module->customerMessage($e));
            // Administrators read the panel's own answer.
            $this->assertSame('Down for maintenance.', $e->describe());
        }

        $this->assertCount(2, $this->api->requests, 'Refused writes are not repeated.');
    }
}
