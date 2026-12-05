<?php

namespace Proxmotion\Whmcs;

use Exception;
use Illuminate\Database\Schema\Blueprint;
use WHMCS\Database\Capsule;

/**
 * The webhook receiver's data in the WHMCS database. Seen event ids are kept
 * for a week in mod_proxmotion_webhook_events (Proxmotion retries an event
 * for about 22 hours).
 */
class WhmcsWebhookStore implements WebhookStore
{
    const EVENTS_TABLE = 'mod_proxmotion_webhook_events';

    const KEEP_EVENTS_DAYS = 7;

    public function servers(): array
    {
        $servers = [];

        foreach (Capsule::table('tblservers')->where('type', 'proxmotion')->where('disabled', 0)->get() as $row) {
            if (!WebhookReceiver::isSecret((string) $row->accesshash)) {
                continue;
            }

            $servers[] = WhmcsServiceStore::serverParams($row);
        }

        return $servers;
    }

    public function claimEvent(string $eventId): bool
    {
        $key = self::eventKey($eventId);

        if (mt_rand(1, 100) === 1) {
            try {
                Capsule::table(self::EVENTS_TABLE)
                    ->where('received_at', '<', date('Y-m-d H:i:s', time() - self::KEEP_EVENTS_DAYS * 86400))
                    ->delete();
            } catch (Exception $e) {
                if (!$this->isMissingTableError($e)) {
                    throw $e;
                }
            }
        }

        try {
            Capsule::table(self::EVENTS_TABLE)->insert(['event_id' => $key, 'received_at' => date('Y-m-d H:i:s')]);
        } catch (Exception $e) {
            if ($this->isMissingTableError($e)) {
                $this->createEventsTable();

                try {
                    Capsule::table(self::EVENTS_TABLE)->insert(['event_id' => $key, 'received_at' => date('Y-m-d H:i:s')]);
                } catch (Exception $again) {
                    // A delivery of the same event at the same time created the table and claimed it.
                    if (Capsule::table(self::EVENTS_TABLE)->where('event_id', $key)->first() !== null) {
                        return false;
                    }

                    throw $again;
                }

                return true;
            }

            // Only treat the failure as a repeat when the primary key is actually present.
            if (Capsule::table(self::EVENTS_TABLE)->where('event_id', $key)->first() !== null) {
                return false;
            }

            throw $e;
        }

        return true;
    }

    public function releaseEvent(string $eventId): void
    {
        Capsule::table(self::EVENTS_TABLE)->where('event_id', self::eventKey($eventId))->delete();
    }

    private static function eventKey(string $eventId): string
    {
        return strlen($eventId) > 64 ? hash('sha256', $eventId) : $eventId;
    }

    public function service(int $serviceId, array $serverIds): ?array
    {
        if ($serverIds === []) {
            return null;
        }

        $row = Capsule::table('tblhosting')->where('id', $serviceId)->whereIn('server', $serverIds)->first();

        if ($row === null) {
            return null;
        }

        return [
            'id' => (int) $row->id,
            'userid' => (int) $row->userid,
            'domain' => (string) $row->domain,
            'status' => (string) $row->domainstatus,
            'server_id' => (int) $row->server,
        ];
    }

    private function createEventsTable(): void
    {
        try {
            Capsule::schema()->create(self::EVENTS_TABLE, function (Blueprint $table) {
                $table->string('event_id', 64)->primary();
                $table->dateTime('received_at')->index();
            });
        } catch (Exception $e) {
            if ($this->isTableExistsError($e)) {
                return;
            }

            throw $e;
        }
    }

    private function isMissingTableError(Exception $e): bool
    {
        $code = (string) $e->getCode();

        if ($code === '42S02' || $code === '1146' || $code === '42P01') {
            return true;
        }

        $message = $e->getMessage();

        return stripos($message, 'no such table') !== false || stripos($message, "doesn't exist") !== false;
    }

    private function isTableExistsError(Exception $e): bool
    {
        $code = (string) $e->getCode();

        if ($code === '42S01' || $code === '1050' || $code === '42P07') {
            return true;
        }

        return stripos($e->getMessage(), 'already exists') !== false;
    }
}
