<?php

namespace App\Jobs;

use Closure;
use Config\App;
use Config\Jobs;

/**
 * Fire-and-forget self-request used by web mode when the SAPI cannot close
 * the client connection early (no fastcgi_finish_request(), e.g. Apache
 * mod_php). The request is authenticated by a short-lived HMAC token
 * derived from the encryption key, never by user input, and the target URL
 * comes from configuration only.
 */
class AsyncJobTrigger
{
    public const ENDPOINT = 'jobs_async/process';
    public const TOKEN_HEADER = 'X-Jobs-Token';
    private const WINDOW_SECONDS = 60;
    private const CONNECT_TIMEOUT_SECONDS = 1.0;

    /**
     * @param Closure(string, float): (resource|false)|null $connector Opens the socket; replaceable in tests.
     */
    public function __construct(
        private readonly ?Closure $connector = null,
        private readonly ?string $secret = null,
    ) {
    }

    public function token(?int $now = null): string
    {
        return $this->tokenForWindow($this->window($now ?? time()));
    }

    public function isValidToken(string $token, ?int $now = null): bool
    {
        if ($token === '' || $this->secret() === '') {
            return false;
        }

        $window = $this->window($now ?? time());

        return hash_equals($this->tokenForWindow($window), $token)
            || hash_equals($this->tokenForWindow($window - 1), $token);
    }

    public function endpointUrl(): string
    {
        $appConfig = config(App::class);
        $override = trim(config(Jobs::class)->asyncBaseUrl);
        $base = $override !== '' ? rtrim($override, '/') . '/' : $appConfig->baseURL;
        $indexPage = $appConfig->indexPage !== '' ? $appConfig->indexPage . '/' : '';

        return $base . $indexPage . self::ENDPOINT;
    }

    public function dispatch(): bool
    {
        if ($this->secret() === '') {
            return false;
        }

        $parts = parse_url($this->endpointUrl());

        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            return false;
        }

        $isHttps = $parts['scheme'] === 'https';
        $port = $parts['port'] ?? ($isHttps ? 443 : 80);
        $hostHeader = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $path = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        $address = ($isHttps ? 'ssl' : 'tcp') . '://' . $parts['host'] . ':' . $port;

        $stream = ($this->connector ?? self::defaultConnector())($address, self::CONNECT_TIMEOUT_SECONDS);

        if ($stream === false) {
            log_message('warning', 'Async job trigger could not connect to ' . $address);

            return false;
        }

        $request = "POST {$path} HTTP/1.1\r\n"
            . "Host: {$hostHeader}\r\n"
            . self::TOKEN_HEADER . ': ' . $this->token() . "\r\n"
            . "Content-Length: 0\r\n"
            . "Connection: close\r\n\r\n";

        stream_set_timeout($stream, 1);
        $written = fwrite($stream, $request);
        fclose($stream);

        return $written === strlen($request);
    }

    private function window(int $now): int
    {
        return intdiv($now, self::WINDOW_SECONDS);
    }

    private function tokenForWindow(int $window): string
    {
        return hash_hmac('sha256', 'jobs-async|' . $window, $this->secret());
    }

    private function secret(): string
    {
        return $this->secret ?? (string)config('Encryption')->key;
    }

    private static function defaultConnector(): Closure
    {
        return static fn (string $address, float $timeout) => @stream_socket_client($address, $errorCode, $errorMessage, $timeout);
    }
}
