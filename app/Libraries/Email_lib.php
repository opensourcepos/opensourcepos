<?php

namespace App\Libraries;

use CodeIgniter\Email\Email;
use CodeIgniter\Encryption\Exceptions\EncryptionException;
use Config\OSPOS;
use Config\Services;

/**
 * Email library
 *
 * Library with utilities to configure and send emails
 */
class Email_lib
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
            } catch (EncryptionException $e) {
                // Decryption failed, use the original value
                log_message('error', 'SMTP password decryption failed: ' . $e->getMessage());
                $smtpPass = '';
            }
        }

        $smtpPort      = (int) (!empty($this->config['smtp_port']) ? $this->config['smtp_port'] : 465);
        $cryptoSetting = $this->config['smtp_crypto'] ?? 'auto';

        if ($cryptoSetting === 'auto') {
            $smtpCrypto = ($smtpPort === 587) ? 'tls' : (($smtpPort === 465) ? 'ssl' : '');
        } else {
            $smtpCrypto = ($cryptoSetting === 'none') ? '' : $cryptoSetting;
        }

        $emailConfig = [
            'mailType'    => 'html',
            'userAgent'   => 'OSPOS',
            'validate'    => true,
            'protocol'    => $this->config['protocol'] ?? 'mail',
            'mailPath'    => escapeshellarg($this->config['mailpath'] ?? '/usr/sbin/sendmail'),
            'SMTPHost'    => $this->config['smtp_host'] ?? '',
            'SMTPUser'    => $this->config['smtp_user'] ?? '',
            'SMTPPass'    => $smtpPass,
            'SMTPPort'    => $smtpPort,
            'SMTPTimeout' => (int) (!empty($this->config['smtp_timeout']) ? $this->config['smtp_timeout'] : 5),
            'SMTPCrypto'  => $smtpCrypto,
            'CRLF'        => "\r\n",
            'newline'     => "\r\n",
        ];
        $this->email->initialize($emailConfig);
    }

    /**
     * Email sending function
     * Example of use: $response = sendEmail('john@doe.com', 'Hello', 'This is a message', $filename);
     */
    public function sendEmail(string $to, string $subject, string $message, ?string $attachment = null): bool
    {
        $email = $this->email;

        $email->setFrom($this->config['email'], $this->config['company']);
        $email->setTo($to);
        $email->setSubject($subject);
        $email->setMessage($message);

        if (!empty($attachment)) {
            $email->attach($attachment);
            $email->setAttachmentCID($attachment);
        }

        $result = $email->send();

        if (!$result) {
            log_message('error', $email->printDebugger());
        }

        return $result;
    }

    /**
     * Gets the mime type of the company logo file.
     *
     * @return string Mime type or empty string if logo doesn't exist
     */
    public function getLogoMimeType(): string
    {
        $logoPath = FCPATH . 'uploads/' . $this->config['company_logo'];

        if (!empty($this->config['company_logo']) && file_exists($logoPath)) {
            $mimeType = mime_content_type($logoPath);

            return $mimeType !== false ? $mimeType : '';
        }

        return '';
    }

    /**
     * Builds an img tag for the company logo to use in email templates.
     *
     * @return string HTML img tag with base64-encoded logo, or empty string if no logo
     */
    public function buildLogoImgTag(): string
    {
        $mimeType = $this->getLogoMimeType();

        if ($mimeType === '') {
            return '';
        }

        $logoPath = FCPATH . 'uploads/' . $this->config['company_logo'];
        $logoData = base64_encode(file_get_contents($logoPath));

        return '<img id="image" src="data:' . $mimeType . ';base64,' . $logoData . '" alt="company_logo">';
    }
}
