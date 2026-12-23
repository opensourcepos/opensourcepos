<?php

declare(strict_types=1);

namespace App\Plugins\WhatsAppPlugin\Tests;

use App\Libraries\Plugins\PluginManager;
use App\Plugins\WhatsAppPlugin\Controllers\WebhookController;
use App\Plugins\WhatsAppPlugin\Models\WhatsAppMessage;
use App\Plugins\WhatsAppPlugin\Tests\Support\WhatsAppFixtureTrait;
use App\Plugins\WhatsAppPlugin\WhatsAppPlugin;
use CodeIgniter\Config\Factories;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\App;
use Config\Database;
use Config\Services;
use RuntimeException;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\PluginTestCase;

final class WebhookControllerTest extends PluginTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use WhatsAppFixtureTrait;

    private const APP_SECRET   = 'app-secret-1';
    private const VERIFY_TOKEN = 'verify-me';

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $seedOnce    = true;
    protected $refresh     = false;
    protected $namespace   = 'App';

    private WhatsAppPlugin $plugin;

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();

        parent::setUp();

        $this->setUpWhatsApp();

        $this->plugin = new WhatsAppPlugin();
        $this->plugin->saveSettings(['app_secret' => self::APP_SECRET, 'verify_token' => self::VERIFY_TOKEN]);
        $this->enableWhatsApp();
        $this->injectPluginManager($this->plugin);
    }

    protected function tearDown(): void
    {
        Factories::reset('models');
        $this->tearDownWhatsApp();

        parent::tearDown();
    }

    private function injectPluginManager(?WhatsAppPlugin $plugin): void
    {
        $manager = $this->createMock(PluginManager::class);
        $manager->method('getPlugin')->willReturn($plugin);

        Services::injectMock('pluginManager', $manager);
    }

    /**
     * @param array<string, lowercase-string> $headers
     * @param array<string, string> $query
     */
    private function dispatch(string $method, string $body = '', array $headers = [], array $query = []): ResponseInterface
    {
        $config  = config(App::class);
        $request = new IncomingRequest($config, new SiteURI($config, 'plugins/whatsapp/webhook'), $body, new UserAgent());
        $request->setMethod($method);
        $request->setGlobal('get', $query);

        foreach ($headers as $name => $value) {
            $request->setHeader($name, $value);
        }

        $controller = new WebhookController();
        $controller->initController($request, new Response($config), Services::logger());

        return $controller->index();
    }

    private function signedPost(array $payload, ?string $secret = self::APP_SECRET): ResponseInterface
    {
        $body = json_encode($payload);

        return $this->dispatch('POST', $body, ['X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', $body, (string) $secret)]);
    }

    /**
     * @return array<string, array<int, array<string, array<int, mixed>>>>
     */
    private function inboundPayload(array $message): array
    {
        return ['entry' => [['changes' => [['value' => ['messages' => [$message]]]]]]];
    }

    /**
     * @return array<string, array<string, string>|string>
     */
    private function textMessage(string $id = 'wamid.in1', string $body = 'Hello'): array
    {
        return ['from' => '15550001111', 'id' => $id, 'timestamp' => '1700000000', 'type' => 'text', 'text' => ['body' => $body]];
    }

    private function storedCount(): int
    {
        return Database::connect()->table('whatsapp_messages')->countAllResults();
    }

    public function testConstruct_ThrowsNotFoundWhenPluginDisabled(): void
    {
        Database::connect()->table('plugin_config')->where('plugin_id', 'whatsapp')->where('key', 'enabled')->delete();

        $this->expectException(PageNotFoundException::class);

        new WebhookController();
    }

    public function testConstruct_ThrowsNotFoundWhenPluginNotLoaded(): void
    {
        $this->injectPluginManager(null);

        $this->expectException(PageNotFoundException::class);

        new WebhookController();
    }

    public function testIndex_EchoesChallengeWhenVerifyTokenMatches(): void
    {
        $response = $this->dispatch('GET', '', [], [
            'hub_mode' => 'subscribe', 'hub_verify_token' => self::VERIFY_TOKEN, 'hub_challenge' => '1158201444',
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('1158201444', $response->getBody());
        $this->assertStringContainsString('text/plain', $response->getHeaderLine('Content-Type'));
    }

    public function testIndex_ForbidsVerificationWithWrongToken(): void
    {
        $response = $this->dispatch('GET', '', [], [
            'hub_mode' => 'subscribe', 'hub_verify_token' => 'wrong', 'hub_challenge' => '123',
        ]);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringNotContainsString('123', (string) $response->getBody());
    }

    public function testIndex_ForbidsVerificationWithWrongMode(): void
    {
        $response = $this->dispatch('GET', '', [], [
            'hub_mode' => 'unsubscribe', 'hub_verify_token' => self::VERIFY_TOKEN, 'hub_challenge' => '123',
        ]);

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testIndex_ForbidsVerificationWhenNoVerifyTokenConfigured(): void
    {
        $this->plugin->saveSettings(['verify_token' => '']);

        $response = $this->dispatch('GET', '', [], [
            'hub_mode' => 'subscribe', 'hub_verify_token' => '', 'hub_challenge' => '123',
        ]);

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testIndex_ForbidsVerificationWithoutAnyParameters(): void
    {
        $this->assertSame(403, $this->dispatch('GET')->getStatusCode());
    }

    public function testIndex_StoresInboundTextMessage(): void
    {
        $response = $this->signedPost($this->inboundPayload($this->textMessage()));

        $this->assertSame(200, $response->getStatusCode());
        $row = $this->messageRows('15550001111')[0];
        $this->assertSame('in', $row->direction);
        $this->assertSame('text', $row->type);
        $this->assertSame('Hello', $row->body);
        $this->assertSame('received', $row->status);
        $this->assertSame('wamid.in1', $row->wa_message_id);
        $this->assertNull($row->person_id);
        $this->assertSame(date('Y-m-d H:i:s', 1700000000), $row->created_at);
    }

    public function testIndex_StoresCaptionOfInboundMedia(): void
    {
        $message = ['from' => '15550001111', 'id' => 'wamid.img', 'type' => 'image', 'image' => ['caption' => 'look']];

        $this->signedPost($this->inboundPayload($message));

        $row = $this->messageRows('15550001111')[0];
        $this->assertSame('image', $row->type);
        $this->assertSame('look', $row->body);
    }

    public function testIndex_StoresButtonReplyText(): void
    {
        $message = ['from' => '15550001111', 'id' => 'wamid.btn', 'type' => 'button', 'button' => ['text' => 'Yes']];

        $this->signedPost($this->inboundPayload($message));

        $this->assertSame('Yes', $this->messageRows('15550001111')[0]->body);
    }

    public function testIndex_StoresEmptyBodyForUnsupportedType(): void
    {
        $message = ['from' => '15550001111', 'id' => 'wamid.loc', 'type' => 'location'];

        $this->signedPost($this->inboundPayload($message));

        $this->assertSame('', $this->messageRows('15550001111')[0]->body);
    }

    public function testIndex_IgnoresRedeliveredMessage(): void
    {
        $payload = $this->inboundPayload($this->textMessage());

        $this->signedPost($payload);
        $this->signedPost($payload);

        $this->assertSame(1, $this->storedCount());
    }

    public function testIndex_SkipsMessageWithoutSender(): void
    {
        $message = $this->textMessage();
        $message['from'] = '';

        $this->signedPost($this->inboundPayload($message));

        $this->assertSame(0, $this->storedCount());
    }

    public function testIndex_StoresInboundPhoneAsDigitsOnlyWithoutDefaultCountryCode(): void
    {
        $this->plugin->saveSettings(['default_country_code' => '44']);
        $message         = $this->textMessage();
        $message['from'] = '+1 (555) 000-1111';

        $this->signedPost($this->inboundPayload($message));

        $this->assertCount(1, $this->messageRows('15550001111'));
    }

    public function testIndex_SkipsMessageWithoutId(): void
    {
        $message = $this->textMessage();
        unset($message['id']);

        $this->signedPost($this->inboundPayload($message));

        $this->assertSame(0, $this->storedCount());
    }

    public function testIndex_StoresValidMessageAfterMalformedEntry(): void
    {
        $payload = ['entry' => [['changes' => [['value' => ['messages' => ['garbage', $this->textMessage()]]]]]]];

        $this->signedPost($payload);

        $this->assertSame(1, $this->storedCount());
    }

    public function testIndex_StoresRemainingMessagesWhenOneMessageFailsToStore(): void
    {
        $stored = [];
        $calls  = 0;

        $mock = $this->createMock(WhatsAppMessage::class);
        $mock->method('existsByWaMessageId')->willReturn(false);
        $mock->method('storeWhatsAppMessage')->willReturnCallback(
            static function (array $data) use (&$stored, &$calls): bool {
                $calls++;

                if ($calls === 1) {
                    throw new RuntimeException('db down');
                }

                $stored[] = $data['wa_message_id'];

                return true;
            }
        );
        Factories::injectMock('models', WhatsAppMessage::class, $mock);

        $payload = ['entry' => [['changes' => [['value' => ['messages' => [
            $this->textMessage('wamid.a'),
            $this->textMessage('wamid.b'),
            $this->textMessage('wamid.c'),
        ]]]]]]];

        $response = $this->signedPost($payload);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['wamid.b', 'wamid.c'], $stored);
    }

    public function testIndex_AppliesDeliveryStatusUpdates(): void
    {
        Database::connect()->table('whatsapp_messages')->insert([
            'phone' => '15550001111', 'direction' => 'out', 'wa_message_id' => 'wamid.out1', 'status' => 'sent',
        ]);
        $payload = ['entry' => [['changes' => [['value' => ['statuses' => [['id' => 'wamid.out1', 'status' => 'delivered']]]]]]]];

        $this->signedPost($payload);

        $row = Database::connect()->table('whatsapp_messages')->where('wa_message_id', 'wamid.out1')->get()->getRow();
        $this->assertSame('delivered', $row->status);
    }

    public function testIndex_IgnoresStatusUpdateWithoutIdOrStatus(): void
    {
        $payload = ['entry' => [['changes' => [['value' => ['statuses' => [['id' => '', 'status' => 'read'], ['id' => 'wamid.x']]]]]]]];

        $response = $this->signedPost($payload);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testIndex_RejectsPayloadWithInvalidSignature(): void
    {
        $body = json_encode($this->inboundPayload($this->textMessage()));

        $response = $this->dispatch('POST', $body, ['X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', $body, 'other-secret')]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(0, $this->storedCount());
    }

    public function testIndex_RejectsPayloadWithoutSignatureHeader(): void
    {
        $response = $this->dispatch('POST', json_encode($this->inboundPayload($this->textMessage())));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(0, $this->storedCount());
    }

    public function testIndex_RejectsSignatureWithoutSha256Prefix(): void
    {
        $body = json_encode($this->inboundPayload($this->textMessage()));

        $this->dispatch('POST', $body, ['X-Hub-Signature-256' => hash_hmac('sha256', $body, self::APP_SECRET)]);

        $this->assertSame(0, $this->storedCount());
    }

    public function testIndex_RejectsSignatureOfDifferentBody(): void
    {
        $signed = json_encode($this->inboundPayload($this->textMessage('wamid.a', 'original')));
        $sent   = json_encode($this->inboundPayload($this->textMessage('wamid.a', 'tampered')));

        $this->dispatch('POST', $sent, ['X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', $signed, self::APP_SECRET)]);

        $this->assertSame(0, $this->storedCount());
    }

    public function testIndex_RejectsEverythingWhenNoAppSecretStored(): void
    {
        $this->plugin->saveSettings(['app_secret' => '', 'clear_app_secret' => '1']);

        $body     = json_encode($this->inboundPayload($this->textMessage()));
        $response = $this->dispatch('POST', $body, ['X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', $body, '')]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(0, $this->storedCount());
    }

    public function testIndex_AcknowledgesMalformedJsonWithoutStoringAnything(): void
    {
        $body = '{not json';

        $response = $this->dispatch('POST', $body, ['X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', $body, self::APP_SECRET)]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(0, $this->storedCount());
    }

    public function testIndex_AcknowledgesWithEmptyPlainTextBody(): void
    {
        $response = $this->signedPost($this->inboundPayload($this->textMessage()));

        $this->assertSame('', (string) $response->getBody());
        $this->assertStringContainsString('text/plain', $response->getHeaderLine('Content-Type'));
    }
}
