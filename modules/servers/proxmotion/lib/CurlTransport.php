<?php

namespace Proxmotion\Whmcs;

/**
 * HTTP through PHP's curl extension (always available on WHMCS servers).
 */
class CurlTransport implements Transport
{
    /** @var bool */
    private $verifyTls;

    /** @var int seconds */
    private $timeout;

    /** @var resource|null */
    private $handle = null;

    public function __construct(bool $verifyTls = true, int $timeout = 30)
    {
        $this->verifyTls = $verifyTls;
        $this->timeout = $timeout;
    }

    public function __destruct()
    {
        if ($this->handle !== null && PHP_VERSION_ID < 80000) {
            curl_close($this->handle);
        }

        $this->handle = null;
    }

    public function send(string $method, string $url, array $headers, ?string $body): array
    {
        $lines = [];

        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }

        if ($this->handle === null) {
            $curl = curl_init();

            if ($curl === false) {
                return ['status' => 0, 'body' => 'Could not initialize cURL.'];
            }

            $this->handle = $curl;
        } else {
            curl_reset($this->handle);
        }

        curl_setopt_array($this->handle, [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_SSL_VERIFYPEER => $this->verifyTls,
            CURLOPT_SSL_VERIFYHOST => $this->verifyTls ? 2 : 0,
        ]);

        if ($body !== null) {
            curl_setopt($this->handle, CURLOPT_POSTFIELDS, $body);
        }

        $response = curl_exec($this->handle);
        $status = (int) curl_getinfo($this->handle, CURLINFO_HTTP_CODE);
        $error = curl_error($this->handle);

        if (!is_string($response)) {
            return ['status' => 0, 'body' => $error];
        }

        return ['status' => $status, 'body' => $response];
    }
}
