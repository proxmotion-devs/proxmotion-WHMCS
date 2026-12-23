<?php

namespace Proxmotion\Whmcs;

use RuntimeException;

/**
 * The customer has to enter an emailed code before the action runs (StepUp).
 */
class VerificationRequired extends RuntimeException
{
    /** @var string */
    private $challenge;

    /**
     * @param string $message what the customer reads
     * @param string $challenge the challenge the code belongs to, or '' when a new code is needed
     */
    public function __construct(string $message, string $challenge)
    {
        parent::__construct($message);
        $this->challenge = $challenge;
    }

    public function challenge(): string
    {
        return $this->challenge;
    }
}
