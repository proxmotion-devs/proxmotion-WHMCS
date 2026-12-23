<?php

namespace Proxmotion\Whmcs;

use RuntimeException;

/**
 * The panel refused a request or could not be reached. The message is meant
 * for administrators (WHMCS shows it after module commands).
 */
class ApiException extends RuntimeException
{
    /** @var int HTTP status, 0 when the panel could not be reached */
    private $status;

    /** @var array<string, list<string>> validation errors per field */
    private $errors;

    /** @var array<string, mixed> the decoded answer */
    private $answer;

    /**
     * @param array<string, list<string>> $errors
     * @param array<string, mixed> $answer
     */
    public function __construct(string $message, int $status = 0, array $errors = [], array $answer = [])
    {
        parent::__construct($message, $status);
        $this->status = $status;
        $this->errors = $errors;
        $this->answer = $answer;
    }

    public function status(): int
    {
        return $this->status;
    }

    /**
     * @return array<string, list<string>>
     */
    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * The stable error code of the answer, e.g. "maintenance"; '' when it has none.
     */
    public function error(): string
    {
        return isset($this->answer['error']) && is_string($this->answer['error']) ? $this->answer['error'] : '';
    }

    /**
     * The message and end of a maintenance (docs/adr/0078), or null when the
     * refusal has another cause: an unreachable Proxmox is a 503 as well.
     *
     * @return array<string, mixed>|null
     */
    public function maintenance(): ?array
    {
        if ($this->status !== 503 || $this->error() !== 'maintenance') {
            return null;
        }

        return isset($this->answer['maintenance']) && is_array($this->answer['maintenance']) ? $this->answer['maintenance'] : [];
    }

    /**
     * The message with the first validation error of each field, e.g.
     * "The given data was invalid. (hostname: The hostname must be valid.)".
     */
    public function describe(): string
    {
        $details = [];

        foreach ($this->errors as $field => $messages) {
            if (isset($messages[0])) {
                $details[] = $field . ': ' . $messages[0];
            }
        }

        return $details === [] ? $this->getMessage() : $this->getMessage() . ' (' . implode('; ', $details) . ')';
    }
}
