<?php

namespace Proxmotion\Whmcs;

/**
 * Extra verification of sensitive customer actions with an emailed one-time
 * code (Proxmotion docs/adr/0075). A code is good for one operation with
 * exactly the inputs it was asked for, in the session that asked for it.
 */
class StepUp
{
    const CODE_SECONDS = 300;

    const ATTEMPTS = 5;

    const COOLDOWN_SECONDS = 60;

    /** How long a repeated request reuses the used challenge's idempotency key. */
    const RECEIPT_SECONDS = 900;

    const KEEP_SECONDS = 86400;

    /** Codes sent within an hour. */
    const SENDS_PER_SERVICE = 5;

    const SENDS_PER_SESSION = 10;

    const SENDS_PER_ADDRESS = 20;

    /** @var StepUpStore */
    private $store;

    /** @var Lang */
    private $lang;

    /** @var string */
    private $secret;

    /** @var int */
    private $clientId;

    /** @var int */
    private $serviceId;

    /** @var string */
    private $session;

    /** @var string */
    private $address;

    /** @var string */
    private $challenge;

    /** @var string */
    private $code;

    /** @var callable(): int */
    private $clock;

    /** @var string the operation a code was accepted for in this request */
    private $authorized = '';

    /**
     * @param string $secret server-side secret; the verifiers in the database are useless without it
     * @param array{client: int, service: int, session: string, address: string} $context
     * @param array<string, mixed> $input the form: pmx_challenge and pmx_code, unless a new code is asked for (pmx_resend)
     */
    public function __construct(StepUpStore $store, Lang $lang, string $secret, array $context, array $input, ?callable $clock = null)
    {
        $this->store = $store;
        $this->lang = $lang;
        $this->secret = $secret;
        $this->clientId = $context['client'];
        $this->serviceId = $context['service'];
        $this->session = $this->mac('session', $context['session']);
        $this->address = $this->mac('address', $context['address']);
        $this->challenge = empty($input['pmx_resend']) ? self::text($input, 'pmx_challenge') : '';
        $this->code = (string) preg_replace('/\s+/', '', self::text($input, 'pmx_code'));
        $this->clock = $clock !== null ? $clock : 'time';
    }

    /**
     * Returns the idempotency key of the operation once its code is right;
     * throws VerificationRequired when the customer has to enter one, and
     * ApiException when none can be sent.
     *
     * @param array<string, mixed> $parameters everything the operation does, not only its name
     * @param bool $repeatable whether Proxmotion answers a repeated key without doing it again
     */
    public function authorize(string $operation, array $parameters, bool $repeatable = true): string
    {
        $digest = $this->mac('operation', serialize([$this->clientId, $this->serviceId, $operation, $parameters]));
        $email = $this->store->email($this->clientId);

        if ($email === null || $email === '') {
            $this->log('refused (no verified email address)', $operation);

            throw new ApiException($this->lang->get('verify_no_email'));
        }

        $email = $this->mac('email', strtolower($email));

        if ($this->challenge === '') {
            $this->issue($operation, $digest, $email);
        }

        return $this->redeem($operation, $digest, $email, $repeatable);
    }

    /**
     * Logs how the operation ended, if a code was accepted for one.
     */
    public function finished(bool $success): void
    {
        if ($this->authorized !== '') {
            $this->log($success ? 'dispatched, accepted by Proxmotion' : 'dispatched, failed', $this->authorized);
            $this->authorized = '';
        }
    }

    /**
     * @return never
     */
    private function issue(string $operation, string $digest, string $email): void
    {
        $now = call_user_func($this->clock);
        $open = $this->store->latestOpen($this->clientId, $this->serviceId);

        if ($open !== null && (int) $open['created_at'] > $now - self::COOLDOWN_SECONDS) {
            // The same request again, e.g. a double click: the code is on its way.
            if ($this->isOurs($open, $digest, $email)) {
                throw new VerificationRequired($this->lang->get('verify_wait'), (string) $open['id']);
            }

            throw new ApiException($this->lang->get('verify_wait'));
        }

        $this->store->prune($now - self::KEEP_SECONDS);

        $id = bin2hex(random_bytes(16));
        $code = str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
        $this->store->create([
            'id' => $id,
            'client_id' => $this->clientId,
            'service_id' => $this->serviceId,
            'session' => $this->session,
            'address' => $this->address,
            'operation' => $operation,
            'digest' => $digest,
            'email' => $email,
            'verifier' => $this->verifier($id, $code),
            'attempts' => 0,
            'status' => 'open',
            'created_at' => $now,
            'expires_at' => $now + self::CODE_SECONDS,
            'used_at' => 0,
        ]);

        // Counted after it was stored, so parallel requests cannot all stay below a limit.
        if ($this->store->sentSince(['client_id' => $this->clientId, 'service_id' => $this->serviceId], $now - 3600) > self::SENDS_PER_SERVICE
            || $this->store->sentSince(['session' => $this->session], $now - 3600) > self::SENDS_PER_SESSION
            || $this->store->sentSince(['address' => $this->address], $now - 3600) > self::SENDS_PER_ADDRESS) {
            $this->store->close($id, 'refused');
            $this->log('refused (too many codes)', $operation);

            throw new ApiException($this->lang->get('verify_too_many'));
        }

        $this->store->voidOthers($this->clientId, $this->serviceId, $id);

        // Only our own texts and the digits: WHMCS runs the message through its template engine.
        $message = '<p>' . htmlspecialchars($this->lang->get('verify_mail_intro', ['operation' => $this->label($operation), 'service' => $this->serviceId]), ENT_QUOTES, 'UTF-8') . '</p>'
            . '<p><strong>' . $code . '</strong></p>'
            . '<p>' . htmlspecialchars($this->lang->get('verify_mail_outro'), ENT_QUOTES, 'UTF-8') . '</p>';

        if (!$this->store->send($this->clientId, $this->serviceId, $this->lang->get('verify_mail_subject'), $message, $code)) {
            $this->store->close($id, 'void');
            $this->log('delivery failed', $operation);

            throw new ApiException($this->lang->get('verify_not_sent'));
        }

        $this->log('requested', $operation);

        throw new VerificationRequired($this->lang->get('verify_sent'), $id);
    }

    private function redeem(string $operation, string $digest, string $email, bool $repeatable): string
    {
        $now = call_user_func($this->clock);
        $challenge = $this->store->find($this->challenge);

        // Another customer's challenge reads like one that does not exist.
        if ($challenge === null || !$this->isOwn($challenge) || !hash_equals((string) $challenge['email'], $email)) {
            $this->log('refused', $operation);

            throw new VerificationRequired($this->lang->get('verify_expired'), '');
        }

        $id = (string) $challenge['id'];

        if (!hash_equals((string) $challenge['digest'], $digest)) {
            $this->log('refused (other inputs)', $operation);

            throw new VerificationRequired($this->lang->get('verify_changed'), $challenge['status'] === 'open' ? $id : '');
        }

        if ($challenge['status'] === 'used') {
            // The answer got lost and the form was sent again: the same key, so nothing happens twice.
            if ($repeatable && (int) $challenge['used_at'] > $now - self::RECEIPT_SECONDS && hash_equals((string) $challenge['verifier'], $this->verifier($id, $this->code))) {
                return $this->key($operation, $id);
            }

            throw new VerificationRequired($this->lang->get('verify_expired'), '');
        }

        if ($challenge['status'] !== 'open' || (int) $challenge['expires_at'] <= $now) {
            $this->log('expired', $operation);

            throw new VerificationRequired($this->lang->get('verify_expired'), '');
        }

        if ($this->code === '') {
            throw new VerificationRequired($this->lang->get('verify_sent'), $id);
        }

        if (!$this->store->attempt($id, self::ATTEMPTS, $now)) {
            $this->log('refused (too many attempts)', $operation);

            throw new VerificationRequired($this->lang->get('verify_expired'), '');
        }

        if (!hash_equals((string) $challenge['verifier'], $this->verifier($id, $this->code))) {
            $this->log('refused (wrong code)', $operation);

            throw new VerificationRequired($this->lang->get('verify_wrong'), $id);
        }

        if (!$this->store->consume($id, $now)) {
            throw new VerificationRequired($this->lang->get('verify_expired'), '');
        }

        $this->authorized = $operation;
        $this->log('verified', $operation);

        return $this->key($operation, $id);
    }

    /**
     * @param array<string, int|string> $challenge
     */
    private function isOwn(array $challenge): bool
    {
        return (int) $challenge['client_id'] === $this->clientId
            && (int) $challenge['service_id'] === $this->serviceId
            && hash_equals((string) $challenge['session'], $this->session);
    }

    /**
     * @param array<string, int|string> $challenge
     */
    private function isOurs(array $challenge, string $digest, string $email): bool
    {
        return $this->isOwn($challenge)
            && (int) $challenge['expires_at'] > call_user_func($this->clock)
            && hash_equals((string) $challenge['digest'], $digest)
            && hash_equals((string) $challenge['email'], $email);
    }

    private function key(string $operation, string $id): string
    {
        return 'whmcs-' . $this->serviceId . '-' . $operation . '-' . $id;
    }

    private function verifier(string $id, string $code): string
    {
        return $this->mac('code', $id . '|' . $code);
    }

    private function mac(string $purpose, string $value): string
    {
        return hash_hmac('sha256', $purpose . '|' . $value, $this->secret);
    }

    private function label(string $operation): string
    {
        return $this->lang->get('verify_op_' . str_replace('-', '_', $operation));
    }

    /**
     * Never the code, the verifier, a digest or an input.
     */
    private function log(string $what, string $operation): void
    {
        $this->store->log('Proxmotion: verification for "' . $operation . '" of service #' . $this->serviceId . ' ' . $what . '.', $this->clientId);
    }

    /**
     * @param array<string, mixed> $input
     */
    private static function text(array $input, string $key): string
    {
        return isset($input[$key]) && is_scalar($input[$key]) ? trim((string) $input[$key]) : '';
    }
}
