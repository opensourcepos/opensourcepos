<?php

declare(strict_types=1);

namespace App\Plugins\WhatsAppPlugin\Tests;

use App\Libraries\Plugins\PluginManager;
use App\Models\Customer;
use App\Plugins\WhatsAppPlugin\Controllers\WhatsAppController;
use App\Plugins\WhatsAppPlugin\Tests\Support\WhatsAppFixtureTrait;
use App\Plugins\WhatsAppPlugin\WhatsAppPlugin;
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
use Tests\Support\EmployeeFixtureTrait;
use Tests\Support\PluginTestCase;
use Tests\Support\SaleFixtureTrait;

final class WhatsAppControllerTest extends PluginTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use WhatsAppFixtureTrait;
    use EmployeeFixtureTrait;
    use SaleFixtureTrait;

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
        $this->plugin->install();
        $this->enableWhatsApp();

        $manager = $this->createMock(PluginManager::class);
        $manager->method('getPlugin')->willReturn($this->plugin);
        Services::injectMock('pluginManager', $manager);
    }

    protected function tearDown(): void
    {
        $this->tearDownWhatsApp();
        Services::resetSingle('session');

        parent::tearDown();
    }

    /**
     * @param string[] $permissionIds
     */
    private function employeeWithGrants(array $permissionIds): int
    {
        $grants = array_map(
            static fn (string $permissionId): array => ['permission_id' => $permissionId, 'menu_group' => 'home'],
            $permissionIds
        );

        $personId = $this->createEmployee(grants: $grants);

        $session = Services::session();
        $session->set('person_id', $personId);
        $session->set('menu_group', 'home');

        return $personId;
    }

    private function sendDocument(int $saleId, string $type = 'invoice'): ResponseInterface
    {
        $config  = config(App::class);
        $request = new IncomingRequest($config, new SiteURI($config, 'whatsapp/sendDocument/' . $saleId . '/' . $type), '', new UserAgent());
        $request->setMethod('POST');

        return $this->controller($request, $config)->postSendDocument($saleId, $type);
    }

    private function controller(IncomingRequest $request, App $config): WhatsAppController
    {
        $controller = new WhatsAppController();
        $controller->initController($request, new Response($config), Services::logger());

        return $controller;
    }

    /**
     * @param array<string, string> $post
     */
    private function postRequest(array $post): IncomingRequest
    {
        $config  = config(App::class);
        $request = new IncomingRequest($config, new SiteURI($config, 'whatsapp'), '', new UserAgent());
        $request->setMethod('POST');
        $request->setGlobal('post', $post);

        return $request;
    }

    private function configureConnector(): void
    {
        $this->plugin->saveSettings(['phone_id' => '12345', 'token' => 'tok-abc']);
    }

    private function createCustomer(string $phone): int
    {
        $personData = [
            'first_name'   => 'Cust',
            'last_name'    => 'Omer',
            'phone_number' => $phone,
            'email'        => 'cust.' . uniqid() . '@test.com',
            'address_1'    => '1 Main St',
            'address_2'    => '',
            'city'         => '',
            'state'        => '',
            'zip'          => '',
            'country'      => '',
            'comments'     => '',
        ];
        $customerData = ['company_name' => null, 'account_number' => null, 'taxable' => 1, 'discount' => 0, 'discount_type' => 0, 'deleted' => 0];

        model(Customer::class)->saveCustomer($personData, $customerData);

        return (int) $personData['person_id'];
    }

    private function createCustomerSale(int $employeeId): int
    {
        $saleId = $this->createSale($employeeId);

        Database::connect()->table('sales')->where('sale_id', $saleId)->update(['customer_id' => $this->createCustomer('+1 (555) 444-5555')]);

        return $saleId;
    }

    private function uploadedPath(iterable $calls): string
    {
        foreach ($calls as $call) {
            if (isset($call['options']['multipart']['file'])) {
                return $call['options']['multipart']['file']->getFilename();
            }
        }

        $this->fail('No media upload was made.');
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(ResponseInterface $response): array
    {
        return json_decode($response->getBody(), true);
    }

    public function testPostSendDocument_RejectsUnknownDocumentType(): void
    {
        $personId = $this->employeeWithGrants(['whatsapp', 'sales', 'sales_stock']);
        $saleId   = $this->createSale($personId);

        $response = $this->sendDocument($saleId, 'payslip');

        $this->assertSame(400, $response->getStatusCode());
        $this->assertFalse($this->decode($response)['success']);
    }

    public function testPostSendDocument_RequiresSalesGrant(): void
    {
        $personId = $this->employeeWithGrants(['whatsapp']);
        $saleId   = $this->createSale($personId);

        $response = $this->sendDocument($saleId);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(lang('WhatsAppPlugin.sale_access_denied'), $this->decode($response)['message']);
    }

    public function testPostSendDocument_RejectsUnknownSale(): void
    {
        $this->employeeWithGrants(['whatsapp', 'sales', 'sales_stock']);

        $response = $this->sendDocument(999999999);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(lang('WhatsAppPlugin.sale_not_found'), $this->decode($response)['message']);
    }

    public function testPostSendDocument_RejectsSaleFromDisallowedStockLocation(): void
    {
        $personId = $this->employeeWithGrants(['whatsapp', 'sales']);
        $saleId   = $this->createSale($personId);

        $response = $this->sendDocument($saleId);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(lang('WhatsAppPlugin.sale_access_denied'), $this->decode($response)['message']);
    }

    public function testPostSendDocument_ReportsNoPhoneWhenAuthorizedSaleHasNoCustomerPhone(): void
    {
        $personId = $this->employeeWithGrants(['whatsapp', 'sales', 'sales_stock']);
        $saleId   = $this->createSale($personId);

        $response = $this->sendDocument($saleId);
        $body     = $this->decode($response);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertFalse($body['success']);
        $this->assertArrayHasKey('message', $body, 'Existing keys are: ' . implode(', ', array_keys($body)));
        $this->assertSame(lang('WhatsAppPlugin.no_phone'), $body['message']);
    }

    public function testConstruct_ThrowsNotFoundWhenPluginDisabled(): void
    {
        $this->employeeWithGrants(['whatsapp']);
        Database::connect()->table('plugin_config')->where('plugin_id', 'whatsapp')->where('key', 'enabled')->delete();

        $this->expectException(PageNotFoundException::class);

        new WhatsAppController();
    }

    public function testGetView_ThrowsNotFoundForNonCustomer(): void
    {
        $personId = $this->employeeWithGrants(['whatsapp']);

        $this->expectException(PageNotFoundException::class);

        $this->controller($this->postRequest([]), config(App::class))->getView($personId);
    }

    public function testPostSendForm_ReturnsNotFoundAndSendsNothingForNonCustomer(): void
    {
        $personId = $this->employeeWithGrants(['whatsapp']);
        $this->configureConnector();
        $calls = $this->injectCurl([]);

        $response = $this->controller($this->postRequest(['message' => 'hi', 'phone' => '15550001111']), config(App::class))->postSendForm($personId);
        $body     = $this->decode($response);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertFalse($body['success']);
        $this->assertArrayHasKey('person_id', $body, 'Existing keys are: ' . implode(', ', array_keys($body)));
        $this->assertSame(NEW_ENTRY, $body['person_id']);
        $this->assertCount(0, $calls);
    }

    public function testPostSendForm_UsesStoredCustomerPhoneAndIgnoresPostedPhone(): void
    {
        $this->employeeWithGrants(['whatsapp']);
        $this->configureConnector();
        $customerId = $this->createCustomer('+1 (555) 222-3333');
        $calls      = $this->injectCurl(['{"messages":[{"id":"wamid.form1"}]}']);

        $response = $this->controller($this->postRequest(['message' => 'hi', 'phone' => '19998887777']), config(App::class))->postSendForm($customerId);
        $body     = $this->decode($response);

        $this->assertTrue($body['success']);
        $this->assertArrayHasKey('person_id', $body, 'Existing keys are: ' . implode(', ', array_keys($body)));
        $this->assertSame($customerId, $body['person_id']);
        $this->assertCount(1, $calls);
        $this->assertSame('15552223333', json_decode($calls[0]['options']['body'], true)['to']);
        $this->assertCount(1, $this->messageRows('15552223333'));
        $this->assertCount(0, $this->messageRows('19998887777'));
    }

    public function testPostSendDocument_SendsPdfAndRemovesTempFile(): void
    {
        $personId = $this->employeeWithGrants(['whatsapp', 'sales', 'sales_stock']);
        $this->configureConnector();
        $saleId = $this->createCustomerSale($personId);
        $calls  = $this->injectCurl(['{"id":"media-1"}', '{"messages":[{"id":"wamid.doc1"}]}']);

        $response = $this->sendDocument($saleId);
        $body     = $this->decode($response);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($body['success']);
        $this->assertArrayHasKey('id', $body, 'Existing keys are: ' . implode(', ', array_keys($body)));
        $this->assertSame($saleId, $body['id']);
        $this->assertCount(2, $calls);
        $this->assertFileDoesNotExist($this->uploadedPath($calls));
        $payload = json_decode($calls[1]['options']['body'], true);
        $this->assertSame('media-1', $payload['document']['id']);
        $this->assertArrayHasKey('to', $payload, 'Existing keys are: ' . implode(', ', array_keys($payload)));
        $this->assertSame('15554445555', $payload['to']);
    }

    public function testPostSendDocument_RemovesTempFileWhenSendFails(): void
    {
        $personId = $this->employeeWithGrants(['whatsapp', 'sales', 'sales_stock']);
        $this->configureConnector();
        $saleId = $this->createCustomerSale($personId);
        $calls  = $this->injectCurl(['{"id":"media-1"}', '{"error":{"message":"nope"}}']);

        $body = $this->decode($this->sendDocument($saleId));

        $this->assertFalse($body['success']);
        $this->assertFileDoesNotExist($this->uploadedPath($calls));
    }

    public function testPostSendDocument_RemovesTempFileWhenTransportThrows(): void
    {
        $personId = $this->employeeWithGrants(['whatsapp', 'sales', 'sales_stock']);
        $this->configureConnector();
        $saleId = $this->createCustomerSale($personId);
        $calls  = $this->injectCurl(['{"id":"media-1"}', new RuntimeException('boom')]);

        $body = $this->decode($this->sendDocument($saleId));

        $this->assertFalse($body['success']);
        $this->assertFileDoesNotExist($this->uploadedPath($calls));
    }
}
