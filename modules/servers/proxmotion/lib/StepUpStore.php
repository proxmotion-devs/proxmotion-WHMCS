<?php

namespace Proxmotion\Whmcs;

/**
 * What StepUp keeps and reads in WHMCS (WhmcsStepUpStore; faked in the tests).
 *
 * A challenge is an array with id, client_id, service_id, session, address,
 * operation, digest, email, verifier, attempts, status, created_at,
 * expires_at and used_at (unix times). Its status is open, used, void
 * (replaced, or not delivered) or refused (over a limit, never sent).
 */
interface StepUpStore
{
    /**
     * The client's own email address, or null when WHMCS does not know it as verified.
     */
    public function email(int $clientId): ?string;

    /**
     * @param array<string, int|string> $challenge
     */
    public function create(array $challenge): void;

    /**
     * @return array<string, int|string>|null
     */
    public function find(string $id): ?array;

    /**
     * The newest open challenge of the service.
     *
     * @return array<string, int|string>|null
     */
    public function latestOpen(int $clientId, int $serviceId): ?array;

    /**
     * Count one attempt in a single step; false when the challenge is not open,
     * has expired or has had $limit attempts.
     */
    public function attempt(string $id, int $limit, int $now): bool;

    /**
     * Use the challenge in a single step; false when somebody else did, or it is not open any more.
     */
    public function consume(string $id, int $now): bool;

    /**
     * Set the status of an open challenge.
     */
    public function close(string $id, string $status): void;

    /**
     * Void the service's open challenges but this one.
     */
    public function voidOthers(int $clientId, int $serviceId, string $id): void;

    /**
     * The codes sent since then to challenges with these values (refused ones do not count).
     *
     * @param array<string, int|string> $where column => value
     */
    public function sentSince(array $where, int $since): int;

    public function prune(int $before): void;

    /**
     * Email the code to the client of the service through WHMCS. False when it
     * was not sent, or when a copy the customer area shows could not be removed.
     */
    public function send(int $clientId, int $serviceId, string $subject, string $message, string $code): bool;

    /**
     * A line in the WHMCS activity log.
     */
    public function log(string $message, int $clientId): void;
}
