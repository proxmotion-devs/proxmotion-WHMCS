<?php

namespace Proxmotion\Whmcs;

/**
 * HTTP through PHP's curl extension (always available on WHMCS servers).
 */
class CurlTransport implements BatchTransport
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
        if ($this->handle === null) {
            $curl = curl_init();

            if ($curl === false) {
                return ['status' => 0, 'body' => 'Could not initialize cURL.'];
            }

            $this->handle = $curl;
        } else {
            curl_reset($this->handle);
        }

        $this->configure($this->handle, $method, $url, $headers, $body);

        $response = curl_exec($this->handle);
        $status = (int) curl_getinfo($this->handle, CURLINFO_HTTP_CODE);
        $error = curl_error($this->handle);

        if (!is_string($response)) {
            return ['status' => 0, 'body' => $error];
        }

        return ['status' => $status, 'body' => $response];
    }

    public function sendMany(array $requests): array
    {
        if ($requests === []) {
            return [];
        }

        if (count($requests) === 1) {
            $results = [];

            foreach ($requests as $key => $request) {
                $results[$key] = $this->send($request['method'], $request['url'], $request['headers'], $request['body']);
            }

            return $results;
        }

        $multi = curl_multi_init();

        $handles = [];
        $results = [];

        foreach ($requests as $key => $request) {
            $curl = curl_init();

            if ($curl === false) {
                $results[$key] = ['status' => 0, 'body' => 'Could not initialize cURL.'];
                continue;
            }

            $this->configure($curl, $request['method'], $request['url'], $request['headers'], $request['body']);
            curl_multi_add_handle($multi, $curl);
            $handles[$key] = $curl;
        }

        $running = 0;
        // The result code of each finished transfer, by key: curl_error() of a handle
        // in a multi handle may stay empty, curl_multi_info_read() has it.
        $codes = [];

        do {
            do {
                $status = curl_multi_exec($multi, $running);
            } while ($status === CURLM_CALL_MULTI_PERFORM);

            while (($info = curl_multi_info_read($multi)) !== false) {
                foreach ($handles as $key => $curl) {
                    if ($info['handle'] === $curl) {
                        $codes[$key] = (int) $info['result'];
                    }
                }
            }

            // -1: nothing to wait on yet (e.g. while resolving): wait a little, never spin.
            if ($running > 0 && $status === CURLM_OK && curl_multi_select($multi, 0.2) === -1) {
                usleep(10000);
            }
        } while ($running > 0 && $status === CURLM_OK);

        foreach ($handles as $key => $curl) {
            $response = curl_multi_getcontent($curl);
            $code = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
            $errno = isset($codes[$key]) ? $codes[$key] : curl_errno($curl);
            $error = curl_error($curl);
            curl_multi_remove_handle($multi, $curl);

            if (PHP_VERSION_ID < 80000) {
                curl_close($curl);
            }

            if ($status !== CURLM_OK && !isset($codes[$key])) {
                $results[$key] = ['status' => 0, 'body' => 'cURL multi error ' . $status . '.'];
            } elseif ($errno !== 0 || $error !== '' || !is_string($response)) {
                // A transfer cut off after its headers is no answer, whatever its status.
                $results[$key] = ['status' => 0, 'body' => $error !== '' ? $error : 'cURL error ' . $errno . '.'];
            } else {
                $results[$key] = ['status' => $code, 'body' => $response];
            }
        }

        if (PHP_VERSION_ID < 80000) {
            curl_multi_close($multi);
        }

        return $results;
    }

    /**
     * @param resource $curl
     * @param array<string, string> $headers
     */
    private function configure($curl, string $method, string $url, array $headers, ?string $body): void
    {
        $lines = [];

        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }

        curl_setopt_array($curl, [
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
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        }
    }
}
