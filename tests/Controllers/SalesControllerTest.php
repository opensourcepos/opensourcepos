<?php

declare(strict_types=1);

namespace Tests\Controllers;

use App\Libraries\Email_lib;
use App\Models\Employee;
use App\Models\Stock_location;
use CodeIgniter\Config\Factories;
use CodeIgniter\Config\Services;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Exceptions\PageNotFoundException;
use Config\Database;
use Config\OSPOS;
use DOMDocument;
use DOMXPath;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\EmployeeFixtureTrait;
use Tests\Support\ItemFixtureTrait;
use Tests\Support\SaleFixtureTrait;

/**
 * Regression tests for the Sales per-endpoint access-control bypass.
 *
 * A cashier holding only the base "sales" grant (no "reports_sales") must
 * not be able to reach the per-sale endpoints that getManage() gates
 * behind reports_sales: getSearch, getRow, getEdit, postSave, getReceipt,
 * getInvoice, getSendPdf, getSendReceipt.
 *
 * Also covers: getSearch() (the AJAX endpoint that
 * supplies every row of the Sales Takings list) was the one sibling that
 * returned the full ledger and was missing the reports_sales check.
 */
final class SalesControllerTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use FeatureTestTrait;
    use ItemFixtureTrait;
    use EmployeeFixtureTrait;
    use SaleFixtureTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $seedOnce    = true;
    protected $refresh     = false;
    protected $namespace   = 'App';

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();

        parent::setUp();

        config(OSPOS::class)->update_settings();
    }

    protected function tearDown(): void
    {
        Factories::reset('libraries');

        parent::tearDown();
    }

    /**
     * Cashier with bare "sales" + "sales_stock" grants. "sales_stock" is
     * required alongside "sales": Employee::has_module_grant('sales', ...)
     * treats the bare "sales" grant as insufficient once any sales_*
     * submodule permission exists in the permissions table (see
     * has_subpermissions()). Deliberately NOT "reports_sales" — that is the
     * grant this test exercises the gate on.
     */
    protected function createCashierEmployee(): int
    {
        return $this->createEmployee(
            first_name: 'Cashier',
            last_name:  'NoReports',
            email:      'cashier.' . uniqid() . '@test.com',
            username:   'cashier_' . uniqid(),
            grants: [
                ['permission_id' => 'sales', 'menu_group' => 'home'],
                ['permission_id' => 'sales_stock', 'menu_group' => 'home'],
            ],
        );
    }

    protected function createReportsSalesEmployee(): int
    {
        return $this->createEmployee(
            first_name: 'Supervisor',
            last_name:  'WithReports',
            email:      'supervisor.' . uniqid() . '@test.com',
            username:   'supervisor_' . uniqid(),
            grants: [
                ['permission_id' => 'sales', 'menu_group' => 'home'],
                ['permission_id' => 'sales_stock', 'menu_group' => 'home'],
                ['permission_id' => 'reports_sales', 'menu_group' => 'home'],
            ],
        );
    }

    protected function createCashierWithoutChangePriceGrant(): int
    {
        return $this->createEmployee(
            first_name: 'Cashier',
            last_name:  'NoChangePrice',
            email:      'cashier-nochangeprice.' . uniqid() . '@test.com',
            username:   'cashier_nochangeprice_' . uniqid(),
            grants: [
                ['permission_id' => 'sales', 'menu_group' => 'home'],
                ['permission_id' => 'sales_stock', 'menu_group' => 'home'],
            ],
        );
    }

    protected function createCashierWithChangePriceGrant(): int
    {
        return $this->createEmployee(
            first_name: 'Cashier',
            last_name:  'ChangePrice',
            email:      'cashier-changeprice.' . uniqid() . '@test.com',
            username:   'cashier_changeprice_' . uniqid(),
            grants: [
                ['permission_id' => 'sales', 'menu_group' => 'home'],
                ['permission_id' => 'sales_stock', 'menu_group' => 'home'],
                ['permission_id' => 'sales_change_price', 'menu_group' => 'home'],
            ],
        );
    }

    protected function loginAs(int $personId): void
    {
        $this->withSession([
            'person_id'  => $personId,
            'menu_group' => 'home',
        ]);
    }

    /**
     * Seeds a single cart line directly in the session, mirroring the shape
     * Sale_lib::add_item() produces, so tests can target postEditItem's
     * authorization branch without exercising the full add-item flow.
     */
    protected function seedCartLine(int $line, string $price, int $itemId, int $discountType = PERCENT, string $discount = '0', string $quantity = '1'): void
    {
        $this->withSession(array_merge($this->session, [
            'sales_cart' => [
                $line => [
                    'item_id'               => $itemId,
                    'item_location'         => 1,
                    'stock_name'            => 'Test Location',
                    'line'                  => $line,
                    'name'                  => 'Test Item',
                    'item_number'           => 'TEST-1',
                    'attribute_values'      => null,
                    'attribute_dtvalues'    => null,
                    'description'           => 'Test Item',
                    'serialnumber'          => '',
                    'allow_alt_description' => false,
                    'is_serialized'         => false,
                    'quantity'              => $quantity,
                    'discount'              => $discount,
                    'discount_type'         => $discountType,
                    'in_stock'              => '10',
                    'price'                 => $price,
                    'cost_price'            => '1.00',
                    'total'                 => $price,
                    'discounted_total'      => $price,
                    'print_option'          => PRINT_YES,
                    'stock_type'            => HAS_NO_STOCK,
                    'item_type'             => ITEM,
                    'hsn_code'              => null,
                    'tax_category_id'       => null,
                ],
            ],
        ]));
    }

    public function testCashierWithoutReportsSalesCannotGetRow(): void
    {
        $cashierId = $this->createCashierEmployee();
        $saleId = $this->createSale($cashierId);
        $this->loginAs($cashierId);

        $response = $this->get('/sales/row/' . $saleId);

        $response->assertStatus(403);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
    }

    public function testCashierWithoutReportsSalesCannotGetSearch(): void
    {
        $cashierId = $this->createCashierEmployee();
        $this->createSale($cashierId);
        $this->loginAs($cashierId);

        $response = $this->get('/sales/search');

        $response->assertStatus(403);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
        $this->assertArrayHasKey('message', $result, 'Existing keys are: ' . implode(', ', array_keys($result)));
        $this->assertSame(lang('Sales.not_authorized'), $result['message']);
    }

    public function testCashierWithoutReportsSalesCannotGetEdit(): void
    {
        $cashierId = $this->createCashierEmployee();
        $saleId = $this->createSale($cashierId);
        $this->loginAs($cashierId);

        $response = $this->get('/sales/edit/' . $saleId);

        $response->assertRedirect();
        $this->assertStringContainsString('no_access', (string) $response->getRedirectUrl());
    }

    public function testCashierWithoutReportsSalesCannotGetReceipt(): void
    {
        $cashierId = $this->createCashierEmployee();
        $saleId = $this->createSale($cashierId);
        $this->loginAs($cashierId);

        $response = $this->get('/sales/receipt/' . $saleId);

        $response->assertRedirect();
        $this->assertStringContainsString('no_access', (string) $response->getRedirectUrl());
    }

    public function testCashierWithoutReportsSalesCannotGetInvoice(): void
    {
        $cashierId = $this->createCashierEmployee();
        $saleId = $this->createSale($cashierId);
        $this->loginAs($cashierId);

        $response = $this->get('/sales/invoice/' . $saleId);

        $response->assertRedirect();
        $this->assertStringContainsString('no_access', (string) $response->getRedirectUrl());
    }

    public function testCashierWithoutReportsSalesCannotSendPdf(): void
    {
        $cashierId = $this->createCashierEmployee();
        $saleId = $this->createSale($cashierId);
        $this->loginAs($cashierId);

        $response = $this->get('/sales/sendpdf/' . $saleId);

        $response->assertStatus(403);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
    }

    public function testCashierWithoutReportsSalesCannotSendReceipt(): void
    {
        $cashierId = $this->createCashierEmployee();
        $saleId = $this->createSale($cashierId);
        $this->loginAs($cashierId);

        $response = $this->get('/sales/sendreceipt/' . $saleId);

        $response->assertStatus(403);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
    }

    public function testCashierWithoutReportsSalesCannotPostSave(): void
    {
        $cashierId = $this->createCashierEmployee();
        $saleId = $this->createSale($cashierId);
        $this->loginAs($cashierId);

        $response = $this->post('/sales/save/' . $saleId, [
            'date'              => date('m/d/Y H:i:s'),
            'customer_id'       => '',
            'employee_id'       => $cashierId,
            'comment'           => 'tampered',
            'invoice_number'    => '',
            'number_of_payments'=> 0,
            'payment_type_new'  => '--',
            'payment_amount_new'=> '',
        ]);

        $response->assertStatus(403);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
        $this->assertArrayHasKey('message', $result, 'Existing keys are: ' . implode(', ', array_keys($result)));
        $this->assertSame(lang('Sales.not_authorized'), $result['message']);
    }

    public function testEmployeeWithReportsSalesCanGetSearch(): void
    {
        $supervisorId = $this->createReportsSalesEmployee();
        $this->createSale($supervisorId);
        $this->loginAs($supervisorId);

        $response = $this->get('/sales/search');

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertArrayNotHasKey('success', $result);
        $this->assertArrayHasKey('total', $result);
        $this->assertArrayHasKey('rows', $result);
        $this->assertArrayHasKey('payment_summary', $result);
    }

    public function testEmployeeWithReportsSalesCanGetRow(): void
    {
        $supervisorId = $this->createReportsSalesEmployee();
        $saleId = $this->createSale($supervisorId);
        $this->loginAs($supervisorId);

        $response = $this->get('/sales/row/' . $saleId);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertArrayNotHasKey('success', $result);
    }

    public function testEmployeeWithReportsSalesCanGetEdit(): void
    {
        $supervisorId = $this->createReportsSalesEmployee();
        $saleId = $this->createSale($supervisorId);
        $this->loginAs($supervisorId);

        $response = $this->get('/sales/edit/' . $saleId);

        $response->assertStatus(200);
    }

    public function testCashierWithoutGrantCannotChangePrice(): void
    {
        $cashierId = $this->createCashierWithoutChangePriceGrant();
        $this->loginAs($cashierId);
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->seedCartLine(1, '5.00', $itemId);

        $response = $this->post('/sales/editItem/1', [
            'description'  => 'Test Item',
            'serialnumber' => '',
            'price'        => '0.01',
            'quantity'     => '1',
            'discount'     => '0',
            'location'     => '1',
        ]);

        $response->assertStatus(200);
        $response->assertSee(lang('Sales.not_authorized'));

        $session = Services::session();
        $cart = $session->get('sales_cart');
        $this->assertEquals('5.00', $cart[1]['price']);
    }

    public function testCashierWithoutGrantCanEditQuantityAtSamePrice(): void
    {
        $cashierId = $this->createCashierWithoutChangePriceGrant();
        $this->loginAs($cashierId);
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->seedCartLine(1, '5.00', $itemId);

        $response = $this->post('/sales/editItem/1', [
            'description'  => 'Test Item',
            'serialnumber' => '',
            'price'        => '5.00',
            'quantity'     => '3',
            'discount'     => '0',
            'location'     => '1',
        ]);

        $response->assertStatus(200);

        $session = Services::session();
        $cart = $session->get('sales_cart');
        $this->assertEquals('3', $cart[1]['quantity']);
        $this->assertEquals('5.00', $cart[1]['price']);
    }

    public function testCashierWithGrantCanChangePrice(): void
    {
        $cashierId = $this->createCashierWithChangePriceGrant();
        $this->loginAs($cashierId);
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->seedCartLine(1, '5.00', $itemId);

        $response = $this->post('/sales/editItem/1', [
            'description'  => 'Test Item',
            'serialnumber' => '',
            'price'        => '0.01',
            'quantity'     => '1',
            'discount'     => '0',
            'location'     => '1',
        ]);

        $response->assertStatus(200);

        $session = Services::session();
        $cart = $session->get('sales_cart');
        $this->assertEquals('0.01', $cart[1]['price']);
    }

    public function testPostEditItem_AcceptsFixedDiscountAboveHundredWithoutDiscountType(): void
    {
        $cashierId = $this->createCashierWithoutChangePriceGrant();
        $this->loginAs($cashierId);
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->seedCartLine(1, '200.00', $itemId, FIXED);

        $response = $this->post('/sales/editItem/1', [
            'description'  => 'Test Item',
            'serialnumber' => '',
            'price'        => '200.00',
            'quantity'     => '1',
            'discount'     => '150',
            'location'     => '1',
        ]);

        $response->assertStatus(200);
        $response->assertDontSee(lang('Sales.discount_percent_exceeds_100'));

        $session = Services::session();
        $cart = $session->get('sales_cart');
        $this->assertSame('150', $cart[1]['discount']);
        $this->assertSame(FIXED, $cart[1]['discount_type']);
    }

    public function testPostEditItem_RejectsFixedDiscountAboveLineTotalWithoutDiscountType(): void
    {
        $cashierId = $this->createCashierWithoutChangePriceGrant();
        $this->loginAs($cashierId);
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->seedCartLine(1, '50.00', $itemId, FIXED);

        $response = $this->post('/sales/editItem/1', [
            'description'  => 'Test Item',
            'serialnumber' => '',
            'price'        => '50.00',
            'quantity'     => '1',
            'discount'     => '60',
            'location'     => '1',
        ]);

        $response->assertStatus(200);
        $response->assertSee(lang('Sales.discount_exceeds_item_total'));

        $session = Services::session();
        $cart = $session->get('sales_cart');
        $this->assertSame('0', $cart[1]['discount']);
    }

    public function testPostEditItem_RejectsFixedDiscountAboveUnitPriceWithoutDiscountType(): void
    {
        $cashierId = $this->createCashierWithoutChangePriceGrant();
        $this->loginAs($cashierId);
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->seedCartLine(1, '100.00', $itemId, FIXED);

        $response = $this->post('/sales/editItem/1', [
            'description'  => 'Test Item',
            'serialnumber' => '',
            'price'        => '100.00',
            'quantity'     => '2',
            'discount'     => '150',
            'location'     => '1',
        ]);

        $response->assertStatus(200);
        $response->assertSee(lang('Sales.discount_exceeds_item_total'));

        $session = Services::session();
        $cart = $session->get('sales_cart');
        $this->assertSame('0', $cart[1]['discount']);
    }

    public function testPostEditItem_RejectsFixedDiscountAboveUnitPriceBeyondCurrencyDecimals(): void
    {
        $cashierId = $this->createCashierWithoutChangePriceGrant();
        $this->loginAs($cashierId);
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->seedCartLine(1, '200.00', $itemId, FIXED);

        $response = $this->post('/sales/editItem/1', [
            'description'  => 'Test Item',
            'serialnumber' => '',
            'price'        => '200.00',
            'quantity'     => '1000',
            'discount'     => '200.009',
            'location'     => '1',
        ]);

        $response->assertStatus(200);
        $response->assertSee(lang('Sales.discount_exceeds_item_total'));

        $session = Services::session();
        $cart = $session->get('sales_cart');
        $this->assertSame('0', $cart[1]['discount']);
    }

    public function testPostEditItem_RejectsLargeFixedDiscountWithoutBcmathError(): void
    {
        $cashierId = $this->createCashierWithoutChangePriceGrant();
        $this->loginAs($cashierId);
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->seedCartLine(1, '200.00', $itemId, FIXED);

        // As a string this float becomes "1.0E+14", which bcmath rejects
        $response = $this->post('/sales/editItem/1', [
            'description'  => 'Test Item',
            'serialnumber' => '',
            'price'        => '200.00',
            'quantity'     => '1',
            'discount'     => '99999999999999.99',
            'location'     => '1',
        ]);

        $response->assertStatus(200);
        $response->assertSee(lang('Sales.discount_exceeds_item_total'));

        $session = Services::session();
        $cart = $session->get('sales_cart');
        $this->assertSame('0', $cart[1]['discount']);
    }

    public function testPostEditItem_RejectsPercentDiscountAboveHundredWithoutDiscountType(): void
    {
        $cashierId = $this->createCashierWithoutChangePriceGrant();
        $this->loginAs($cashierId);
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->seedCartLine(1, '200.00', $itemId);

        $response = $this->post('/sales/editItem/1', [
            'description'  => 'Test Item',
            'serialnumber' => '',
            'price'        => '200.00',
            'quantity'     => '1',
            'discount'     => '150',
            'location'     => '1',
        ]);

        $response->assertStatus(200);
        $response->assertSee(lang('Sales.discount_percent_exceeds_100'));

        $session = Services::session();
        $cart = $session->get('sales_cart');
        $this->assertSame('0', $cart[1]['discount']);
    }

    public function testPostEditItem_RejectsUnknownDiscountType(): void
    {
        $cashierId = $this->createCashierWithoutChangePriceGrant();
        $this->loginAs($cashierId);
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->seedCartLine(1, '50.00', $itemId);

        $response = $this->post('/sales/editItem/1', [
            'description'   => 'Test Item',
            'serialnumber'  => '',
            'price'         => '50.00',
            'quantity'      => '1',
            'discount'      => '150',
            'discount_type' => '2',
            'location'      => '1',
        ]);

        $response->assertStatus(200);
        $response->assertSee(lang('Sales.error_editing_item'));

        $session = Services::session();
        $cart = $session->get('sales_cart');
        $this->assertSame('0', $cart[1]['discount']);
        $this->assertSame(PERCENT, $cart[1]['discount_type']);
    }

    public function testPostEditItem_RejectsNonNumericDiscountType(): void
    {
        $cashierId = $this->createCashierWithoutChangePriceGrant();
        $this->loginAs($cashierId);
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->seedCartLine(1, '50.00', $itemId);

        $response = $this->post('/sales/editItem/1', [
            'description'   => 'Test Item',
            'serialnumber'  => '',
            'price'         => '50.00',
            'quantity'      => '1',
            'discount'      => '10',
            'discount_type' => 'abc',
            'location'      => '1',
        ]);

        $response->assertStatus(200);
        $response->assertSee(lang('Sales.error_editing_item'));

        $session = Services::session();
        $cart = $session->get('sales_cart');
        $this->assertSame('0', $cart[1]['discount']);
        $this->assertSame(PERCENT, $cart[1]['discount_type']);
    }

    public function testPostEditItem_RejectsUnknownDiscountTypeFromCartLine(): void
    {
        $cashierId = $this->createCashierWithoutChangePriceGrant();
        $this->loginAs($cashierId);
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->seedCartLine(1, '50.00', $itemId, 2);

        $response = $this->post('/sales/editItem/1', [
            'description'  => 'Test Item',
            'serialnumber' => '',
            'price'        => '50.00',
            'quantity'     => '1',
            'discount'     => '150',
            'location'     => '1',
        ]);

        $response->assertStatus(200);
        $response->assertSee(lang('Sales.error_editing_item'));

        $session = Services::session();
        $cart = $session->get('sales_cart');
        $this->assertSame('0', $cart[1]['discount']);
    }

    public function testPostAdd_ReturnModeAddsItemWhoseBarcodeMatchesASaleNumber(): void
    {
        $cashierId = $this->createCashierEmployee();
        $saleId    = $this->createCompletedServiceSaleWithEmailCustomer($cashierId);
        $itemId    = $this->createTestItem(HAS_NO_STOCK);
        $barcode   = str_pad((string) $saleId, 13, '0', STR_PAD_LEFT);
        Database::connect()->table('items')->where('item_id', $itemId)->update(['item_number' => $barcode]);
        $this->loginAs($cashierId);
        $this->withSession(array_merge($this->session, ['sales_mode' => 'return']));

        $this->post('/sales/add', ['item' => $barcode])->assertStatus(200);

        $cart = Services::session()->get('sales_cart');
        $this->assertCount(1, $cart);
        $this->assertSame($itemId, (int) array_values($cart)[0]['item_id']);
        $this->assertSame('-1', array_values($cart)[0]['quantity']);
        $this->assertNull(Services::session()->get('return_original_sale_id'));
    }

    public function testPostAdd_ReturnModeAddsItemWhoseBarcodeMatchesAnInvoiceNumber(): void
    {
        $cashierId = $this->createCashierEmployee();
        $saleId    = $this->createCompletedServiceSaleWithEmailCustomer($cashierId);
        $itemId    = $this->createTestItem(HAS_NO_STOCK);
        $barcode   = str_pad((string) $saleId, 13, '0', STR_PAD_LEFT);
        Database::connect()->table('items')->where('item_id', $itemId)->update(['item_number' => $barcode]);
        Database::connect()->table('sales')->where('sale_id', $saleId)->update(['invoice_number' => $barcode]);
        $this->loginAs($cashierId);
        $this->withSession(array_merge($this->session, ['sales_mode' => 'return']));

        $this->post('/sales/add', ['item' => $barcode])->assertStatus(200);

        $cart = Services::session()->get('sales_cart');
        $this->assertCount(1, $cart);
        $this->assertSame($itemId, (int) array_values($cart)[0]['item_id']);
        $this->assertNull(Services::session()->get('return_original_sale_id'));
    }

    public function testPostAdd_ReturnModeAddsItemNumberWithSurroundingSpaces(): void
    {
        $cashierId = $this->createCashierEmployee();
        $saleId    = $this->createCompletedServiceSaleWithEmailCustomer($cashierId);
        $itemId    = $this->createTestItem(HAS_NO_STOCK);
        $barcode   = str_pad((string) $saleId, 13, '0', STR_PAD_LEFT);
        Database::connect()->table('items')->where('item_id', $itemId)->update(['item_number' => $barcode]);
        $this->loginAs($cashierId);
        $this->withSession(array_merge($this->session, ['sales_mode' => 'return']));

        $this->post('/sales/add', ['item' => " {$barcode} "])->assertStatus(200);

        $cart = Services::session()->get('sales_cart');
        $this->assertCount(1, $cart);
        $this->assertSame($itemId, (int) array_values($cart)[0]['item_id']);
    }

    public function testPostAdd_ReturnModeLoadsSaleWhenNumberMatchesNoItem(): void
    {
        $cashierId  = $this->createCashierEmployee();
        $saleId     = $this->createCompletedServiceSaleWithEmailCustomer($cashierId);
        $db         = Database::connect();
        $saleItemId = (int) $db->table('sales_items')->where('sale_id', $saleId)->get()->getRow()->item_id;
        // An earlier Sale::search() can leave a sales_items_temp table on the shared connection without the columns Customer::get_stats() needs to render the register.
        $db->query('DROP TEMPORARY TABLE IF EXISTS ' . $db->prefixTable('sales_items_temp'));
        $this->loginAs($cashierId);
        $this->withSession(array_merge($this->session, ['sales_mode' => 'return']));

        $this->post('/sales/add', ['item' => str_pad((string) $saleId, 13, '0', STR_PAD_LEFT)])->assertStatus(200);

        $cart = Services::session()->get('sales_cart');
        $this->assertCount(1, $cart);
        $this->assertSame($saleItemId, (int) array_values($cart)[0]['item_id']);
        $this->assertSame('-1', array_values($cart)[0]['quantity']);
        $this->assertSame($saleId, Services::session()->get('return_original_sale_id'));
    }

    public function testPostAdd_RejectsReturnOfSuspendedOrCanceledSale(): void
    {
        $cashierId = $this->createCashierEmployee();
        $saleId    = $this->createSale($cashierId);
        $invoice   = 'INV-' . uniqid();
        $sales     = Database::connect()->table('sales');
        $sales->where('sale_id', $saleId)->update(['invoice_number' => $invoice]);
        $this->loginAs($cashierId);

        foreach ([SUSPENDED, CANCELED] as $status) {
            $sales->where('sale_id', $saleId)->update(['sale_status' => $status]);

            foreach (["POS {$saleId}", str_pad((string) $saleId, 13, '0', STR_PAD_LEFT), $invoice] as $receipt) {
                $this->withSession(array_merge($this->session, ['sales_mode' => 'return']));

                $this->post('/sales/add', ['item' => $receipt])->assertSee(lang('Sales.unable_to_add_item'));

                $this->assertEmpty(Services::session()->get('sales_cart'));
                $this->assertNull(Services::session()->get('return_original_sale_id'));
            }
        }
    }

    public function testPostAdd_AcceptsReturnOfCompletedSaleByInvoiceNumber(): void
    {
        $cashierId = $this->createCashierEmployee();
        $saleId    = $this->createCompletedServiceSaleWithEmailCustomer($cashierId);
        $invoice   = 'INV-' . uniqid();
        $db        = Database::connect();
        $db->table('sales')->where('sale_id', $saleId)->update(['invoice_number' => $invoice]);
        $db->query('DROP TEMPORARY TABLE IF EXISTS ' . $db->prefixTable('sales_items_temp'));
        $this->loginAs($cashierId);
        $this->withSession(array_merge($this->session, ['sales_mode' => 'return']));

        $this->post('/sales/add', ['item' => $invoice])->assertStatus(200);

        $this->assertCount(1, Services::session()->get('sales_cart'));
        $this->assertSame($saleId, Services::session()->get('return_original_sale_id'));
    }

    public function testPostAddPaymentRejectsNegativeAmountTendered(): void
    {
        $cashierId = $this->createCashierWithoutChangePriceGrant();
        $this->loginAs($cashierId);
        $itemId = $this->createTestItem();
        $this->seedCartLine(1, '1.00', $itemId);

        $forgedPaymentType = lang('Sales.giftcard') . ':AUDIT-100';

        $response = $this->post('/sales/addPayment', [
            'payment_type'    => $forgedPaymentType,
            'amount_tendered' => '-500',
        ]);

        $response->assertStatus(200);
        $response->assertSee(lang('Sales.must_enter_numeric'));

        // ... and the negative payment must NOT have been added to the cart.
        $session  = Services::session();
        $payments = $session->get('sales_payments');
        $this->assertArrayNotHasKey($forgedPaymentType, (array) $payments);
    }

    public function testPostAddPaymentRejectsMalformedAmountTendered(): void
    {
        $cashierId = $this->createCashierWithoutChangePriceGrant();
        $this->loginAs($cashierId);
        $itemId = $this->createTestItem();
        $this->seedCartLine(1, '1.00', $itemId);

        $response = $this->post('/sales/addPayment', [
            'payment_type'    => lang('Sales.cash'),
            'amount_tendered' => 'ABC123',
        ]);

        $response->assertStatus(200);
        $response->assertSee(lang('Sales.must_enter_numeric'));

        $session  = Services::session();
        $payments = $session->get('sales_payments');
        $this->assertArrayNotHasKey(lang('Sales.cash'), (array) $payments);
    }

    public function testCashierWithoutReportsSalesCannotUnsuspend(): void
    {
        $victimId = $this->createReportsSalesEmployee();
        $saleId = $this->createSuspendedSale($victimId);

        $cashierId = $this->createCashierEmployee();
        $this->loginAs($cashierId);

        $response = $this->post('/sales/unsuspend', [
            'suspended_sale_id' => $saleId,
        ]);

        $response->assertStatus(403);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);

        $session = Services::session();
        $this->assertNotEquals($saleId, $session->get('sale_id'));
    }

    public function testEmployeeWithReportsSalesCannotUnsuspendCompletedSale(): void
    {
        $victimId = $this->createReportsSalesEmployee();
        $saleId = $this->createSale($victimId);

        $supervisorId = $this->createReportsSalesEmployee();
        $this->loginAs($supervisorId);

        $this->post('/sales/unsuspend', [
            'suspended_sale_id' => $saleId,
        ]);

        $session = Services::session();
        $this->assertNotEquals($saleId, $session->get('sale_id'));
    }

    public function testEmployeeWithReportsSalesCanUnsuspendSale(): void
    {
        $ownerId = $this->createReportsSalesEmployee();
        $saleId = $this->createSuspendedSale($ownerId);

        $supervisorId = $this->createReportsSalesEmployee();
        $this->loginAs($supervisorId);

        $this->post('/sales/unsuspend', [
            'suspended_sale_id' => $saleId,
        ]);

        $session = Services::session();
        $this->assertEquals($saleId, $session->get('sale_id'));
    }

    protected function createGiftcard(float $value): int
    {
        $giftcardNumber = random_int(1000000, 9999999);

        Database::connect()->table('giftcards')->insert([
            'giftcard_number' => $giftcardNumber,
            'value'           => $value,
            'deleted'         => 0,
            'person_id'       => null,
        ]);

        return $giftcardNumber;
    }

    protected function getGiftcardValue(int $giftcardNumber): float
    {
        $row = Database::connect()->table('giftcards')
            ->where('giftcard_number', $giftcardNumber)
            ->get()
            ->getRow();

        return (float) $row->value;
    }

    protected function createCustomerWithRewardsPackage(int $points, int $packageId = 2): int
    {
        $db = Database::connect();

        $db->table('people')->insert([
            'first_name'   => 'Rewards',
            'last_name'    => 'Customer',
            'phone_number' => '555-0300',
            'email'        => 'rewards-' . uniqid() . '@test.com',
            'address_1'    => '',
            'address_2'    => '',
            'city'         => '',
            'state'        => '',
            'zip'          => '',
            'country'      => '',
            'comments'     => '',
        ]);
        $personId = (int) $db->insertID();

        $db->table('customers')->insert([
            'person_id'   => $personId,
            'employee_id' => 1,
            'package_id'  => $packageId,
            'points'      => $points,
        ]);

        return $personId;
    }

    public function testCashierCannotForgeGiftcardPaymentTypeWithNegativeAmount(): void
    {
        $cashierId = $this->createCashierEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $giftcardNumber = $this->createGiftcard(100.00);
        $this->loginAs($cashierId);
        $this->seedCartLine(1, '1.00', $itemId);

        $this->post('/sales/addPayment', [
            'payment_type'    => lang('Sales.giftcard') . ':' . $giftcardNumber,
            'amount_tendered' => '-500',
        ]);

        $payments = Services::session()->get('sales_payments');
        $this->assertEmpty($payments);
        $this->assertEqualsWithDelta(100.00, $this->getGiftcardValue($giftcardNumber), 0.001);
    }

    public function testCashierCanUseLegitimateGiftcardPayment(): void
    {
        $cashierId = $this->createCashierEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $giftcardNumber = $this->createGiftcard(100.00);
        $this->loginAs($cashierId);
        $this->seedCartLine(1, '1.00', $itemId);

        $this->post('/sales/addPayment', [
            'payment_type'    => lang('Sales.giftcard'),
            'amount_tendered' => (string) $giftcardNumber,
        ]);

        $payments = Services::session()->get('sales_payments');
        $this->assertNotEmpty($payments);
        $this->assertArrayHasKey(lang('Sales.giftcard') . ':' . $giftcardNumber, $payments);
    }

    public function testCashierCannotSubmitNegativeAmountForReferenceCodePayment(): void
    {
        $cashierId = $this->createCashierEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->loginAs($cashierId);
        $this->seedCartLine(1, '1.00', $itemId);

        $this->post('/sales/addPayment', [
            'payment_type'    => lang('Sales.debit'),
            'amount_tendered' => '-25',
            'reference_code'  => 'ABC123',
        ]);

        $payments = Services::session()->get('sales_payments');
        $this->assertEmpty($payments);
    }

    public function testCashierCanUseLegitimateReferenceCodePayment(): void
    {
        $cashierId = $this->createCashierEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->loginAs($cashierId);
        $this->seedCartLine(1, '1.00', $itemId);

        $this->post('/sales/addPayment', [
            'payment_type'    => lang('Sales.debit'),
            'amount_tendered' => '25.00',
            'reference_code'  => 'ABC123',
        ]);

        $payments = Services::session()->get('sales_payments');
        $this->assertNotEmpty($payments);
        $this->assertArrayHasKey(lang('Sales.debit'), $payments);
        $this->assertSame('ABC123', $payments[lang('Sales.debit')]['reference_code']);
    }

    public function testCashierCannotSubmitNegativeAmountForCashPayment(): void
    {
        $cashierId = $this->createCashierEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->loginAs($cashierId);
        $this->seedCartLine(1, '1.00', $itemId);

        $this->post('/sales/addPayment', [
            'payment_type'    => lang('Sales.cash'),
            'amount_tendered' => '-10',
        ]);

        $payments = Services::session()->get('sales_payments');
        $this->assertEmpty($payments);
    }

    public function testCashierCanUseLegitimateCashPayment(): void
    {
        $cashierId = $this->createCashierEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->loginAs($cashierId);
        $this->seedCartLine(1, '1.00', $itemId);

        $this->post('/sales/addPayment', [
            'payment_type'    => lang('Sales.cash'),
            'amount_tendered' => '10.00',
        ]);

        $payments = Services::session()->get('sales_payments');
        $this->assertNotEmpty($payments);
        $this->assertArrayHasKey(lang('Sales.cash'), $payments);
    }

    public function testPostAddPaymentRejectsRewardsWhenAmountDueIsZeroOrNegative(): void
    {
        $cashierId = $this->createCashierEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $customerId = $this->createCustomerWithRewardsPackage(100);
        $this->loginAs($cashierId);
        $this->withSession(array_merge($this->session, ['sales_customer' => $customerId]));
        $this->seedCartLine(1, '20.00', $itemId);

        $this->post('/sales/addPayment', [
            'payment_type'    => lang('Sales.cash'),
            'amount_tendered' => '1020.00',
        ]);

        $this->withSession(array_merge($this->session, [
            'sales_payments' => Services::session()->get('sales_payments'),
        ]));

        $response = $this->post('/sales/addPayment', [
            'payment_type'    => lang('Sales.rewards'),
            'amount_tendered' => '1',
        ]);

        $response->assertStatus(200);
        $response->assertSee(lang('Sales.rewards_no_amount_due'));

        $payments = Services::session()->get('sales_payments');
        $this->assertArrayNotHasKey(lang('Sales.rewards'), (array) $payments);
    }

    public function testPostAddPayment_RejectsRepeatedSubmission(): void
    {
        $cashierId = $this->createCashierEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);

        foreach (['cash', 'debit'] as $paymentMethod) {
            $this->loginAs($cashierId);
            $this->seedCartLine(1, '100.00', $itemId);
            $paymentType = lang('Sales.' . $paymentMethod, [], 'en');
            $paymentData = [
                'payment_type' => $paymentType,
                'amount_tendered' => '10.00',
                'reference_code' => 'ABC123',
                'payment_submission_id' => 'repeated-' . $paymentMethod,
            ];

            $this->post('/sales/addPayment', $paymentData)->assertStatus(200);
            $payments = Services::session()->get('sales_payments');
            $this->assertEquals(10, $payments[$paymentType]['payment_amount']);
            $this->withSession();

            $this->post('/sales/addPayment', $paymentData)->assertStatus(200);

            $payments = Services::session()->get('sales_payments');
            $this->assertEquals(10, $payments[$paymentType]['payment_amount']);
        }
    }

    public function testPostAddPayment_AcceptsIdenticalPaymentFromNewForm(): void
    {
        $cashierId = $this->createCashierEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->loginAs($cashierId);
        $this->seedCartLine(1, '10.00', $itemId);
        $paymentType = lang('Sales.cash', [], 'en');
        $paymentData = [
            'payment_type' => $paymentType,
            'amount_tendered' => '10.00',
            'payment_submission_id' => 'first-form',
        ];

        $response = $this->post('/sales/addPayment', $paymentData);

        $response->assertStatus(200);
        $payments = Services::session()->get('sales_payments');
        $this->assertEquals(10, $payments[$paymentType]['payment_amount']);
        $this->assertSame(1, preg_match('/name="payment_submission_id" value="([a-f0-9]{32})"/', $response->getBody(), $matches));
        $this->assertNotSame($paymentData['payment_submission_id'], $matches[1]);
        $paymentData['payment_submission_id'] = $matches[1];
        $this->withSession();

        $this->post('/sales/addPayment', $paymentData)->assertStatus(200);

        $payments = Services::session()->get('sales_payments');
        $this->assertEquals(20, $payments[$paymentType]['payment_amount']);
    }

    public function testPostAddPayment_AcceptsCorrectedPaymentAfterValidationError(): void
    {
        $cashierId = $this->createCashierEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->loginAs($cashierId);
        $this->seedCartLine(1, '100.00', $itemId);
        $paymentType = lang('Sales.cash', [], 'en');
        $paymentData = [
            'payment_type' => $paymentType,
            'amount_tendered' => 'invalid',
            'payment_submission_id' => 'corrected-form',
        ];

        $response = $this->post('/sales/addPayment', $paymentData);

        $response->assertStatus(200);
        $response->assertSee(lang('Sales.must_enter_numeric', [], 'en'));
        $this->assertEmpty(Services::session()->get('sales_payments'));
        $this->withSession();
        $paymentData['amount_tendered'] = '10.00';

        $this->post('/sales/addPayment', $paymentData)->assertStatus(200);

        $payments = Services::session()->get('sales_payments');
        $this->assertEquals(10, $payments[$paymentType]['payment_amount']);
    }

    public function testPostAddPayment_RejectsOlderRepeatedSubmission(): void
    {
        $cashierId = $this->createCashierEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->loginAs($cashierId);
        $this->seedCartLine(1, '100.00', $itemId);
        $paymentType = lang('Sales.cash', [], 'en');
        $paymentData = [
            'payment_type' => $paymentType,
            'amount_tendered' => '10.00',
        ];

        foreach (['form-a', 'form-b', 'form-a'] as $index => $submissionId) {
            $paymentData['payment_submission_id'] = $submissionId;
            $this->post('/sales/addPayment', $paymentData)->assertStatus(200);

            $payments = Services::session()->get('sales_payments');
            $this->assertEquals($index === 0 ? 10 : 20, $payments[$paymentType]['payment_amount']);
            $this->withSession();
        }
    }

    public function testPostAddPayment_LimitsRememberedSubmissions(): void
    {
        $cashierId = $this->createCashierEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->loginAs($cashierId);
        $this->seedCartLine(1, '1000.00', $itemId);
        $paymentType = lang('Sales.cash', [], 'en');
        $submissionIds = [];

        for ($index = 1; $index <= 21; $index++) {
            $submissionId = 'form-' . $index;
            $submissionIds[] = $submissionId;
            $this->post('/sales/addPayment', [
                'payment_type' => $paymentType,
                'amount_tendered' => '10.00',
                'payment_submission_id' => $submissionId,
            ])->assertStatus(200);

            $payments = Services::session()->get('sales_payments');
            $this->assertEquals($index * 10, $payments[$paymentType]['payment_amount']);
            $this->withSession();
        }

        $this->assertSame(array_slice($submissionIds, -20), Services::session()->get('payment_submission_ids'));
    }

    public function testPostCompleteRejectsSaleWithInsufficientPayments(): void
    {
        $cashierId = $this->createCashierEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->loginAs($cashierId);
        $this->seedCartLine(1, '100.00', $itemId);
        $this->withSession(array_merge($this->session, ['sale_id' => NEW_ENTRY]));

        $salesCountBefore = Database::connect()->table('sales')->countAllResults();

        $this->post('/sales/complete');

        $salesCountAfter = Database::connect()->table('sales')->countAllResults();
        $this->assertSame($salesCountBefore, $salesCountAfter);
    }

    public function testPostComplete_RejectsGiftcardCreditExceedingReturnTotal(): void
    {
        $cashierId = $this->createCashierEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $giftcardNumber = $this->createGiftcard(100.00);
        $this->loginAs($cashierId);
        $this->seedCartLine(1, '100.00', $itemId);
        $cart = $this->session['sales_cart'];
        $cart[1]['quantity'] = '-1';
        $cart[1]['total'] = '-100.00';
        $cart[1]['discounted_total'] = '-100.00';
        $this->withSession(array_merge($this->session, [
            'sale_id' => NEW_ENTRY,
            'sales_mode' => 'return',
            'sales_cart' => $cart,
        ]));

        $this->post('/sales/addPayment', [
            'payment_type' => lang('Sales.cash', [], 'en'),
            'amount_tendered' => '100',
        ])->assertStatus(200);
        $this->withSession();

        $this->post('/sales/addPayment', [
            'payment_type' => lang('Sales.giftcard', [], 'en'),
            'amount_tendered' => (string) $giftcardNumber,
        ])->assertStatus(200);

        $payments = Services::session()->get('sales_payments');
        $giftcardPaymentType = lang('Sales.giftcard', [], 'en') . ':' . $giftcardNumber;
        $this->assertArrayHasKey($giftcardPaymentType, $payments);
        $this->assertEquals(-200, $payments[$giftcardPaymentType]['payment_amount']);
        $this->withSession();

        $salesCountBefore = Database::connect()->table('sales')->countAllResults();

        $response = $this->post('/sales/complete');

        $response->assertStatus(200);
        $salesCountAfter = Database::connect()->table('sales')->countAllResults();
        $this->assertSame($salesCountBefore, $salesCountAfter);
        $this->assertEqualsWithDelta(100.00, $this->getGiftcardValue($giftcardNumber), 0.001);
    }

    public function testPostComplete_RejectsFractionalGiftcardCreditExceedingReturnTotal(): void
    {
        $cashierId = $this->createCashierEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $giftcardNumber = $this->createGiftcard(100.00);
        $this->loginAs($cashierId);
        $this->seedCartLine(1, '100.00', $itemId);
        $cart = $this->session['sales_cart'];
        $cart[1]['quantity'] = '-1';
        $cart[1]['total'] = '-100.00';
        $cart[1]['discounted_total'] = '-100.00';
        $this->withSession(array_merge($this->session, [
            'sale_id' => NEW_ENTRY,
            'sales_mode' => 'return',
            'sales_cart' => $cart,
        ]));

        $this->post('/sales/addPayment', [
            'payment_type' => lang('Sales.cash', [], 'en'),
            'amount_tendered' => '0.99',
        ])->assertStatus(200);
        $this->withSession();

        $this->post('/sales/addPayment', [
            'payment_type' => lang('Sales.giftcard', [], 'en'),
            'amount_tendered' => (string) $giftcardNumber,
        ])->assertStatus(200);

        $payments = Services::session()->get('sales_payments');
        $giftcardPaymentType = lang('Sales.giftcard', [], 'en') . ':' . $giftcardNumber;
        $this->assertArrayHasKey($giftcardPaymentType, $payments);
        $this->assertEqualsWithDelta(-100.99, $payments[$giftcardPaymentType]['payment_amount'], 0.001);
        $this->withSession();

        $salesCountBefore = Database::connect()->table('sales')->countAllResults();

        $response = $this->post('/sales/complete');

        $response->assertStatus(200);
        $salesCountAfter = Database::connect()->table('sales')->countAllResults();
        $this->assertSame($salesCountBefore, $salesCountAfter);
        $this->assertEqualsWithDelta(100.00, $this->getGiftcardValue($giftcardNumber), 0.001);
    }

    public function testPostComplete_AllowsGiftcardCreditWithinReturnTotal(): void
    {
        $cashierId = $this->createCashierEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $giftcardNumber = $this->createGiftcard(100.00);
        $this->loginAs($cashierId);
        $this->seedCartLine(1, '100.00', $itemId);
        $cart = $this->session['sales_cart'];
        $cart[1]['quantity'] = '-1';
        $cart[1]['total'] = '-100.00';
        $cart[1]['discounted_total'] = '-100.00';
        $this->withSession(array_merge($this->session, [
            'sale_id' => NEW_ENTRY,
            'sales_mode' => 'return',
            'sales_cart' => $cart,
        ]));

        $this->post('/sales/addPayment', [
            'payment_type' => lang('Sales.giftcard', [], 'en'),
            'amount_tendered' => (string) $giftcardNumber,
        ])->assertStatus(200);

        $payments = Services::session()->get('sales_payments');
        $giftcardPaymentType = lang('Sales.giftcard', [], 'en') . ':' . $giftcardNumber;
        $this->assertArrayHasKey($giftcardPaymentType, $payments);
        $this->assertEquals(-100, $payments[$giftcardPaymentType]['payment_amount']);
        $this->withSession();

        $salesCountBefore = Database::connect()->table('sales')->countAllResults();

        $response = $this->post('/sales/complete');

        $response->assertStatus(200);
        $salesCountAfter = Database::connect()->table('sales')->countAllResults();
        $this->assertSame($salesCountBefore + 1, $salesCountAfter);
        $this->assertEqualsWithDelta(200.00, $this->getGiftcardValue($giftcardNumber), 0.001);
    }

    public function testPostComplete_RejectsFractionalGiftcardCreditWithZeroCurrencyDecimals(): void
    {
        $config = config(OSPOS::class);
        $originalDecimals = $config->settings['currency_decimals'];
        $config->settings['currency_decimals'] = 0;

        try {
            $cashierId = $this->createCashierEmployee();
            $itemId = $this->createTestItem(HAS_NO_STOCK);
            $giftcardNumber = $this->createGiftcard(100.00);
            $this->loginAs($cashierId);
            $this->seedCartLine(1, '100.00', $itemId);
            $cart = $this->session['sales_cart'];
            $cart[1]['quantity'] = '-1';
            $cart[1]['total'] = '-100.00';
            $cart[1]['discounted_total'] = '-100.00';
            $this->withSession(array_merge($this->session, [
                'sale_id' => NEW_ENTRY,
                'sales_mode' => 'return',
                'sales_cart' => $cart,
            ]));

            $this->post('/sales/addPayment', [
                'payment_type' => lang('Sales.cash', [], 'en'),
                'amount_tendered' => '0.99',
            ])->assertStatus(200);
            $this->withSession();

            $this->post('/sales/addPayment', [
                'payment_type' => lang('Sales.giftcard', [], 'en'),
                'amount_tendered' => (string) $giftcardNumber,
            ])->assertStatus(200);

            $payments = Services::session()->get('sales_payments');
            $giftcardPaymentType = lang('Sales.giftcard', [], 'en') . ':' . $giftcardNumber;
            $this->assertArrayHasKey($giftcardPaymentType, $payments);
            $this->assertEqualsWithDelta(-100.99, $payments[$giftcardPaymentType]['payment_amount'], 0.001);
            $this->withSession();

            $salesCountBefore = Database::connect()->table('sales')->countAllResults();

            $response = $this->post('/sales/complete');

            $response->assertStatus(200);
            $salesCountAfter = Database::connect()->table('sales')->countAllResults();
            $this->assertSame($salesCountBefore, $salesCountAfter);
            $this->assertEqualsWithDelta(100.00, $this->getGiftcardValue($giftcardNumber), 0.001);
        } finally {
            $config->settings['currency_decimals'] = $originalDecimals;
        }
    }

    public function testPostComplete_RejectsSubunitGiftcardCreditWithZeroCurrencyDecimals(): void
    {
        $config = config(OSPOS::class);
        $originalDecimals = $config->settings['currency_decimals'];
        $config->settings['currency_decimals'] = 0;

        try {
            $cashierId = $this->createCashierEmployee();
            $itemId = $this->createTestItem(HAS_NO_STOCK);
            $firstGiftcardNumber = $this->createGiftcard(100.00);
            $secondGiftcardNumber = $this->createGiftcard(100.00);
            $this->loginAs($cashierId);
            $this->seedCartLine(1, '100.00', $itemId);
            $cart = $this->session['sales_cart'];
            $cart[1]['quantity'] = '-1';
            $cart[1]['total'] = '-100.00';
            $cart[1]['discounted_total'] = '-100.00';
            $this->withSession(array_merge($this->session, [
                'sale_id' => NEW_ENTRY,
                'sales_mode' => 'return',
                'sales_cart' => $cart,
            ]));

            $this->post('/sales/addPayment', [
                'payment_type' => lang('Sales.giftcard', [], 'en'),
                'amount_tendered' => (string) $firstGiftcardNumber,
            ])->assertStatus(200);
            $this->withSession();

            $this->post('/sales/addPayment', [
                'payment_type' => lang('Sales.cash', [], 'en'),
                'amount_tendered' => '0.50',
            ])->assertStatus(200);
            $this->withSession();

            $this->post('/sales/addPayment', [
                'payment_type' => lang('Sales.giftcard', [], 'en'),
                'amount_tendered' => (string) $secondGiftcardNumber,
            ])->assertStatus(200);

            $payments = Services::session()->get('sales_payments');
            $firstGiftcardPaymentType = lang('Sales.giftcard', [], 'en') . ':' . $firstGiftcardNumber;
            $secondGiftcardPaymentType = lang('Sales.giftcard', [], 'en') . ':' . $secondGiftcardNumber;
            $this->assertArrayHasKey($firstGiftcardPaymentType, $payments);
            $this->assertArrayHasKey($secondGiftcardPaymentType, $payments);
            $this->assertEquals(-100, $payments[$firstGiftcardPaymentType]['payment_amount']);
            $this->assertEqualsWithDelta(-0.50, $payments[$secondGiftcardPaymentType]['payment_amount'], 0.001);
            $this->withSession();

            $salesCountBefore = Database::connect()->table('sales')->countAllResults();

            $response = $this->post('/sales/complete');

            $response->assertStatus(200);
            $salesCountAfter = Database::connect()->table('sales')->countAllResults();
            $this->assertSame($salesCountBefore, $salesCountAfter);
            $this->assertEqualsWithDelta(100.00, $this->getGiftcardValue($firstGiftcardNumber), 0.001);
            $this->assertEqualsWithDelta(100.00, $this->getGiftcardValue($secondGiftcardNumber), 0.001);
        } finally {
            $config->settings['currency_decimals'] = $originalDecimals;
        }
    }

    public function testPostComplete_AcceptsExactGiftcardCreditWithZeroCurrencyDecimals(): void
    {
        $config = config(OSPOS::class);
        $originalDecimals = $config->settings['currency_decimals'];
        $config->settings['currency_decimals'] = 0;

        try {
            $cashierId = $this->createCashierEmployee();
            $itemId = $this->createTestItem(HAS_NO_STOCK);
            $giftcardNumber = $this->createGiftcard(100.00);
            $this->loginAs($cashierId);
            $this->seedCartLine(1, '100.00', $itemId);
            $cart = $this->session['sales_cart'];
            $cart[1]['quantity'] = '-1';
            $cart[1]['total'] = '-100.00';
            $cart[1]['discounted_total'] = '-100.00';
            $this->withSession(array_merge($this->session, [
                'sale_id' => NEW_ENTRY,
                'sales_mode' => 'return',
                'sales_cart' => $cart,
            ]));

            $this->post('/sales/addPayment', [
                'payment_type' => lang('Sales.giftcard', [], 'en'),
                'amount_tendered' => (string) $giftcardNumber,
            ])->assertStatus(200);

            $payments = Services::session()->get('sales_payments');
            $giftcardPaymentType = lang('Sales.giftcard', [], 'en') . ':' . $giftcardNumber;
            $this->assertArrayHasKey($giftcardPaymentType, $payments);
            $this->assertEquals(-100, $payments[$giftcardPaymentType]['payment_amount']);
            $this->withSession();

            $salesCountBefore = Database::connect()->table('sales')->countAllResults();

            $response = $this->post('/sales/complete');

            $response->assertStatus(200);
            $salesCountAfter = Database::connect()->table('sales')->countAllResults();
            $this->assertSame($salesCountBefore + 1, $salesCountAfter);
            $this->assertEqualsWithDelta(200.00, $this->getGiftcardValue($giftcardNumber), 0.001);
        } finally {
            $config->settings['currency_decimals'] = $originalDecimals;
        }
    }

    public function testPostCompleteAllowsZeroPaymentQuoteCompletion(): void
    {
        $cashierId = $this->createCashierEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->loginAs($cashierId);
        $this->seedCartLine(1, '100.00', $itemId);
        $this->withSession(array_merge($this->session, ['sale_id' => NEW_ENTRY, 'sales_mode' => 'sale_quote']));

        $salesCountBefore = Database::connect()->table('sales')->countAllResults();

        $response = $this->post('/sales/complete');

        $salesCountAfter = Database::connect()->table('sales')->countAllResults();
        $this->assertSame($salesCountBefore + 1, $salesCountAfter);
        $response->assertDontSee(lang('Sales.amount_due_not_covered'));
    }

    public function testPostCompleteAllowsZeroPaymentInvoiceCompletion(): void
    {
        $cashierId = $this->createCashierEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->loginAs($cashierId);
        $this->seedCartLine(1, '100.00', $itemId);
        $this->withSession(array_merge($this->session, ['sale_id' => NEW_ENTRY, 'sales_mode' => 'sale_invoice']));

        $salesCountBefore = Database::connect()->table('sales')->countAllResults();

        $response = $this->post('/sales/complete');

        $salesCountAfter = Database::connect()->table('sales')->countAllResults();
        $this->assertSame($salesCountBefore + 1, $salesCountAfter);
        $response->assertDontSee(lang('Sales.amount_due_not_covered'));
    }

    public function testRegisterEscapesMaliciousTaxName(): void
    {
        $cashierId = $this->createCashierEmployee();
        $itemId = $this->createTestItem();

        Database::connect()->table('items_taxes')->insert([
            'item_id' => $itemId,
            'name'    => '<svg onload=alert(1)>',
            'percent' => 5,
        ]);

        $this->loginAs($cashierId);
        $this->seedCartLine(1, '5.00', $itemId);

        $response = $this->get('/sales');

        $response->assertStatus(200);
        $body = $response->getBody();
        $this->assertStringNotContainsString('<svg onload', $body);
        $this->assertStringContainsString('&lt;svg', $body);
    }

    public function testGetIndex_ShowsItemTotalAndPercentDiscountInSummary(): void
    {
        $this->loginAs($this->createCashierEmployee());
        $this->seedCartLine(1, '10.00', $this->createTestItem(), PERCENT, '25', '2');

        $summary = $this->registerSummary();

        $this->assertSame(to_currency('20'), $summary[lang('Sales.item_total')]);
        $this->assertSame(to_currency('-5'), $summary[lang('Sales.customer_discount')]);
        $this->assertSame(to_currency('15'), $summary[lang('Sales.sub_total')]);
        $this->assertSame(to_currency('15'), $summary[lang('Sales.total')]);
    }

    public function testGetIndex_MultipliesFixedDiscountByQuantityInSummary(): void
    {
        $this->loginAs($this->createCashierEmployee());
        $this->seedCartLine(1, '10.00', $this->createTestItem(), FIXED, '1.50', '3');

        $summary = $this->registerSummary();

        $this->assertSame(to_currency('30'), $summary[lang('Sales.item_total')]);
        $this->assertSame(to_currency('-4.5'), $summary[lang('Sales.customer_discount')]);
        $this->assertSame(to_currency('25.5'), $summary[lang('Sales.total')]);
    }

    public function testGetIndex_ShowsDiscountInSummaryForReturns(): void
    {
        $this->loginAs($this->createCashierEmployee());
        $this->seedCartLine(1, '10.00', $this->createTestItem(), PERCENT, '25', '-2');
        $this->withSession(array_merge($this->session, ['sales_mode' => 'return']));

        $summary = $this->registerSummary();

        $this->assertSame(to_currency('-20'), $summary[lang('Sales.item_total')]);
        $this->assertSame(to_currency('5'), $summary[lang('Sales.customer_discount')]);
        $this->assertSame(to_currency('-15'), $summary[lang('Sales.total')]);
    }

    public function testGetIndex_HidesItemTotalAndDiscountWithoutDiscount(): void
    {
        $this->loginAs($this->createCashierEmployee());
        $this->seedCartLine(1, '10.00', $this->createTestItem());

        $summary = $this->registerSummary();

        $this->assertArrayNotHasKey(lang('Sales.item_total'), $summary);
        $this->assertArrayNotHasKey(lang('Sales.customer_discount'), $summary);
        $this->assertSame(to_currency('10'), $summary[lang('Sales.total')]);
    }

    /**
     * @return array<string, string>
     */
    private function registerSummary(): array
    {
        $response = $this->get('/sales');
        $response->assertStatus(200);

        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">' . $response->getBody());

        $summary = [];
        foreach ((new DOMXPath($document))->query('//table[@id="sale_totals"]//tr') as $row) {
            $cells = $row->getElementsByTagName('th');
            $summary[trim($cells->item(0)->textContent)] = trim($cells->item(1)->textContent);
        }

        return $summary;
    }

    public function testPostUnsuspendRejectsNonSuspendedSaleWithoutClearingActiveCart(): void
    {
        $employeeId = $this->createReportsSalesEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $notSuspendedSaleId = $this->createSale($employeeId);
        $this->loginAs($employeeId);
        $this->seedCartLine(1, '1.00', $itemId);
        $this->withSession(array_merge($this->session, ['sale_id' => NEW_ENTRY]));

        $this->post('/sales/unsuspend', [
            'suspended_sale_id' => (string) $notSuspendedSaleId,
        ]);

        $cart = Services::session()->get('sales_cart');
        $this->assertNotEmpty($cart);
        $this->assertArrayHasKey(1, $cart);
        $this->assertSame($itemId, $cart[1]['item_id']);
        $this->assertSame(NEW_ENTRY, Services::session()->get('sale_id'));
    }

    public function testPostUnsuspendReplacesCartForValidSuspendedSale(): void
    {
        $employeeId = $this->createReportsSalesEmployee();
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $suspendedSaleId = $this->createSuspendedSale($employeeId);
        $this->loginAs($employeeId);
        $this->seedCartLine(1, '1.00', $itemId);

        $this->post('/sales/unsuspend', [
            'suspended_sale_id' => (string) $suspendedSaleId,
        ]);

        $this->assertSame($suspendedSaleId, Services::session()->get('sale_id'));
        $cart = Services::session()->get('sales_cart');
        $this->assertNotEmpty($cart);
        $this->assertNotSame($itemId, array_values($cart)[0]['item_id']);
    }

    public function testPostChangeItemNameRejectsCashierWithoutItemsGrant(): void
    {
        $salesId = $this->createEmployee(
            first_name: 'SellerChc7', last_name: 'User',
            email: 'sellerchc7.' . uniqid() . '@test.com',
            username: 'sellerchc7_' . uniqid(),
            grants: [
                ['permission_id' => 'sales', 'menu_group' => 'home'],
                ['permission_id' => 'sales_stock', 'menu_group' => 'home'],
            ],
        );
        $db = Database::connect();
        $db->table('items')->insert([
            'name' => 'TestItemChc7', 'category' => 'Test', 'description' => 'Orig',
            'cost_price' => 1, 'unit_price' => 1, 'item_number' => 'STAND-CHC7',
        ]);
        $itemId = (int) $db->insertID();

        $this->loginAs($salesId);
        $response = $this->post('/sales/changeItemName', [
            'item_id' => $itemId,
            'item_name' => 'RENAMED BY CASHIER',
        ]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);

        // Verify master name was not changed
        $itemAfter = $db->table('items')->where('item_id', $itemId)->get()->getRowArray();
        $this->assertArrayHasKey('name', $itemAfter, 'Existing keys are: ' . implode(', ', array_keys($itemAfter)));
        $this->assertSame('TestItemChc7', $itemAfter['name']);
    }

    public function testPostChangeItemNameAcceptsEmployeeWithItemsGrant(): void
    {
        $salesId = $this->createEmployee(
            first_name: 'SellerChc7b', last_name: 'User',
            email: 'sellerchc7b.' . uniqid() . '@test.com',
            username: 'sellerchc7b_' . uniqid(),
            grants: [
                ['permission_id' => 'sales', 'menu_group' => 'home'],
                ['permission_id' => 'sales_stock', 'menu_group' => 'home'],
                ['permission_id' => 'items', 'menu_group' => 'home'],
            ],
        );
        $db = Database::connect();
        $db->table('items')->insert([
            'name' => 'TestItemChc7b', 'category' => 'Test', 'description' => 'Orig',
            'cost_price' => 1, 'unit_price' => 1, 'item_number' => 'STAND-CHC7B',
        ]);
        $itemId = (int) $db->insertID();

        $this->loginAs($salesId);
        $response = $this->post('/sales/changeItemName', [
            'item_id' => $itemId,
            'item_name' => 'RENAMED BY AUTHORIZED USER',
        ]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);

        $itemAfter = $db->table('items')->where('item_id', $itemId)->get()->getRowArray();
        $this->assertArrayHasKey('name', $itemAfter, 'Existing keys are: ' . implode(', ', array_keys($itemAfter)));
        $this->assertSame('RENAMED BY AUTHORIZED USER', $itemAfter['name']);
    }

    public function testPostChangeItemNumberRejectsCashierWithoutItemsGrant(): void
    {
        $salesId = $this->createEmployee(
            first_name: 'SellerChc7c', last_name: 'User',
            email: 'sellerchc7c.' . uniqid() . '@test.com',
            username: 'sellerchc7c_' . uniqid(),
            grants: [
                ['permission_id' => 'sales', 'menu_group' => 'home'],
                ['permission_id' => 'sales_stock', 'menu_group' => 'home'],
            ],
        );
        $db = Database::connect();
        $db->table('items')->insert([
            'name' => 'TestItemChc7c', 'category' => 'Test', 'description' => 'Orig',
            'cost_price' => 1, 'unit_price' => 1, 'item_number' => 'STAND-CHC7C',
        ]);
        $itemId = (int) $db->insertID();

        $this->loginAs($salesId);
        $response = $this->post('/sales/changeItemNumber', [
            'item_id' => $itemId,
            'item_number' => 'CHANGED-BARCODE',
        ]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);

        $itemAfter = $db->table('items')->where('item_id', $itemId)->get()->getRowArray();
        $this->assertArrayHasKey('item_number', $itemAfter, 'Existing keys are: ' . implode(', ', array_keys($itemAfter)));
        $this->assertSame('STAND-CHC7C', $itemAfter['item_number']);
    }

    public function testPostChangeItemDescriptionRejectsCashierWithoutItemsGrant(): void
    {
        $salesId = $this->createEmployee(
            first_name: 'SellerChc7d', last_name: 'User',
            email: 'sellerchc7d.' . uniqid() . '@test.com',
            username: 'sellerchc7d_' . uniqid(),
            grants: [
                ['permission_id' => 'sales', 'menu_group' => 'home'],
                ['permission_id' => 'sales_stock', 'menu_group' => 'home'],
            ],
        );
        $db = Database::connect();
        $db->table('items')->insert([
            'name' => 'TestItemChc7d', 'category' => 'Test', 'description' => 'Orig desc',
            'cost_price' => 1, 'unit_price' => 1, 'item_number' => 'STAND-CHC7D',
        ]);
        $itemId = (int) $db->insertID();

        $this->loginAs($salesId);
        $response = $this->post('/sales/changeItemDescription', [
            'item_id' => $itemId,
            'item_description' => 'Tampered description',
        ]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);

        $itemAfter = $db->table('items')->where('item_id', $itemId)->get()->getRowArray();
        $this->assertArrayHasKey('description', $itemAfter, 'Existing keys are: ' . implode(', ', array_keys($itemAfter)));
        $this->assertSame('Orig desc', $itemAfter['description']);
    }

    public function testPostSave_RejectsEmployeeIdChangeWithoutEmployeesGrant(): void
    {
        $cashierId = $this->createEmployee(
            first_name: 'CashierXjg7', last_name: 'User',
            email: 'cashierxjg7.' . uniqid() . '@test.com',
            username: 'cashierxjg7_' . uniqid(),
            grants: [
                ['permission_id' => 'sales', 'menu_group' => 'home'],
                ['permission_id' => 'sales_stock', 'menu_group' => 'home'],
            ],
        );
        $saleId = $this->createSale($cashierId);
        $db = Database::connect();
        $db->table('sales_payments')->insert([
            'sale_id' => $saleId, 'payment_type' => lang('Sales.cash'),
            'payment_amount' => 10.00, 'cash_refund' => 0, 'cash_adjustment' => 0,
            'employee_id' => $cashierId,
        ]);
        $paymentId = (int) $db->insertID();

        $reportId = $this->createEmployee(
            first_name: 'Reporter', last_name: 'User',
            email: 'reporterxjg7.' . uniqid() . '@test.com',
            username: 'reporterxjg7_' . uniqid(),
            grants: [
                ['permission_id' => 'sales', 'menu_group' => 'home'],
                ['permission_id' => 'sales_stock', 'menu_group' => 'home'],
                ['permission_id' => 'reports_sales', 'menu_group' => 'home'],
            ],
        );
        $this->loginAs($reportId);

        $sale = $db->table('sales')->where('sale_id', $saleId)->get()->getRowArray();
        $date = date('m/d/Y H:i:s', strtotime($sale['sale_time']));

        $response = $this->post("/sales/save/{$saleId}", [
            'date' => $date, 'employee_id' => (string) $reportId,
            'number_of_payments' => '1',
            'payment_id_0' => (string) $paymentId,
            'payment_type_0' => lang('Sales.cash'),
            'payment_amount_0' => '1.00',
            'refund_amount_0' => '0.00',
        ]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);

        $saleAfter = $db->table('sales')->where('sale_id', $saleId)->get()->getRowArray();
        $this->assertSame($cashierId, (int) $saleAfter['employee_id']);

        $paymentAfter = $db->table('sales_payments')->where('payment_id', $paymentId)->get()->getRowArray();
        $this->assertArrayHasKey('payment_amount', $paymentAfter, 'Existing keys are: ' . implode(', ', array_keys($paymentAfter)));
        $this->assertSame('10.00', $paymentAfter['payment_amount']);
    }

    public function testPostSave_AcceptsEmployeeIdChangeWithEmployeesGrant(): void
    {
        $cashierId = $this->createEmployee(
            first_name: 'CashierXjg7b', last_name: 'User',
            email: 'cashierxjg7b.' . uniqid() . '@test.com',
            username: 'cashierxjg7b_' . uniqid(),
            grants: [
                ['permission_id' => 'sales', 'menu_group' => 'home'],
                ['permission_id' => 'sales_stock', 'menu_group' => 'home'],
            ],
        );
        $saleId = $this->createSale($cashierId);
        $db = Database::connect();
        $db->table('sales_payments')->insert([
            'sale_id' => $saleId, 'payment_type' => lang('Sales.cash'),
            'payment_amount' => 10.00, 'cash_refund' => 0, 'cash_adjustment' => 0,
            'employee_id' => $cashierId,
        ]);
        $paymentId = (int) $db->insertID();

        $managerId = $this->createEmployee(
            first_name: 'Manager', last_name: 'User',
            email: 'managerxjg7.' . uniqid() . '@test.com',
            username: 'managerxjg7_' . uniqid(),
            grants: [
                ['permission_id' => 'sales', 'menu_group' => 'home'],
                ['permission_id' => 'sales_stock', 'menu_group' => 'home'],
                ['permission_id' => 'reports_sales', 'menu_group' => 'home'],
                ['permission_id' => 'employees', 'menu_group' => 'home'],
            ],
        );
        $this->loginAs($managerId);

        $sale = $db->table('sales')->where('sale_id', $saleId)->get()->getRowArray();
        $date = date('m/d/Y H:i:s', strtotime($sale['sale_time']));

        $response = $this->post("/sales/save/{$saleId}", [
            'date' => $date, 'employee_id' => (string) $managerId,
            'number_of_payments' => '1',
            'payment_id_0' => (string) $paymentId,
            'payment_type_0' => lang('Sales.cash'),
            'payment_amount_0' => '10.00',
            'refund_amount_0' => '0.00',
        ]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);

        $saleAfter = $db->table('sales')->where('sale_id', $saleId)->get()->getRowArray();
        $this->assertSame($managerId, (int) $saleAfter['employee_id']);
    }

    public function testPostSave_AcceptsNonCashRefundTypeAndKeepsStoredPaymentAndCashRefund(): void
    {
        $managerId = $this->createEmployee(
            first_name: 'ManagerRefund', last_name: 'User',
            email: 'managerrefund.' . uniqid() . '@test.com',
            username: 'managerrefund_' . uniqid(),
            grants: [
                ['permission_id' => 'sales', 'menu_group' => 'home'],
                ['permission_id' => 'sales_stock', 'menu_group' => 'home'],
                ['permission_id' => 'reports_sales', 'menu_group' => 'home'],
                ['permission_id' => 'employees', 'menu_group' => 'home'],
            ],
        );
        $saleId = $this->createSale($managerId);
        $db = Database::connect();
        $db->table('sales_payments')->insert([
            'sale_id' => $saleId, 'payment_type' => lang('Sales.cash'),
            'payment_amount' => 100.00, 'cash_refund' => 20.00, 'cash_adjustment' => 0,
            'employee_id' => $managerId,
        ]);
        $paymentId = (int) $db->insertID();

        $this->loginAs($managerId);

        $sale = $db->table('sales')->where('sale_id', $saleId)->get()->getRowArray();
        $date = date('m/d/Y H:i:s', strtotime($sale['sale_time']));

        $response = $this->post("/sales/save/{$saleId}", [
            'date' => $date, 'employee_id' => (string) $managerId,
            'number_of_payments' => '1',
            'payment_id_0' => (string) $paymentId,
            'payment_type_0' => lang('Sales.cash'),
            'payment_amount_0' => '100.00',
            'refund_type_0' => lang('Sales.check'),
            'refund_amount_0' => '20.00',
        ]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);

        $paymentAfter = $db->table('sales_payments')->where('payment_id', $paymentId)->get()->getRowArray();
        $this->assertEqualsWithDelta(100.00, (float) $paymentAfter['payment_amount'], 0.001);
        $this->assertEqualsWithDelta(20.00, (float) $paymentAfter['cash_refund'], 0.001);
        $this->assertArrayHasKey('payment_type', $paymentAfter, 'Existing keys are: ' . implode(', ', array_keys($paymentAfter)));
        $this->assertSame(lang('Sales.cash'), $paymentAfter['payment_type']);
    }

    public function testPostSave_AcceptsNewPaymentAndRecordsRefundForOverpaymentIncludingStoredPayment(): void
    {
        $managerId = $this->createEmployee(
            first_name: 'ManagerOverpay', last_name: 'User',
            email: 'manageroverpay.' . uniqid() . '@test.com',
            username: 'manageroverpay_' . uniqid(),
            grants: [
                ['permission_id' => 'sales', 'menu_group' => 'home'],
                ['permission_id' => 'sales_stock', 'menu_group' => 'home'],
                ['permission_id' => 'reports_sales', 'menu_group' => 'home'],
                ['permission_id' => 'employees', 'menu_group' => 'home'],
            ],
        );
        $saleId = $this->createSale($managerId);
        $db = Database::connect();
        // createSale() yields one item at unit price 1; quantity 100 makes the sale total 100.00.
        $db->table('sales_items')->where('sale_id', $saleId)->update(['quantity_purchased' => 100]);
        $db->table('sales_payments')->insert([
            'sale_id' => $saleId, 'payment_type' => lang('Sales.cash'),
            'payment_amount' => 60.00, 'cash_refund' => 0, 'cash_adjustment' => 0,
            'employee_id' => $managerId,
        ]);
        $storedPaymentId = (int) $db->insertID();

        $this->loginAs($managerId);

        $sale = $db->table('sales')->where('sale_id', $saleId)->get()->getRowArray();
        $date = date('m/d/Y H:i:s', strtotime($sale['sale_time']));

        $response = $this->post("/sales/save/{$saleId}", [
            'date' => $date, 'employee_id' => (string) $managerId,
            'number_of_payments' => '1',
            'payment_id_0' => (string) $storedPaymentId,
            'payment_type_0' => lang('Sales.cash'),
            'payment_amount_0' => '60.00',
            'refund_amount_0' => '0.00',
            'payment_type_new' => lang('Sales.cash'),
            'payment_amount_new' => '50.00',
        ]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);

        $payments = $db->table('sales_payments')->where('sale_id', $saleId)
            ->orderBy('payment_id', 'ASC')->get()->getResultArray();
        $this->assertCount(2, $payments);

        $this->assertEqualsWithDelta(60.00, (float) $payments[0]['payment_amount'], 0.001);
        $this->assertEqualsWithDelta(0.00, (float) $payments[0]['cash_refund'], 0.001);

        $this->assertEqualsWithDelta(50.00, (float) $payments[1]['payment_amount'], 0.001);
        $this->assertEqualsWithDelta(10.00, (float) $payments[1]['cash_refund'], 0.001);
    }

    public function testPostSave_RecordsNoRefundWhenNewPaymentCoversRoundedTotal(): void
    {
        $managerId = $this->createReportsSalesEmployee();
        $itemId    = $this->createTestItem(HAS_NO_STOCK);
        // 12.32 rounded to 12.30 for cash, with 10.00 paid so far.
        $saleId = $this->createSaleWithLines([
            1 => ['item_id' => $itemId, 'item_unit_price' => '2.50'],
            2 => ['item_id' => $itemId, 'item_unit_price' => '3.20'],
            3 => ['item_id' => $itemId, 'item_unit_price' => '1.42'],
            4 => ['item_id' => $itemId, 'item_unit_price' => '4.10'],
            5 => ['item_id' => $itemId, 'item_unit_price' => '1.10'],
        ], [lang('Sales.cash') => '10.00', lang('Sales.cash_adjustment') => '-0.02']);
        $db             = Database::connect();
        $storedPayments = $db->table('sales_payments')->where('sale_id', $saleId)->orderBy('payment_id')->get()->getResultArray();
        $this->dropSaleTempTables();
        $this->loginAs($managerId);

        $response = $this->post("/sales/save/{$saleId}", [
            'date'               => date('m/d/Y H:i:s', strtotime(self::SALE_FIXTURE_TIME)),
            'number_of_payments' => '2',
            'payment_id_0'       => $storedPayments[0]['payment_id'],
            'payment_type_0'     => lang('Sales.cash'),
            'payment_amount_0'   => '10.00',
            'refund_amount_0'    => '0.00',
            'payment_id_1'       => $storedPayments[1]['payment_id'],
            'payment_type_1'     => lang('Sales.cash_adjustment'),
            'payment_amount_1'   => '-0.02',
            'refund_amount_1'    => '0.00',
            'payment_type_new'   => lang('Sales.cash'),
            'payment_amount_new' => '2.30',
        ]);

        $response->assertStatus(200);
        $this->assertTrue(json_decode($response->getJSON(), true)['success']);

        $payments = $db->table('sales_payments')->where('sale_id', $saleId)->orderBy('payment_id')->get()->getResultArray();
        $this->assertCount(3, $payments);
        $this->assertEqualsWithDelta(2.30, (float) $payments[2]['payment_amount'], 0.001);
        $this->assertEqualsWithDelta(0.00, (float) $payments[2]['cash_refund'], 0.001);
    }

    /**
     * Test that POST endpoints work correctly after CSRF fix.
     */
    public function testPostDeletePayment_AcceptsPostRequest(): void
    {
        $cashierId = $this->createCashierEmployee();
        $this->createSale($cashierId);
        $this->loginAs($cashierId);

        // Create a payment first
        $paymentId = base64url_encode('test_payment_123');
        
        $response = $this->post('/sales/deletePayment/' . $paymentId);

        $this->assertContains(
            $response->response()->getStatusCode(),
            [200, 302],
            'POST /sales/deletePayment should be accepted (200 or 302), got ' . $response->response()->getStatusCode()
        );
    }

    public function testPostDeleteItem_AcceptsPostRequest(): void
    {
        $cashierId = $this->createCashierEmployee();
        $this->createSale($cashierId);
        $this->loginAs($cashierId);

        // Seed a complete cart line in the session (mirrors Sale_lib::add_item shape)
        $this->seedCartLine(1, '10.0', 1);

        $response = $this->post('/sales/deleteItem/1');

        $this->assertContains(
            $response->response()->getStatusCode(),
            [200, 302],
            'POST /sales/deleteItem should be accepted (200 or 302), got ' . $response->response()->getStatusCode()
        );
    }

    public function testPostRemoveCustomer_AcceptsPostRequest(): void
    {
        $cashierId = $this->createCashierEmployee();
        $this->createSale($cashierId);
        $this->loginAs($cashierId);

        $response = $this->post('/sales/removeCustomer');

        $this->assertContains(
            $response->response()->getStatusCode(),
            [200, 302],
            'POST /sales/removeCustomer should be accepted (200 or 302), got ' . $response->response()->getStatusCode()
        );
    }

    public function testPostDiscardSuspendedSale_AcceptsPostRequest(): void
    {
        $cashierId = $this->createCashierEmployee();
        $suspendedSaleId = $this->createSuspendedSale($cashierId);
        $saleModel = model(\App\Models\Sale::class);
    
        $this->assertSame(SUSPENDED, $saleModel->getSaleStatus($suspendedSaleId));
    
        $this->loginAs($cashierId);
        $this->withSession(array_merge($this->session, [
            'suspended_id' => $suspendedSaleId,
        ]));
    
        $response = $this->post('/sales/discardSuspendedSale');
    
        $this->assertContains(
            $response->response()->getStatusCode(),
            [200, 302],
            'POST /sales/discardSuspendedSale should be accepted (200 or 302), got ' . $response->response()->getStatusCode()
        );
        $this->assertSame(CANCELED, $saleModel->getSaleStatus($suspendedSaleId));
    }

    /**
     * Test that GET endpoints are no longer accessible (CSRF protection).
     */
    public function testGetDeletePayment_RejectsGetRequest(): void
    {
        $cashierId = $this->createCashierEmployee();
        $this->createSale($cashierId);
        $this->loginAs($cashierId);

        $paymentId = base64url_encode('test_payment_123');
        
        try {
            $response = $this->get('/sales/deletePayment/' . $paymentId);
            $this->fail('GET request should be blocked but succeeded');
        } catch (PageNotFoundException) {
            $this->assertTrue(true);
        }
    }

    public function testGetDeleteItem_RejectsGetRequest(): void
    {
        $cashierId = $this->createCashierEmployee();
        $this->createSale($cashierId);
        $this->loginAs($cashierId);

        try {
            $response = $this->get('/sales/deleteItem/1');
            $this->fail('GET request should be blocked but succeeded');
        } catch (PageNotFoundException) {
            $this->assertTrue(true);
        }
    }

    public function testGetRemoveCustomer_RejectsGetRequest(): void
    {
        $cashierId = $this->createCashierEmployee();
        $this->createSale($cashierId);
        $this->loginAs($cashierId);

        try {
            $response = $this->get('/sales/removeCustomer');
            $this->fail('GET request should be blocked but succeeded');
        } catch (PageNotFoundException) {
            $this->assertTrue(true);
        }
    }

    public function testGetDiscardSuspendedSale_RejectsGetRequest(): void
    {
        $cashierId = $this->createCashierEmployee();
        $this->createSale($cashierId);
        $this->loginAs($cashierId);

        try {
            $response = $this->get('/sales/discardSuspendedSale');
            $this->fail('GET request should be blocked but succeeded');
        } catch (PageNotFoundException) {
            $this->assertTrue(true);
        }
    }

    private function createCompletedServiceSaleWithEmailCustomer(int $employeeId): int
    {
        $db = Database::connect();
        $saleId = $this->createSale($employeeId);

        $db->table('people')->insert([
            'first_name'   => 'Mail',
            'last_name'    => 'Customer',
            'email'        => 'customer-' . uniqid() . '@test.com',
            'phone_number' => '',
            'address_1'    => '',
            'address_2'    => '',
            'city'         => '',
            'state'        => '',
            'zip'          => '',
            'country'      => '',
            'comments'     => '',
        ]);
        $customerId = (int) $db->insertID();
        $db->table('customers')->insert(['person_id' => $customerId, 'employee_id' => $employeeId]);
        $db->table('sales')->where('sale_id', $saleId)->update(['customer_id' => $customerId, 'sale_status' => COMPLETED]);

        $itemId = $db->table('sales_items')->where('sale_id', $saleId)->get()->getRow()->item_id;
        $db->table('items')->where('item_id', $itemId)->update(['stock_type' => HAS_NO_STOCK]);

        return $saleId;
    }

    private function saleStatus(int $saleId): int
    {
        return (int) Database::connect()->table('sales')->where('sale_id', $saleId)->get()->getRow()->sale_status;
    }

    public function testGetSendPdfReturns400ForInvalidDocumentType(): void
    {
        $employeeId = $this->createReportsSalesEmployee();
        $saleId = $this->createSale($employeeId);
        $this->loginAs($employeeId);

        $response = $this->get('/sales/sendpdf/' . $saleId . '/invalid_type');

        $response->assertStatus(400);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
    }

    public function testGetSendPdfReceiptSubjectIncludesSaleId(): void
    {
        $employeeId = $this->createReportsSalesEmployee();
        $saleId     = $this->createCompletedServiceSaleWithEmailCustomer($employeeId);
        $this->loginAs($employeeId);

        $emailLib = $this->createMock(Email_lib::class);
        $emailLib->method('getLogoMimeType')->willReturn('');
        $emailLib->method('buildLogoImgTag')->willReturn('');
        $emailLib->expects($this->once())
            ->method('sendEmail')
            ->with(
                $this->anything(),
                $this->callback(static fn (string $subject): bool => str_contains($subject, 'POS ' . $saleId)),
                $this->anything(),
                $this->anything(),
            )
            ->willReturn(true);

        Factories::injectMock('libraries', Email_lib::class, $emailLib);

        $response = $this->get('/sales/sendpdf/' . $saleId . '/receipt');

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);
    }

    public function testGetSendPdfInvoiceSubjectFormatsWithInvoiceNumber(): void
    {
        $employeeId = $this->createReportsSalesEmployee();
        $saleId     = $this->createCompletedServiceSaleWithEmailCustomer($employeeId);
        $this->loginAs($employeeId);

        $emailLib = $this->createMock(Email_lib::class);
        $emailLib->method('getLogoMimeType')->willReturn('');
        $emailLib->method('buildLogoImgTag')->willReturn('');
        $emailLib->expects($this->once())
            ->method('sendEmail')
            ->with(
                $this->anything(),
                $this->callback(static fn (string $subject): bool => str_contains($subject, lang('Sales.invoice'))),
                $this->anything(),
                $this->anything(),
            )
            ->willReturn(true);

        Factories::injectMock('libraries', Email_lib::class, $emailLib);

        $response = $this->get('/sales/sendpdf/' . $saleId . '/invoice');

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);
    }

    public function testGetSendPdf_InvalidTypeDoesNotLoadSaleIntoRegister(): void
    {
        $employeeId = $this->createReportsSalesEmployee();
        $saleId = $this->createCompletedServiceSaleWithEmailCustomer($employeeId);
        $this->loginAs($employeeId);

        try {
            $this->get("/sales/sendPdf/$saleId/x");
        } catch (\Throwable) {
            // The unpatched controller throws a ViewException after loading the sale.
        }

        $this->assertNotSame($saleId, Services::session()->get('sale_id'));
    }

    public function testPostCancel_DoesNotCancelCompletedSaleFromSession(): void
    {
        $employeeId = $this->createReportsSalesEmployee();
        $saleId = $this->createCompletedServiceSaleWithEmailCustomer($employeeId);
        $this->loginAs($employeeId);
        $this->withSession(array_merge($this->session, ['sale_id' => $saleId, 'sale_type' => SALE_TYPE_POS]));

        try {
            $this->post('/sales/cancel');
        } catch (\Throwable) {
            // Only the persisted sale status matters here, not the re-rendered register.
        }

        $this->assertSame(COMPLETED, $this->saleStatus($saleId));
    }

    public function testPostSuspend_DoesNotRewriteCompletedSaleFromSession(): void
    {
        $employeeId = $this->createReportsSalesEmployee();
        $saleId = $this->createCompletedServiceSaleWithEmailCustomer($employeeId);
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->loginAs($employeeId);
        $this->seedCartLine(1, '1.00', $itemId);
        $this->withSession(array_merge($this->session, ['sale_id' => $saleId]));

        try {
            $this->post('/sales/suspend');
        } catch (\Throwable) {
            // Only the persisted sale status matters here, not the re-rendered register.
        }

        $this->assertSame(COMPLETED, $this->saleStatus($saleId));
    }

    public function testRegisterEscapesMaliciousStockLocationName(): void
    {
        $locationData = ['location_name' => 'Loc' . uniqid() . '<svg/onload=alert(1)>'];
        $this->assertTrue(model(Stock_location::class)->saveValue($locationData, NEW_ENTRY));

        $cashierId = $this->createEmployee(grants: [
            ['permission_id' => 'sales', 'menu_group' => 'home'],
            ['permission_id' => 'sales_stock', 'menu_group' => 'home'],
            ['permission_id' => 'sales_' . $locationData['location_name'], 'menu_group' => 'home'],
        ]);
        $this->loginAs($cashierId);

        $response = $this->get('/sales');

        $response->assertStatus(200);
        $body = $response->getBody();
        $this->assertStringNotContainsString('<svg', $body);
        $this->assertStringContainsString('&lt;svg/onload', $body);
    }

    public function testRegisterEscapesMaliciousDinnerTableName(): void
    {
        $db = Database::connect();
        $db->table('dinner_tables')->insert(['name' => '<svg onload=alert(2)>', 'status' => 0, 'deleted' => 0]);
        $tableId = (int) $db->insertID();
        $db->table('app_config')->replace(['key' => 'dinner_table_enable', 'value' => '1']);
        config(OSPOS::class)->update_settings();

        try {
            $this->loginAs($this->createCashierEmployee());

            $response = $this->get('/sales');

            $response->assertStatus(200);
            $body = $response->getBody();
            $this->assertStringNotContainsString('<svg', $body);
            $this->assertStringContainsString('&lt;svg onload=alert(2)&gt;', $body);
        } finally {
            $db->table('app_config')->replace(['key' => 'dinner_table_enable', 'value' => '0']);
            $db->table('dinner_tables')->where('dinner_table_id', $tableId)->update(['deleted' => 1]);
            config(OSPOS::class)->update_settings();
        }
    }

    public function testReloadInitializesSaleIdToNewEntryWhenMissingFromSession(): void
    {
        $cashierId = $this->createCashierEmployee();
        $this->loginAs($cashierId);
        $this->session = array_diff_key($this->session, ['sale_id' => '']);

        $response = $this->get('/sales');

        $response->assertStatus(200);
        $this->assertSame(NEW_ENTRY, session()->get('sale_id'));
    }
}
