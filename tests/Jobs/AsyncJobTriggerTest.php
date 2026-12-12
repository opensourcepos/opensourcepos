<?php

namespace Tests\Jobs;

use App\Jobs\AsyncJobTrigger;
use CodeIgniter\Config\Factories;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Jobs as JobsConfig;

class AsyncJobTriggerTest extends CIUnitTestCase
{
    private const SECRET = 'test-secret-key';
    private const NOW = 1_800_000_030;

    private string $captureFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->captureFile = tempnam(sys_get_temp_dir(), 'async_trigger_');
        Factories::reset('config');
    }

    protected function tearDown(): void
    {
        @unlink($this->captureFile);
        Factories::reset('config');

        parent::tearDown();
    }

    private function makeTrigger(?string $secret = self::SECRET, ?array &$addresses = null): AsyncJobTrigger
    {
        $captureFile = $this->captureFile;

        return new AsyncJobTrigger(
            static function (string $address, float $timeout) use ($captureFile, &$addresses) {
                $addresses[] = [$address, $timeout];

                return fopen($captureFile, 'w');
            },
            $secret,
        );
    }

    public function testIsValidToken_AcceptsCurrentWindowToken(): void
    {
        $trigger = new AsyncJobTrigger(null, self::SECRET);

        $this->assertTrue($trigger->isValidToken($trigger->token(self::NOW), self::NOW));
    }

    public function testIsValidToken_AcceptsPreviousWindowToken(): void
    {
        $trigger = new AsyncJobTrigger(null, self::SECRET);

        $this->assertTrue($trigger->isValidToken($trigger->token(self::NOW - 60), self::NOW));
    }

    public function testIsValidToken_RejectsExpiredToken(): void
    {
        $trigger = new AsyncJobTrigger(null, self::SECRET);

        $this->assertFalse($trigger->isValidToken($trigger->token(self::NOW - 180), self::NOW));
    }

    public function testIsValidToken_RejectsTokenSignedWithOtherSecret(): void
    {
        $other = new AsyncJobTrigger(null, 'another-secret');
        $trigger = new AsyncJobTrigger(null, self::SECRET);

        $this->assertFalse($trigger->isValidToken($other->token(self::NOW), self::NOW));
    }

    public function testIsValidToken_RejectsEmptyToken(): void
    {
        $trigger = new AsyncJobTrigger(null, self::SECRET);

        $this->assertFalse($trigger->isValidToken('', self::NOW));
    }

    public function testIsValidToken_RejectsEverythingWhenSecretEmpty(): void
    {
        $trigger = new AsyncJobTrigger(null, '');

        $this->assertFalse($trigger->isValidToken($trigger->token(self::NOW), self::NOW));
    }

    public function testEndpointUrl_UsesAppBaseUrlByDefault(): void
    {
        $url = (new AsyncJobTrigger(null, self::SECRET))->endpointUrl();

        $this->assertSame(config('App')->baseURL . 'jobs_async/process', $url);
    }

    public function testEndpointUrl_UsesConfiguredOverride(): void
    {
        $jobsConfig = new JobsConfig();
        $jobsConfig->asyncBaseUrl = 'http://localhost:8080';
        Factories::injectMock('config', JobsConfig::class, $jobsConfig);

        $this->assertSame('http://localhost:8080/jobs_async/process', (new AsyncJobTrigger(null, self::SECRET))->endpointUrl());
    }

    public function testDispatch_WritesAuthenticatedPostRequestToEndpoint(): void
    {
        $jobsConfig = new JobsConfig();
        $jobsConfig->asyncBaseUrl = 'http://internal.test:8080/';
        Factories::injectMock('config', JobsConfig::class, $jobsConfig);

        $addresses = [];
        $trigger = $this->makeTrigger(self::SECRET, $addresses);

        $this->assertTrue($trigger->dispatch());

        $this->assertSame([['tcp://internal.test:8080', 1.0]], $addresses);

        $request = file_get_contents($this->captureFile);
        $this->assertStringStartsWith("POST /jobs_async/process HTTP/1.1\r\n", $request);
        $this->assertStringContainsString("Host: internal.test:8080\r\n", $request);
        $this->assertStringContainsString("Content-Length: 0\r\n", $request);
        $this->assertStringContainsString(AsyncJobTrigger::TOKEN_HEADER . ': ', $request);
        $this->assertTrue($trigger->isValidToken($this->extractToken($request)));
    }

    public function testDispatch_UsesTlsTransportForHttpsUrls(): void
    {
        $jobsConfig = new JobsConfig();
        $jobsConfig->asyncBaseUrl = 'https://pos.example.test';
        Factories::injectMock('config', JobsConfig::class, $jobsConfig);

        $addresses = [];

        $this->assertTrue($this->makeTrigger(self::SECRET, $addresses)->dispatch());
        $this->assertSame('ssl://pos.example.test:443', $addresses[0][0]);
    }

    public function testDispatch_ReturnsFalseWhenConnectionFails(): void
    {
        $trigger = new AsyncJobTrigger(static fn (string $address, float $timeout) => false, self::SECRET);

        $this->assertFalse($trigger->dispatch());
    }

    public function testDispatch_ReturnsFalseWithoutSecretAndDoesNotConnect(): void
    {
        $connected = false;
        $trigger = new AsyncJobTrigger(static function (string $address, float $timeout) use (&$connected) {
            $connected = true;

            return false;
        }, '');

        $this->assertFalse($trigger->dispatch());
        $this->assertFalse($connected);
    }

    private function extractToken(string $request): string
    {
        preg_match('/' . AsyncJobTrigger::TOKEN_HEADER . ': ([0-9a-f]+)/', $request, $matches);

        return $matches[1] ?? '';
    }
}
