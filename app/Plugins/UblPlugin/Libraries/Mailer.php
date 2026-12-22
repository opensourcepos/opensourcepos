<?php

declare(strict_types=1);

namespace App\Plugins\UblPlugin\Libraries;

use CodeIgniter\Email\Email;
use Config\OSPOS;
use Config\Services;

/**
 * Plugin-local mailer that supports multiple attachments in a single email.
 *
 * Mirrors the initialization pattern of App\Libraries\Email_lib but exposes a
 * send() method that accepts an array of attachments, which the core library
 * does not support (its $email property is private with no getter).
 */
class Mailer
{
    private readonly Email $email;
    private readonly array $config;

    public function __construct()
    {
        $this->email  = new Email();
        $this->config = config(OSPOS::class)->settings;

        $encrypter = Services::encrypter();

        $smtpPass = $this->config['smtp_pass'] ?? '';
        if (!empty($smtpPass) && checkEncryption()) {
            try {
                $smtpPass = $encrypter->decrypt($smtpPass);
            } catch (\CodeIgniter\Encryption\Exceptions\EncryptionException $e) {
                log_message('error', 'SMTP password decryption failed: ' . $e->getMessage());
                $smtpPass = '';
            }
        }

        $this->email->initialize([
            'mailType'    => 'html',
            'userAgent'   => 'OSPOS',
            'validate'    => true,
            'protocol'    => $this->config['protocol'] ?? 'mail',
            'mailPath'    => escapeshellarg($this->config['mailpath'] ?? '/usr/sbin/sendmail'),
            'SMTPHost'    => $this->config['smtp_host'] ?? '',
            'SMTPUser'    => $this->config['smtp_user'] ?? '',
            'SMTPPass'    => $smtpPass,
            'SMTPPort'    => (int) (!empty($this->config['smtp_port']) ? $this->config['smtp_port'] : 465),
            'SMTPTimeout' => (int) (!empty($this->config['smtp_timeout']) ? $this->config['smtp_timeout'] : 5),
            'SMTPCrypto'  => $this->config['smtp_crypto'] ?? 'ssl',
        ]);
    }

    /**
     * @param array<int, array{path: string, name?: string}> $attachments
     */
    public function send(string $to, string $subject, string $message, array $attachments = []): bool
    {
        $email = $this->email;

        $email->setFrom($this->config['email'], $this->config['company']);
        $email->setTo($to);
        $email->setSubject($subject);
        $email->setMessage($message);

        foreach ($attachments as $attachment) {
            $email->attach($attachment['path'], $attachment['name'] ?? '');
        }

        $result = $email->send();

        if (! $result) {
            log_message('error', $email->printDebugger());
        }

        return $result;
    }
}