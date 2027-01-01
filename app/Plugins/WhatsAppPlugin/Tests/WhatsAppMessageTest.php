<?php

declare(strict_types=1);

namespace App\Plugins\WhatsAppPlugin\Tests;

use App\Plugins\WhatsAppPlugin\Models\WhatsAppMessage;
use App\Plugins\WhatsAppPlugin\Tests\Support\WhatsAppFixtureTrait;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\PluginTestCase;

final class WhatsAppMessageTest extends PluginTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use WhatsAppFixtureTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $seedOnce    = true;
    protected $refresh     = false;
    protected $namespace   = 'App';

    private WhatsAppMessage $model;

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();

        parent::setUp();

        $this->setUpWhatsApp();
        $this->model = model(WhatsAppMessage::class);
    }

    protected function tearDown(): void
    {
        $this->tearDownWhatsApp();

        parent::tearDown();
    }

    /**
     * @param array<string, int|string|null> $overrides
     */
    private function store(array $overrides = []): int
    {
        return $this->model->storeWhatsAppMessage($overrides + [
            'phone'     => '15550001111',
            'direction' => 'out',
            'type'      => 'text',
            'body'      => 'hello',
        ]);
    }

    private function statusOf(string $waMessageId): ?string
    {
        return Database::connect()->table('whatsapp_messages')
            ->where('wa_message_id', $waMessageId)
            ->get()
            ->getRow()
            ->status;
    }

    private function findMessage(int $id): object
    {
        $message = $this->model->find($id);
        $this->assertIsObject($message);

        return $message;
    }

    public function testStoreWhatsAppMessage_ReturnsInsertedId(): void
    {
        $id = $this->store();

        $this->assertGreaterThan(0, $id);
        $this->assertSame('hello', $this->findMessage($id)->body);
    }

    public function testStoreWhatsAppMessage_DefaultsCreatedAtToNow(): void
    {
        $before = time();
        $id     = $this->store();

        $createdAt = strtotime((string) $this->findMessage($id)->created_at);
        $this->assertGreaterThanOrEqual($before, $createdAt);
        $this->assertLessThanOrEqual(time(), $createdAt);
    }

    public function testStoreWhatsAppMessage_KeepsSuppliedCreatedAt(): void
    {
        $id = $this->store(['created_at' => '2025-01-02 03:04:05']);

        $this->assertSame('2025-01-02 03:04:05', $this->findMessage($id)->created_at);
    }

    public function testExistsByWaMessageId_ReturnsTrueOnlyForStoredId(): void
    {
        $this->store(['wa_message_id' => 'wamid.known']);

        $this->assertTrue($this->model->existsByWaMessageId('wamid.known'));
        $this->assertFalse($this->model->existsByWaMessageId('wamid.unknown'));
    }

    public function testGetConversation_ReturnsOnlyThatPhoneOldestFirst(): void
    {
        $this->store(['body' => 'second', 'created_at' => '2025-01-01 10:00:00']);
        $this->store(['body' => 'first', 'created_at' => '2025-01-01 09:00:00']);
        $this->store(['body' => 'other phone', 'phone' => '15550002222']);

        $bodies = array_column($this->model->getConversation('15550001111')->getResultArray(), 'body');

        $this->assertSame(['first', 'second'], $bodies);
    }

    public function testGetConversation_BreaksTimestampTiesByMessageId(): void
    {
        $this->store(['body' => 'a', 'created_at' => '2025-01-01 09:00:00']);
        $this->store(['body' => 'b', 'created_at' => '2025-01-01 09:00:00']);

        $bodies = array_column($this->model->getConversation('15550001111')->getResultArray(), 'body');

        $this->assertSame(['a', 'b'], $bodies);
    }

    public function testGetConversation_HonoursLimit(): void
    {
        $this->store();
        $this->store();
        $this->store();

        $this->assertSame(2, $this->model->getConversation('15550001111', 2)->getNumRows());
    }

    public function testGetRecentConversations_GroupsByPhoneAndKeepsPersonId(): void
    {
        $this->store(['person_id' => null, 'direction' => 'in', 'created_at' => '2025-01-01 09:00:00']);
        $this->store(['person_id' => 42, 'created_at' => '2025-01-01 10:00:00']);

        $rows = $this->model->getRecentConversations();

        $this->assertCount(1, $rows);
        $this->assertSame('15550001111', $rows[0]['phone']);
        $this->assertSame('42', (string) $rows[0]['person_id']);
        $this->assertSame('2', (string) $rows[0]['message_count']);
        $this->assertSame('2025-01-01 10:00:00', $rows[0]['last_activity']);
    }

    public function testGetRecentConversations_OrdersMostRecentlyActiveFirst(): void
    {
        $this->store(['phone' => '15550001111', 'created_at' => '2025-01-01 09:00:00']);
        $this->store(['phone' => '15550002222', 'created_at' => '2025-01-02 09:00:00']);

        $phones = array_column($this->model->getRecentConversations(), 'phone');

        $this->assertSame(['15550002222', '15550001111'], $phones);
    }

    public function testGetRecentConversations_HonoursLimit(): void
    {
        $this->store(['phone' => '15550001111']);
        $this->store(['phone' => '15550002222']);

        $this->assertCount(1, $this->model->getRecentConversations(1));
    }

    public function testUpdateStatus_AdvancesSentToDelivered(): void
    {
        $this->store(['wa_message_id' => 'wamid.1', 'status' => 'sent']);

        $this->assertTrue($this->model->updateStatus('wamid.1', 'delivered'));
        $this->assertSame('delivered', $this->statusOf('wamid.1'));
    }

    public function testUpdateStatus_AdvancesDeliveredToRead(): void
    {
        $this->store(['wa_message_id' => 'wamid.1', 'status' => 'delivered']);

        $this->model->updateStatus('wamid.1', 'read');

        $this->assertSame('read', $this->statusOf('wamid.1'));
    }

    public function testUpdateStatus_IgnoresLateDeliveredAfterRead(): void
    {
        $this->store(['wa_message_id' => 'wamid.1', 'status' => 'read']);

        $this->assertTrue($this->model->updateStatus('wamid.1', 'delivered'));
        $this->assertSame('read', $this->statusOf('wamid.1'));
    }

    public function testUpdateStatus_IgnoresSentAfterDelivered(): void
    {
        $this->store(['wa_message_id' => 'wamid.1', 'status' => 'delivered']);

        $this->model->updateStatus('wamid.1', 'sent');

        $this->assertSame('delivered', $this->statusOf('wamid.1'));
    }

    public function testUpdateStatus_AppliesRankedStatusToMessageWithoutStatus(): void
    {
        $this->store(['wa_message_id' => 'wamid.1', 'status' => null]);

        $this->model->updateStatus('wamid.1', 'sent');

        $this->assertSame('sent', $this->statusOf('wamid.1'));
    }

    public function testUpdateStatus_AppliesRankedStatusOverUnrankedStatus(): void
    {
        $this->store(['wa_message_id' => 'wamid.1', 'status' => 'failed']);

        $this->model->updateStatus('wamid.1', 'delivered');

        $this->assertSame('delivered', $this->statusOf('wamid.1'));
    }

    public function testUpdateStatus_AlwaysAppliesFailed(): void
    {
        $this->store(['wa_message_id' => 'wamid.1', 'status' => 'read']);

        $this->model->updateStatus('wamid.1', 'failed');

        $this->assertSame('failed', $this->statusOf('wamid.1'));
    }

    public function testUpdateStatus_ReportsSuccessForUnknownMessageId(): void
    {
        $this->assertTrue($this->model->updateStatus('wamid.missing', 'read'));
    }

    public function testUpdateStatus_LeavesOtherMessagesUntouched(): void
    {
        $this->store(['wa_message_id' => 'wamid.1', 'status' => 'sent']);
        $this->store(['wa_message_id' => 'wamid.2', 'status' => 'sent']);

        $this->model->updateStatus('wamid.1', 'read');

        $this->assertSame('sent', $this->statusOf('wamid.2'));
    }
}
