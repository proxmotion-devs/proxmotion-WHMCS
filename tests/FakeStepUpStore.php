<?php

namespace Proxmotion\Whmcs\Tests;

use Proxmotion\Whmcs\StepUpStore;

/**
 * StepUp's challenges in memory; the codes "emailed" are kept in $sent.
 */
class FakeStepUpStore implements StepUpStore
{
    /** @var array<string, array<string, int|string>> */
    public $rows = [];

    /** @var list<array{client: int, service: int, subject: string, message: string, code: string}> */
    public $sent = [];

    /** @var list<string> */
    public $log = [];

    /** @var string|null */
    public $email = 'customer@example.com';

    /** @var bool */
    public $delivers = true;

    /** @var string|null the database error of create() */
    public $failure;

    /** @var bool whether another request consumes the challenge first */
    public $losesRace = false;

    public function email(int $clientId): ?string
    {
        return $this->email;
    }

    public function create(array $challenge): void
    {
        if ($this->failure !== null) {
            throw new \RuntimeException($this->failure);
        }

        $this->rows[(string) $challenge['id']] = $challenge;
    }

    public function find(string $id): ?array
    {
        return isset($this->rows[$id]) ? $this->rows[$id] : null;
    }

    public function latestOpen(int $clientId, int $serviceId): ?array
    {
        foreach (array_reverse($this->rows) as $row) {
            if ($row['client_id'] === $clientId && $row['service_id'] === $serviceId && $row['status'] === 'open') {
                return $row;
            }
        }

        return null;
    }

    public function attempt(string $id, int $limit, int $now): bool
    {
        if ($this->rows[$id]['status'] !== 'open' || $this->rows[$id]['expires_at'] <= $now || $this->rows[$id]['attempts'] >= $limit) {
            return false;
        }

        $this->rows[$id]['attempts']++;

        return true;
    }

    public function consume(string $id, int $now): bool
    {
        if ($this->losesRace || $this->rows[$id]['status'] !== 'open') {
            return false;
        }

        $this->rows[$id]['status'] = 'used';
        $this->rows[$id]['used_at'] = $now;

        return true;
    }

    public function close(string $id, string $status): void
    {
        $this->rows[$id]['status'] = $status;
    }

    public function voidOthers(int $clientId, int $serviceId, string $id): void
    {
        foreach ($this->rows as $key => $row) {
            if ($key !== $id && $row['client_id'] === $clientId && $row['service_id'] === $serviceId && $row['status'] === 'open') {
                $this->rows[$key]['status'] = 'void';
            }
        }
    }

    public function sentSince(array $where, int $since): int
    {
        return count(array_filter($this->rows, function (array $row) use ($where, $since) {
            return $row['created_at'] > $since && $row['status'] !== 'refused' && array_intersect_key($row, $where) == $where;
        }));
    }

    public function prune(int $before): void
    {
        $this->rows = array_filter($this->rows, function (array $row) use ($before) {
            return $row['created_at'] >= $before;
        });
    }

    public function send(int $clientId, int $serviceId, string $subject, string $message, string $code): bool
    {
        if ($this->delivers) {
            $this->sent[] = ['client' => $clientId, 'service' => $serviceId, 'subject' => $subject, 'message' => $message, 'code' => $code];
        }

        return $this->delivers;
    }

    public function log(string $message, int $clientId): void
    {
        $this->log[] = $message;
    }
}
