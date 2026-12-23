<?php

namespace Proxmotion\Whmcs;

use Exception;
use Illuminate\Database\Schema\Blueprint;
use WHMCS\Database\Capsule;

/**
 * The challenges of StepUp in the WHMCS database (mod_proxmotion_challenges,
 * made when first needed) and WHMCS's own email.
 */
class WhmcsStepUpStore implements StepUpStore
{
    const TABLE = 'mod_proxmotion_challenges';

    /** @var string the code being sent right now, for isCodeMail() */
    private static $sending = '';

    public function email(int $clientId): ?string
    {
        $client = Capsule::table('tblclients')->where('id', $clientId)->first();

        if ($client === null || !isset($client->email) || trim((string) $client->email) === '') {
            return null;
        }

        $email = trim((string) $client->email);

        return !empty($client->email_verified) || self::isVerifiedUser($email) || self::verificationIsOff() ? $email : null;
    }

    public function create(array $challenge): void
    {
        // Here rather than on a failed insert: this runs only when a code is asked for.
        if (!Capsule::schema()->hasTable(self::TABLE)) {
            try {
                Capsule::schema()->create(self::TABLE, function (Blueprint $table) {
                    $table->string('id', 32)->primary();
                    $table->integer('client_id')->index();
                    $table->integer('service_id');
                    $table->string('session', 64)->index();
                    $table->string('address', 64)->index();
                    $table->string('operation', 40);
                    $table->string('digest', 64);
                    $table->string('email', 64);
                    $table->string('verifier', 64);
                    $table->integer('attempts');
                    $table->string('status', 10);
                    $table->integer('created_at')->index();
                    $table->integer('expires_at');
                    $table->integer('used_at');
                });
            } catch (Exception $e) {
                // Made by a request at the same time.
                if (!Capsule::schema()->hasTable(self::TABLE)) {
                    throw $e;
                }
            }
        }

        Capsule::table(self::TABLE)->insert($challenge);
    }

    public function find(string $id): ?array
    {
        return $this->hasTable() ? self::row(Capsule::table(self::TABLE)->where('id', $id)->first()) : null;
    }

    public function latestOpen(int $clientId, int $serviceId): ?array
    {
        return $this->hasTable()
            ? self::row(Capsule::table(self::TABLE)->where('client_id', $clientId)->where('service_id', $serviceId)->where('status', 'open')->orderBy('created_at', 'desc')->first())
            : null;
    }

    public function attempt(string $id, int $limit, int $now): bool
    {
        return Capsule::table(self::TABLE)->where('id', $id)->where('status', 'open')->where('expires_at', '>', $now)->where('attempts', '<', $limit)->increment('attempts') === 1;
    }

    public function consume(string $id, int $now): bool
    {
        return Capsule::table(self::TABLE)->where('id', $id)->where('status', 'open')->where('expires_at', '>', $now)->update(['status' => 'used', 'used_at' => $now]) === 1;
    }

    public function close(string $id, string $status): void
    {
        Capsule::table(self::TABLE)->where('id', $id)->where('status', 'open')->update(['status' => $status]);
    }

    public function voidOthers(int $clientId, int $serviceId, string $id): void
    {
        Capsule::table(self::TABLE)->where('client_id', $clientId)->where('service_id', $serviceId)->where('status', 'open')->where('id', '!=', $id)->update(['status' => 'void']);
    }

    public function sentSince(array $where, int $since): int
    {
        $query = Capsule::table(self::TABLE)->where('created_at', '>', $since)->where('status', '!=', 'refused');

        foreach ($where as $column => $value) {
            $query = $query->where($column, $value);
        }

        return $query->count();
    }

    public function prune(int $before): void
    {
        if ($this->hasTable()) {
            Capsule::table(self::TABLE)->where('created_at', '<', $before)->delete();
        }
    }

    public function send(int $clientId, int $serviceId, string $subject, string $message, string $code): bool
    {
        if (!function_exists('localAPI')) {
            return false;
        }

        self::$sending = $code;

        try {
            $result = localAPI('SendEmail', ['customtype' => 'product', 'id' => $serviceId, 'customsubject' => $subject, 'custommessage' => $message]);
        } catch (Exception $e) {
            $result = [];
        } finally {
            self::$sending = '';
        }

        // The client area lists the emails WHMCS logged, so a code there would verify nothing.
        // The EmailPreLog hook keeps it out; what got in anyway is removed.
        try {
            Capsule::table('tblemails')->where('userid', $clientId)->where('message', 'like', '%' . $code . '%')->delete();
            $clean = Capsule::table('tblemails')->where('userid', $clientId)->where('message', 'like', '%' . $code . '%')->count() === 0;
        } catch (Exception $e) {
            $clean = false;
        }

        return $clean && isset($result['result']) && $result['result'] === 'success';
    }

    public function log(string $message, int $clientId): void
    {
        if (function_exists('logActivity')) {
            logActivity($message, $clientId);
        }
    }

    /**
     * Whether this email carries the code being sent in this request (hooks.php, EmailPreLog).
     */
    public static function isCodeMail(string $message): bool
    {
        return self::$sending !== '' && strpos($message, self::$sending) !== false;
    }

    private function hasTable(): bool
    {
        return Capsule::schema()->hasTable(self::TABLE);
    }

    /**
     * WHMCS 8 keeps the verification with the user who signs in.
     */
    private static function isVerifiedUser(string $email): bool
    {
        try {
            $user = Capsule::table('tblusers')->where('email', $email)->first();
        } catch (Exception $e) {
            return false;
        }

        return $user !== null && !empty($user->email_verified_at);
    }

    /**
     * Whether the administrators switched WHMCS's email verification off. An
     * unknown state counts as on: then only verified addresses get codes.
     */
    private static function verificationIsOff(): bool
    {
        $setting = Capsule::table('tblconfiguration')->where('setting', 'EnableEmailVerification')->first();

        return $setting !== null && in_array(strtolower(trim((string) $setting->value)), ['', '0', 'off'], true);
    }

    /**
     * @param \stdClass|null $row
     * @return array<string, int|string>|null
     */
    private static function row($row): ?array
    {
        return $row === null ? null : (array) $row;
    }
}
