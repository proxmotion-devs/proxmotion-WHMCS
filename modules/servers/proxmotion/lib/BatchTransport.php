<?php

namespace Proxmotion\Whmcs;

/**
 * Optional batch transport capable of executing independent HTTP requests concurrently.
 */
interface BatchTransport extends Transport
{
    /**
     * @param array<int|string, array{method: string, url: string, headers: array<string, string>, body: ?string}> $requests
     * @return array<int|string, array{status: int, body: string}> responses indexed by the same keys as $requests
     */
    public function sendMany(array $requests): array;
}
