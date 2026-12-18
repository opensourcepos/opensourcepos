<?php

declare(strict_types=1);

namespace App\Plugins\WhatsAppPlugin\Tests\Support;

use App\Libraries\Plugins\PluginLogger;
use App\Models\PluginConfig;
use App\Plugins\WhatsAppPlugin\Migrations\CreateWhatsAppMessagesTable;
use ArrayObject;
use CodeIgniter\Config\Factories;
use CodeIgniter\Events\Events;
use CodeIgniter\HTTP\CURLRequest;
use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\ResponseInterface;
use Config\App;
use Config\Database;
use Config\Services;
use Throwable;

trait WhatsAppFixtureTrait
{
    protected function setUpWhatsApp(): void
    {
        Events::removeAllListeners();
        Services::injectMock('pluginLogger', $this->createMock(PluginLogger::class));

        $this->createMessagesTable();
        $this->cleanWhatsAppState();
    }

    protected function tearDownWhatsApp(): void
    {
        $this->cleanWhatsAppState();

        Events::removeAllListeners();
        Factories::reset('config');
        Services::resetSingle('curlrequest');
        Services::resetSingle('pluginLogger');
        Services::resetSingle('pluginManager');
    }

    protected function createMessagesTable(): void
    {
        $db = Database::connect();

        if (!class_exists(CreateWhatsAppMessagesTable::class, false)) {
            require_once dirname(__DIR__, 2) . '/Migrations/20261027120000_CreateWhatsAppMessagesTable.php';
        }

        (new CreateWhatsAppMessagesTable($db, Database::forge()))->up();
    }

    protected function cleanWhatsAppState(): void
    {
        $db = Database::connect();

        if ($db->tableExists('whatsapp_messages')) {
            $db->table('whatsapp_messages')->emptyTable();
        }

        $db->table('plugin_config')->where('plugin_id', 'whatsapp')->delete();
        $db->table('plugin_migrations')->where('plugin_id', 'whatsapp')->delete();
        $db->table('permissions')->where('module_id', 'whatsapp')->delete();
        $db->table('modules')->where('module_id', 'whatsapp')->delete();
    }

    protected function enableWhatsApp(): void
    {
        (new PluginConfig())->setValue('whatsapp', 'enabled', '1', true);
    }

    /**
     * @param list<string|Throwable> $responses bodies returned (or exceptions thrown) by consecutive post() calls
     *
     * @return ArrayObject<int, array{url: string, options: array}> every request the code under test made
     */
    protected function injectCurl(array $responses): ArrayObject
    {
        $calls = new ArrayObject();

        $curl = $this->createMock(CURLRequest::class);
        $curl->method('post')->willReturnCallback(
            static function (string $url, array $options = []) use (&$responses, $calls): ResponseInterface {
                $calls->append(['url' => $url, 'options' => $options]);

                $next = array_shift($responses);

                if ($next instanceof Throwable) {
                    throw $next;
                }

                return (new Response(config(App::class)))->setBody((string) $next);
            }
        );

        Services::injectMock('curlrequest', $curl);

        return $calls;
    }

    protected function messageRows(string $phone): array
    {
        return Database::connect()->table('whatsapp_messages')
            ->where('phone', $phone)
            ->orderBy('message_id', 'asc')
            ->get()
            ->getResult();
    }
}
