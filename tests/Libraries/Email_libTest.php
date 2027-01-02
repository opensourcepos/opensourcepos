<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\Email_lib;
use CodeIgniter\Email\Email;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Encryption;
use Config\OSPOS;
use Config\Services;
use Tests\Support\OsposConfigFixtureTrait;

/**
 * @internal
 */
final class Email_libTest extends CIUnitTestCase
{
    use OsposConfigFixtureTrait;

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

    public function testConstructDecryptsStoredSmtpPassword(): void
    {
        $this->storeSmtpPassword('s3cret');

        $this->assertSame('s3cret', $this->configuredSmtpPassword(new Email_lib()));
    }

    public function testConstructClearsSmtpPasswordEncryptedWithAnotherKey(): void
    {
        $this->storeSmtpPassword('s3cret');
        config(Encryption::class)->key = str_repeat('b', 64);

        $emailLib = new Email_lib();

        $this->assertSame('', $this->configuredSmtpPassword($emailLib));
        $this->assertLogContains('error', 'SMTP password decryption failed');
    }

    public function testConstructAutoModeUsesPort587And465Defaults(): void
    {
        $this->injectOsposSettings([
            'protocol'    => 'smtp',
            'smtp_host'   => 'smtp.gmail.com',
            'smtp_user'   => 'user@example.com',
            'smtp_pass'   => 'pass',
            'smtp_port'   => '587',
            'smtp_crypto' => 'auto',
            'email'       => 'info@example.com',
            'company'     => 'Test Company',
        ]);

        $emailLib = new Email_lib();

        /** @var Email $email */
        $email = $this->getPrivateProperty($emailLib, 'email');

        $this->assertSame(587, $email->SMTPPort);
        $this->assertSame('tls', $email->SMTPCrypto);
        $this->assertSame("\r\n", $email->CRLF);
        $this->assertSame("\r\n", $email->newline);
    }

    public function testConstructExplicitNoneModePreservesEmptyCrypto(): void
    {
        $this->injectOsposSettings([
            'protocol'    => 'smtp',
            'smtp_host'   => 'smtp.example.com',
            'smtp_user'   => 'user@example.com',
            'smtp_pass'   => 'pass',
            'smtp_port'   => '587',
            'smtp_crypto' => 'none',
            'email'       => 'info@example.com',
            'company'     => 'Test Company',
        ]);

        $emailLib = new Email_lib();

        /** @var Email $email */
        $email = $this->getPrivateProperty($emailLib, 'email');

        $this->assertSame(587, $email->SMTPPort);
        $this->assertSame('', $email->SMTPCrypto);
    }

    public function testConstructSetsDefaultSmtpCryptoAndPort(): void
    {
        $this->injectOsposSettings([
            'protocol'  => 'smtp',
            'smtp_host' => 'smtp.example.com',
            'smtp_user' => 'user@example.com',
            'smtp_pass' => 'pass',
            'email'     => 'info@example.com',
            'company'   => 'Test Company',
        ]);

        $emailLib = new Email_lib();

        /** @var Email $email */
        $email = $this->getPrivateProperty($emailLib, 'email');

        $this->assertSame(465, $email->SMTPPort);
        $this->assertSame('ssl', $email->SMTPCrypto);
    }

    public function testConstructPreservesExplicitSmtpCrypto(): void
    {
        $this->injectOsposSettings([
            'protocol'    => 'smtp',
            'smtp_host'   => 'smtp.example.com',
            'smtp_user'   => 'user@example.com',
            'smtp_pass'   => 'pass',
            'smtp_port'   => '465',
            'smtp_crypto' => 'ssl',
            'email'       => 'info@example.com',
            'company'     => 'Test Company',
        ]);

        $emailLib = new Email_lib();

        /** @var Email $email */
        $email = $this->getPrivateProperty($emailLib, 'email');

        $this->assertSame(465, $email->SMTPPort);
        $this->assertSame('ssl', $email->SMTPCrypto);
    }

    public function testBuildLogoImgTagReturnsEmptyWhenLogoMissing(): void
    {
        $this->injectOsposSettings([
            'company_logo' => 'non_existent_logo.png',
        ]);

        $emailLib = new Email_lib();
        $this->assertSame('', $emailLib->buildLogoImgTag());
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
