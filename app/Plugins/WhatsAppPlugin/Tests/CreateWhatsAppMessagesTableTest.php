<?php

declare(strict_types=1);

namespace App\Plugins\WhatsAppPlugin\Tests;

use App\Plugins\WhatsAppPlugin\Migrations\CreateWhatsAppMessagesTable;
use App\Plugins\WhatsAppPlugin\Tests\Support\WhatsAppFixtureTrait;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\PluginTestCase;

class CreateWhatsAppMessagesTableTest extends PluginTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use WhatsAppFixtureTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $seedOnce    = true;
    protected $refresh     = false;
    protected $namespace   = 'App';

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();

        parent::setUp();

        $this->setUpWhatsApp();
    }

    protected function tearDown(): void
    {
        $this->tearDownWhatsApp();

        parent::tearDown();
    }

    private function recreateTable(): void
    {
        Database::forge()->dropTable('whatsapp_messages', true);
        $this->createMessagesTable();
    }

    public function testUp_CreatesTableWithAllLogColumns(): void
    {
        $this->recreateTable();

        $this->assertTrue($this->db->tableExists('whatsapp_messages'));
        $this->assertSame([
            'message_id', 'person_id', 'phone', 'direction', 'type', 'body',
            'media_id', 'filename', 'wa_message_id', 'status', 'error', 'created_at',
        ], $this->db->getFieldNames('whatsapp_messages'));
    }

    public function testUp_IsSafeToRunWhenTableAlreadyExists(): void
    {
        $this->recreateTable();
        $this->createMessagesTable();

        $this->assertTrue($this->db->tableExists('whatsapp_messages'));
    }

    public function testUp_RejectsDuplicateWaMessageId(): void
    {
        $this->recreateTable();
        $row = ['phone' => '15550001111', 'direction' => 'in', 'wa_message_id' => 'wamid.dup'];

        $this->db->table('whatsapp_messages')->insert($row);
        $this->db->table('whatsapp_messages')->ignore(true)->insert($row);

        $this->assertSame(1, $this->db->table('whatsapp_messages')->where('wa_message_id', 'wamid.dup')->countAllResults());
    }

    public function testUp_AllowsManyRowsWithoutWaMessageId(): void
    {
        $this->recreateTable();
        $row = ['phone' => '15550001111', 'direction' => 'out', 'wa_message_id' => null];

        $this->db->table('whatsapp_messages')->insert($row);
        $this->db->table('whatsapp_messages')->insert($row);

        $this->assertSame(2, $this->db->table('whatsapp_messages')->where('phone', '15550001111')->countAllResults());
    }

    public function testUp_DefaultsTypeToText(): void
    {
        $this->recreateTable();

        $this->db->table('whatsapp_messages')->insert(['phone' => '15550001111', 'direction' => 'in']);

        $row = $this->db->table('whatsapp_messages')->where('phone', '15550001111')->get()->getRow();
        $this->assertSame('text', $row->type);
    }

    public function testConstruct_AcceptsConnectionAndForge(): void
    {
        $migration = new CreateWhatsAppMessagesTable($this->db, Database::forge());

        $this->assertInstanceOf(CreateWhatsAppMessagesTable::class, $migration);
    }
}
