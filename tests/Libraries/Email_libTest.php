<?php

declare(strict_types=1);

namespace Tests\Libraries;

use app\Libraries\Email_lib;
use CodeIgniter\Email\Email;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Encryption;
use Config\OSPOS;
use Config\Services;

final class Email_libTest extends CIUnitTestCase
{
    private array $originalSettings;
    private string $originalKey;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalSettings = config(OSPOS::class)->settings;
        $this->originalKey      = config(Encryption::class)->key;

        config(Encryption::class)->key = str_repeat('a', 64);
    }

    protected function tearDown(): void
    {
        config(OSPOS::class)->settings = $this->originalSettings;
        config(Encryption::class)->key = $this->originalKey;

        parent::tearDown();
    }

    public function testConstruct_DecryptsStoredSmtpPassword(): void
    {
        $this->storeSmtpPassword('s3cret');

        $this->assertSame('s3cret', $this->configuredSmtpPassword(new Email_lib()));
    }

    public function testConstruct_ClearsSmtpPasswordEncryptedWithAnotherKey(): void
    {
        $this->storeSmtpPassword('s3cret');
        config(Encryption::class)->key = str_repeat('b', 64);

        $emailLib = new Email_lib();

        $this->assertSame('', $this->configuredSmtpPassword($emailLib));
        $this->assertLogContains('error', 'SMTP password decryption failed');
    }

    private function storeSmtpPassword(string $password): void
    {
        config(OSPOS::class)->settings = [
            ...$this->originalSettings,
            'smtp_pass' => Services::encrypter()->encrypt($password),
        ];
    }

    private function configuredSmtpPassword(Email_lib $emailLib): string
    {
        /** @var Email $email */
        $email = $this->getPrivateProperty($emailLib, 'email');

        return $email->SMTPPass;
    }
}
