<?php

namespace Tests\Controllers;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Config\Services;
use App\Models\Employee;
use Config\Database;
use Config\OSPOS;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\ItemFixtureTrait;
use Tests\Support\EmployeeFixtureTrait;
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
class SalesControllerTest extends CIUnitTestCase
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
    protected function seedCartLine(int $line, string $price, int $itemId): void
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
                    'quantity'              => '1',
                    'discount'              => '0',
                    'discount_type'         => 0,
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
        $this->assertSame(lang('Sales.not_authorized'), $result['message']);
    }

    public function testCashierWithoutReportsSalesCannotGetEdit(): void
    {
        $cashierId = $this->createCashierEmployee();
        $saleId = $this->createSale($cashierId);
        $this->loginAs($cashierId);

        $response = $this->get('/sales/edit/' . $saleId);

        $response->assertRedirect();
        $this->assertStringContainsString('no_access', $response->getRedirectUrl());
    }

    public function testCashierWithoutReportsSalesCannotGetReceipt(): void
    {
        $cashierId = $this->createCashierEmployee();
        $saleId = $this->createSale($cashierId);
        $this->loginAs($cashierId);

        $response = $this->get('/sales/receipt/' . $saleId);

        $response->assertRedirect();
        $this->assertStringContainsString('no_access', $response->getRedirectUrl());
    }

    public function testCashierWithoutReportsSalesCannotGetInvoice(): void
    {
        $cashierId = $this->createCashierEmployee();
        $saleId = $this->createSale($cashierId);
        $this->loginAs($cashierId);

        $response = $this->get('/sales/invoice/' . $saleId);

        $response->assertRedirect();
        $this->assertStringContainsString('no_access', $response->getRedirectUrl());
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
            'payment_amount_new'=> ''
        ]);

        $response->assertStatus(403);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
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

    public function testPostChangeItemDescriptionRejectsItemNotInCart(): void
    {
        $salesId = $this->createEmployee(
            first_name: 'Seller', last_name: 'User',
            email: 'sellerxg3fc.' . uniqid() . '@test.com',
            username: 'sellerxg3fc_' . uniqid(),
            grants: [
                ['permission_id' => 'sales', 'menu_group' => 'home'],
                ['permission_id' => 'sales_stock', 'menu_group' => 'home'],
            ],
        );
        $db = Database::connect();
        $db->table('items')->insert([
            'name' => 'StandItemXg3fc', 'category' => 'Test', 'description' => 'Orig desc',
            'cost_price' => 1, 'unit_price' => 1, 'item_number' => 'STAND-XG3FC',
        ]);
        $standardItemId = (int) $db->insertID();

        $this->loginAs($salesId);
        $response = $this->post('/sales/changeItemDescription', [
            'item_id' => $standardItemId,
            'item_description' => 'New description',
        ]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);

        // Verify the master description was not changed
        $itemAfter = $db->table('items')->where('item_id', $standardItemId)->get()->getRowArray();
        $this->assertSame('Orig desc', $itemAfter['description']);
    }

    public function testPostChangeItemDescriptionRejectsStandardItemInCart(): void
    {
        $salesId = $this->createEmployee(
            first_name: 'SellerXg3fc2', last_name: 'User',
            email: 'sellerxg3fc2.' . uniqid() . '@test.com',
            username: 'sellerxg3fc2_' . uniqid(),
            grants: [
                ['permission_id' => 'sales', 'menu_group' => 'home'],
                ['permission_id' => 'sales_stock', 'menu_group' => 'home'],
            ],
        );
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->loginAs($salesId);
        $this->seedCartLine(1, '1.00', $itemId);

        $response = $this->post('/sales/changeItemDescription', [
            'item_id' => $itemId,
            'item_description' => 'New description',
        ]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
    }

    public function testPostChangeItemDescriptionAllowsTempItemInCart(): void
    {
        $salesId = $this->createEmployee(
            first_name: 'SellerXg3fc3', last_name: 'User',
            email: 'sellerxg3fc3.' . uniqid() . '@test.com',
            username: 'sellerxg3fc3_' . uniqid(),
            grants: [
                ['permission_id' => 'sales', 'menu_group' => 'home'],
                ['permission_id' => 'sales_stock', 'menu_group' => 'home'],
            ],
        );
        $db = Database::connect();
        $db->table('items')->insert([
            'name' => 'TempItemXg3fc', 'category' => 'Test', 'description' => 'Orig desc',
            'cost_price' => 1, 'unit_price' => 1, 'item_number' => 'TEMP-XG3FC',
            'item_type' => ITEM_TEMP,
        ]);
        $tempItemId = (int) $db->insertID();

        $this->loginAs($salesId);
        $this->withSession(array_merge($this->session, [
            'sales_cart' => [
                1 => [
                    'item_id' => $tempItemId, 'item_location' => 1,
                    'stock_name' => 'Test Location', 'line' => 1,
                    'name' => 'TempItemXg3fc', 'item_number' => 'TEMP-XG3FC',
                    'description' => 'Orig desc', 'serialnumber' => '',
                    'allow_alt_description' => false, 'is_serialized' => false,
                    'quantity' => '1', 'discount' => '0', 'discount_type' => 0,
                    'in_stock' => '10', 'price' => '1.00', 'cost_price' => '1.00',
                    'total' => '1.00', 'discounted_total' => '1.00',
                    'print_option' => PRINT_YES, 'stock_type' => HAS_NO_STOCK,
                    'item_type' => ITEM_TEMP, 'hsn_code' => null,
                ],
            ],
            'sale_id' => NEW_ENTRY,
        ]));

        $response = $this->post('/sales/changeItemDescription', [
            'item_id' => $tempItemId,
            'item_description' => 'New temp description',
        ]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);

        // Verify the master description was updated
        $itemAfter = $db->table('items')->where('item_id', $tempItemId)->get()->getRowArray();
        $this->assertSame('New temp description', $itemAfter['description']);

        // Verify the cart description was updated
        $cart = Services::session()->get('sales_cart');
        $this->assertSame('New temp description', $cart[1]['description']);
    }
}
