<?php

declare(strict_types=1);

namespace Tests\Filters;

use App\Filters\Throttle;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Services;

final class ThrottleTest extends CIUnitTestCase
{
    private Throttle $filter;
    /**
     * @var string[]
     */
    private array $usedKeys = [];

    protected function setUp(): void
    {
        parent::setUp();

        config('Encryption')->key = bin2hex(random_bytes(32));

        $this->filter = new Throttle();
    }

    protected function tearDown(): void
    {
        $throttler = Services::throttler();

        foreach ($this->usedKeys as $key) {
            $throttler->remove($key);
        }

        parent::tearDown();
    }

    private function makeRequest(string $method, string $ip, mixed $username = null): IncomingRequest
    {
        $request = $this->createMock(IncomingRequest::class);

        $request->method('getMethod')->willReturn($method);
        $request->method('getIPAddress')->willReturn($ip);
        $request->method('getPost')->with('username')->willReturn($username);

        $secret = config('Encryption')->key;

        $this->usedKeys[] = 'login-ip-' . hash_hmac('sha256', $ip, $secret);

        if (is_scalar($username) && (string) $username !== '') {
            $this->usedKeys[] = 'login-user-' . hash_hmac('sha256', strtolower((string) $username), $secret);
        }

        return $request;
    }

    public function testGetRequestsAreNotThrottled(): void
    {
        $request = $this->makeRequest('GET', '203.0.113.1', 'admin');

        $result = $this->filter->before($request);

        $this->assertNull($result);
    }

    public function testAllowsAttemptsUnderCapacity(): void
    {
        $ip = '203.0.113.2';

        for ($i = 0; $i < 5; $i++) {
            $request = $this->makeRequest('POST', $ip, 'employee1');
            $result  = $this->filter->before($request);

            $this->assertNull($result, "Attempt {$i} should not be throttled");
        }
    }

    public function testBlocksAfterCapacityExceededByIp(): void
    {
        $ip = '203.0.113.3';

        for ($i = 0; $i < 5; $i++) {
            $this->filter->before($this->makeRequest('POST', $ip, "user{$i}"));
        }

        $result = $this->filter->before($this->makeRequest('POST', $ip, 'user-final'));

        $this->assertNotNull($result);
        $this->assertSame(429, $result->getStatusCode());
    }

    public function testBlocksAfterCapacityExceededByUsername(): void
    {
        $username = 'sameuser';

        for ($i = 0; $i < 5; $i++) {
            $this->filter->before($this->makeRequest('POST', "203.0.113.{$i}", $username));
        }

        $result = $this->filter->before($this->makeRequest('POST', '203.0.113.99', $username));

        $this->assertNotNull($result);
        $this->assertSame(429, $result->getStatusCode());
    }

    public function testThrottledResponseIsJsonWithMessage(): void
    {
        $ip = '203.0.113.4';

        for ($i = 0; $i < 5; $i++) {
            $this->filter->before($this->makeRequest('POST', $ip, 'someone'));
        }

        $result = $this->filter->before($this->makeRequest('POST', $ip, 'someone'));

        $body = json_decode($result->getJSON(), true);

        $this->assertFalse($body['success']);
        $this->assertArrayHasKey('message', $body, 'Existing keys are: ' . implode(', ', array_keys($body)));
        $this->assertSame(lang('Login.too_many_attempts'), $body['message']);
    }

    public function testHandlesIpv6AddressWithoutThrowing(): void
    {
        $ip = '::1';

        for ($i = 0; $i < 5; $i++) {
            $result = $this->filter->before($this->makeRequest('POST', $ip, "user{$i}"));
            $this->assertNull($result, "Attempt {$i} should not be throttled");
        }

        $result = $this->filter->before($this->makeRequest('POST', $ip, 'user-final'));

        $this->assertNotNull($result);
        $this->assertSame(429, $result->getStatusCode());
    }

    public function testMissingUsernameOnlyThrottlesByIp(): void
    {
        $ip = '203.0.113.5';

        for ($i = 0; $i < 5; $i++) {
            $this->filter->before($this->makeRequest('POST', $ip));
        }

        $result = $this->filter->before($this->makeRequest('POST', $ip));

        $this->assertNotNull($result);
        $this->assertSame(429, $result->getStatusCode());
    }

    public function testArrayUsernameIsIgnoredAndOnlyIpThrottles(): void
    {
        $ip       = '203.0.113.6';
        $username = ['a', 'b'];

        for ($i = 0; $i < 5; $i++) {
            $result = $this->filter->before($this->makeRequest('POST', $ip, $username));

            $this->assertNull($result, "Attempt {$i} should not be throttled");
        }

        $result = $this->filter->before($this->makeRequest('POST', $ip, $username));

        $this->assertNotNull($result);
        $this->assertSame(429, $result->getStatusCode());
    }

    public function testCustomCapacityIsHonored(): void
    {
        $ip     = '203.0.113.7';
        $prev   = $this->captureEnv('throttle.capacity');

        $this->putEnv('throttle.capacity', '2');

        try {
            $this->assertNull($this->filter->before($this->makeRequest('POST', $ip, 'c1')));
            $this->assertNull($this->filter->before($this->makeRequest('POST', $ip, 'c2')));

            $result = $this->filter->before($this->makeRequest('POST', $ip, 'c3'));

            $this->assertNotNull($result);
            $this->assertSame(429, $result->getStatusCode());
        } finally {
            $this->restoreEnv('throttle.capacity', $prev);
        }
    }

    public function testZeroCapacityDisablesThrottling(): void
    {
        $ip   = '203.0.113.8';
        $prev = $this->captureEnv('throttle.capacity');

        $this->putEnv('throttle.capacity', '0');

        try {
            for ($i = 0; $i < 10; $i++) {
                $result = $this->filter->before($this->makeRequest('POST', $ip, "z{$i}"));
                $this->assertNull($result, "Attempt {$i} should not be throttled when disabled");
            }
        } finally {
            $this->restoreEnv('throttle.capacity', $prev);
        }
    }

    public function testInvalidCapacityFallsBackToDefault(): void
    {
        // A non-numeric value must fall back to the default (5), not disable.
        $ip   = '203.0.113.9';
        $prev = $this->captureEnv('throttle.capacity');

        $this->putEnv('throttle.capacity', 'five');

        try {
            for ($i = 0; $i < 5; $i++) {
                $this->assertNull($this->filter->before($this->makeRequest('POST', $ip, "v{$i}")));
            }

            // 6th attempt exceeds the default capacity of 5.
            $result = $this->filter->before($this->makeRequest('POST', $ip, 'v6'));
            $this->assertNotNull($result);
            $this->assertSame(429, $result->getStatusCode());
        } finally {
            $this->restoreEnv('throttle.capacity', $prev);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function captureEnv(string $key): array
    {
        return [
            'putenv'  => getenv($key),
            'hasENV'  => array_key_exists($key, $_ENV),
            'ENV'     => $_ENV[$key] ?? null,
            'hasSRV'  => array_key_exists($key, $_SERVER),
            'SERVER'  => $_SERVER[$key] ?? null,
        ];
    }

    private function putEnv(string $key, string $value): void
    {
        putenv("{$key}={$value}");
        $_ENV[$key]    = $value;
        $_SERVER[$key] = $value;
    }

    /**
     * @param array<string, mixed> $prev
     */
    private function restoreEnv(string $key, array $prev): void
    {
        if ($prev['putenv'] === false) {
            putenv($key);
        } else {
            putenv("{$key}={$prev['putenv']}");
        }

        if ($prev['hasENV']) {
            $_ENV[$key] = $prev['ENV'];
        } else {
            unset($_ENV[$key]);
        }

        if ($prev['hasSRV']) {
            $_SERVER[$key] = $prev['SERVER'];
        } else {
            unset($_SERVER[$key]);
        }
    }
}
