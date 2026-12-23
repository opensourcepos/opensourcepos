<?php

declare(strict_types=1);

namespace App\Plugins\WhatsAppPlugin\Tests;

use App\Plugins\WhatsAppPlugin\Libraries\WhatsAppConnector;
use App\Plugins\WhatsAppPlugin\Tests\Support\WhatsAppFixtureTrait;
use CodeIgniter\Test\DatabaseTestTrait;
use RuntimeException;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\PluginTestCase;

final class WhatsAppConnectorTest extends PluginTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use WhatsAppFixtureTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $seedOnce    = true;
    protected $refresh     = false;
    protected $namespace   = 'App';

    private ?string $tempFile = null;

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();

        parent::setUp();

        $this->setUpWhatsApp();
    }

    protected function tearDown(): void
    {
        if ($this->tempFile !== null && is_file($this->tempFile)) {
            unlink($this->tempFile);
        }

        $this->tearDownWhatsApp();

        parent::tearDown();
    }

    /**
     * @param array<string, bool|string> $overrides
     */
    private function connector(array $overrides = []): WhatsAppConnector
    {
        return new WhatsAppConnector($overrides + [
            'enabled'              => true,
            'api_url'              => 'https://graph.facebook.com',
            'api_version'          => 'v21.0',
            'phone_id'             => '12345',
            'token'                => 'tok-abc',
            'default_country_code' => '',
        ]);
    }

    private function pdfFile(): string
    {
        $this->tempFile = tempnam(sys_get_temp_dir(), 'wa');
        file_put_contents($this->tempFile, '%PDF-1.4 test');

        return $this->tempFile;
    }

    public function testNormalizePhone_StripsFormattingCharacters(): void
    {
        $this->assertSame('14155550123', $this->connector()->normalizePhone('(1) 415-555 0123'));
    }

    public function testNormalizePhone_ReturnsEmptyStringWhenNoDigits(): void
    {
        $this->assertSame('', $this->connector()->normalizePhone('call me'));
        $this->assertSame('', $this->connector()->normalizePhone(''));
    }

    public function testNormalizePhone_PrependsDefaultCountryCode(): void
    {
        $connector = $this->connector(['default_country_code' => '1']);

        $this->assertSame('14155550123', $connector->normalizePhone('415-555-0123'));
    }

    public function testNormalizePhone_AcceptsCountryCodeWithNonDigitCharacters(): void
    {
        $connector = $this->connector(['default_country_code' => '+1']);

        $this->assertSame('14155550123', $connector->normalizePhone('4155550123'));
    }

    public function testNormalizePhone_KeepsNumberAlreadyStartingWithCountryCode(): void
    {
        $connector = $this->connector(['default_country_code' => '1']);

        $this->assertSame('14155550123', $connector->normalizePhone('14155550123'));
    }

    public function testNormalizePhone_TreatsLeadingPlusAsInternational(): void
    {
        $connector = $this->connector(['default_country_code' => '1']);

        $this->assertSame('442071234567', $connector->normalizePhone('+44 20 7123 4567'));
    }

    public function testNormalizePhone_DropsSingleNationalTrunkZero(): void
    {
        $connector = $this->connector(['default_country_code' => '44']);

        $this->assertSame('442071234567', $connector->normalizePhone('020 7123 4567'));
    }

    public function testNormalizePhone_PreservesFurtherLeadingZeros(): void
    {
        $connector = $this->connector(['default_country_code' => '1']);

        $this->assertSame('1012345', $connector->normalizePhone('0012345'));
    }

    public function testNormalizePhone_LeavesNumberUntouchedWithoutCountryCode(): void
    {
        $this->assertSame('0415555', $this->connector()->normalizePhone('0415555'));
    }

    public function testIsConfigured_RequiresEnabledPhoneIdAndToken(): void
    {
        $this->assertTrue($this->connector()->isConfigured());
        $this->assertFalse($this->connector(['enabled' => false])->isConfigured());
        $this->assertFalse($this->connector(['phone_id' => ''])->isConfigured());
        $this->assertFalse($this->connector(['token' => ''])->isConfigured());
        $this->assertFalse((new WhatsAppConnector())->isConfigured());
    }

    public function testSendText_RejectsWhenNotConfiguredAndLogsFailure(): void
    {
        $calls = $this->injectCurl([]);

        $sent = $this->connector(['enabled' => false])->sendText('415-555-0123', 'hi', 7);

        $this->assertFalse($sent);
        $this->assertCount(0, $calls);
        $rows = $this->messageRows('4155550123');
        $this->assertCount(1, $rows);
        $this->assertSame('failed', $rows[0]->status);
        $this->assertSame(lang('WhatsAppPlugin.not_configured'), $rows[0]->error);
    }

    public function testSendText_RejectsEmptyMessage(): void
    {
        $calls = $this->injectCurl([]);

        $this->assertFalse($this->connector()->sendText('15550001111', ''));
        $this->assertCount(0, $calls);
    }

    public function testSendText_RejectsMessageOverLengthCap(): void
    {
        $calls = $this->injectCurl([]);

        $sent = $this->connector()->sendText('15550001111', str_repeat('a', WhatsAppConnector::MAX_MESSAGE_LENGTH + 1));

        $this->assertFalse($sent);
        $this->assertCount(0, $calls);
        $this->assertSame(lang('WhatsAppPlugin.message_too_long'), $this->messageRows('15550001111')[0]->error);
    }

    public function testSendText_AcceptsMessageAtLengthCap(): void
    {
        $this->injectCurl(['{"messages":[{"id":"wamid.cap"}]}']);

        $this->assertTrue($this->connector()->sendText('15550001111', str_repeat('a', WhatsAppConnector::MAX_MESSAGE_LENGTH)));
    }

    public function testSendText_RejectsPhoneWithoutDigits(): void
    {
        $calls = $this->injectCurl([]);

        $this->assertFalse($this->connector()->sendText('n/a', 'hi'));
        $this->assertCount(0, $calls);
    }

    public function testSendText_PostsTextPayloadWithBearerToken(): void
    {
        $calls = $this->injectCurl(['{"messages":[{"id":"wamid.t1"}]}']);

        $this->connector()->sendText('+1 (555) 000-1111', 'Hello there');

        $this->assertCount(1, $calls);
        $this->assertSame('https://graph.facebook.com/v21.0/12345/messages', $calls[0]['url']);
        $this->assertSame('Bearer tok-abc', $calls[0]['options']['headers']['Authorization']);
        $payload = json_decode($calls[0]['options']['body'], true);
        $this->assertArrayHasKey('messaging_product', $payload, 'Existing keys are: ' . implode(', ', array_keys($payload)));
        $this->assertSame('whatsapp', $payload['messaging_product']);
        $this->assertArrayHasKey('to', $payload, 'Existing keys are: ' . implode(', ', array_keys($payload)));
        $this->assertSame('15550001111', $payload['to']);
        $this->assertArrayHasKey('type', $payload, 'Existing keys are: ' . implode(', ', array_keys($payload)));
        $this->assertSame('text', $payload['type']);
        $this->assertSame('Hello there', $payload['text']['body']);
    }

    public function testSendText_LogsSentMessageWithWaMessageId(): void
    {
        $this->injectCurl(['{"messages":[{"id":"wamid.t1"}]}']);

        $sent = $this->connector()->sendText('15550001111', 'Hello', 9);

        $this->assertTrue($sent);
        $row = $this->messageRows('15550001111')[0];
        $this->assertSame('out', $row->direction);
        $this->assertSame('text', $row->type);
        $this->assertSame('sent', $row->status);
        $this->assertSame('wamid.t1', $row->wa_message_id);
        $this->assertSame('Hello', $row->body);
        $this->assertSame('9', (string) $row->person_id);
        $this->assertNull($row->error);
    }

    public function testSendText_LogsApiErrorMessage(): void
    {
        $this->injectCurl(['{"error":{"message":"Re-engagement message required"}}']);

        $sent = $this->connector()->sendText('15550001111', 'Hello');

        $this->assertFalse($sent);
        $row = $this->messageRows('15550001111')[0];
        $this->assertSame('failed', $row->status);
        $this->assertSame('Re-engagement message required', $row->error);
        $this->assertNull($row->wa_message_id);
    }

    public function testSendText_LogsGenericErrorWhenTransportFails(): void
    {
        $this->injectCurl([new RuntimeException('timeout')]);

        $sent = $this->connector()->sendText('15550001111', 'Hello');

        $this->assertFalse($sent);
        $this->assertSame(lang('WhatsAppPlugin.send_failed'), $this->messageRows('15550001111')[0]->error);
    }

    public function testSendText_TreatsNonJsonResponseAsFailure(): void
    {
        $this->injectCurl(['<html>bad gateway</html>']);

        $this->assertFalse($this->connector()->sendText('15550001111', 'Hello'));
    }

    public function testSendText_HonoursConfiguredApiVersionAndPhoneId(): void
    {
        $calls = $this->injectCurl(['{"messages":[{"id":"wamid.t1"}]}']);

        $this->connector(['api_version' => '/v99.0/', 'phone_id' => '777', 'api_url' => 'https://graph.facebook.com/'])
            ->sendText('15550001111', 'Hello');

        $this->assertSame('https://graph.facebook.com/v99.0/777/messages', $calls[0]['url']);
    }

    public function testSendDocument_RejectsMissingFileWithoutCallingApi(): void
    {
        $calls = $this->injectCurl([]);

        $sent = $this->connector()->sendDocument('15550001111', '/no/such/file.pdf', 'invoice.pdf');

        $this->assertFalse($sent);
        $this->assertCount(0, $calls);
        $this->assertSame('failed', $this->messageRows('15550001111')[0]->status);
    }

    public function testSendDocument_RejectsWhenNotConfigured(): void
    {
        $calls = $this->injectCurl([]);

        $this->assertFalse($this->connector(['token' => ''])->sendDocument('15550001111', $this->pdfFile(), 'invoice.pdf'));
        $this->assertCount(0, $calls);
    }

    public function testSendDocument_LogsMediaUploadFailure(): void
    {
        $this->injectCurl(['{"error":{"message":"bad file"}}']);

        $sent = $this->connector()->sendDocument('15550001111', $this->pdfFile(), 'invoice.pdf', 'Caption');

        $this->assertFalse($sent);
        $row = $this->messageRows('15550001111')[0];
        $this->assertSame('failed', $row->status);
        $this->assertSame(lang('WhatsAppPlugin.media_upload_failed'), $row->error);
        $this->assertNull($row->media_id);
    }

    public function testSendDocument_UploadsMediaThenSendsDocumentMessage(): void
    {
        $calls = $this->injectCurl(['{"id":"media-1"}', '{"messages":[{"id":"wamid.d1"}]}']);

        $sent = $this->connector()->sendDocument('15550001111', $this->pdfFile(), 'invoice.pdf', 'Your invoice', 5);

        $this->assertTrue($sent);
        $this->assertCount(2, $calls);
        $this->assertSame('https://graph.facebook.com/v21.0/12345/media', $calls[0]['url']);
        $this->assertSame('https://graph.facebook.com/v21.0/12345/messages', $calls[1]['url']);
        $payload = json_decode($calls[1]['options']['body'], true);
        $this->assertArrayHasKey('type', $payload, 'Existing keys are: ' . implode(', ', array_keys($payload)));
        $this->assertSame('document', $payload['type']);
        $this->assertArrayHasKey('document', $payload, 'Existing keys are: ' . implode(', ', array_keys($payload)));
        $this->assertSame(['id' => 'media-1', 'filename' => 'invoice.pdf', 'caption' => 'Your invoice'], $payload['document']);
    }

    public function testSendDocument_LogsDocumentRow(): void
    {
        $this->injectCurl(['{"id":"media-1"}', '{"messages":[{"id":"wamid.d1"}]}']);

        $this->connector()->sendDocument('15550001111', $this->pdfFile(), 'invoice.pdf', 'Your invoice', 5);

        $row = $this->messageRows('15550001111')[0];
        $this->assertSame('document', $row->type);
        $this->assertSame('sent', $row->status);
        $this->assertSame('media-1', $row->media_id);
        $this->assertSame('invoice.pdf', $row->filename);
        $this->assertSame('Your invoice', $row->body);
        $this->assertSame('wamid.d1', $row->wa_message_id);
    }

    public function testSendDocument_OmitsCaptionWhenEmpty(): void
    {
        $calls = $this->injectCurl(['{"id":"media-1"}', '{"messages":[{"id":"wamid.d1"}]}']);

        $this->connector()->sendDocument('15550001111', $this->pdfFile(), 'invoice.pdf');

        $payload = json_decode($calls[1]['options']['body'], true);
        $this->assertArrayNotHasKey('caption', $payload['document']);
    }

    public function testSendDocument_LogsApiErrorWhenMessageSendFails(): void
    {
        $this->injectCurl(['{"id":"media-1"}', '{"error":{"message":"outside window"}}']);

        $sent = $this->connector()->sendDocument('15550001111', $this->pdfFile(), 'invoice.pdf');

        $this->assertFalse($sent);
        $row = $this->messageRows('15550001111')[0];
        $this->assertSame('media-1', $row->media_id);
        $this->assertSame('outside window', $row->error);
    }
}
