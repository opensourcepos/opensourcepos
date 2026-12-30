<?php

declare(strict_types=1);

namespace Tests\Controllers;

use App\Models\Stock_location;
use CodeIgniter\Config\Services;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\OSPOS;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\EmployeeFixtureTrait;

final class ReceivingsControllerTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use FeatureTestTrait;
    use EmployeeFixtureTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $seedOnce    = true;
    protected $refresh     = false;
    protected $namespace   = 'App';

    private Stock_location $stock_location;

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();
        parent::setUp();
        config(OSPOS::class)->update_settings();
        $this->stock_location = model(Stock_location::class);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        // The renderer is a shared singleton and View::$saveData keeps its data
        // between renders, so view data from one test would leak into the next.
        Services::renderer()->resetData();
    }

    protected function loginAsReceivingsEmployee(int $personId): void
    {
        $this->withSession([
            'person_id'  => $personId,
            'menu_group' => 'home',
        ]);
    }

    private function seedCartLine(float $price, float $discount = 0, int $discountType = 0): void
    {
        $this->withSession(array_merge($this->session, [
            'recv_cart' => [
                1 => [
                    'item_id'                    => 1,
                    'item_location'              => 1,
                    'item_number'                => 'ITEM-1',
                    'stock_name'                 => 'Default',
                    'line'                       => 1,
                    'name'                       => 'Test Item',
                    'description'                => '',
                    'serialnumber'               => '',
                    'attribute_values'           => '',
                    'attribute_dtvalues'         => '',
                    'allow_alt_description'      => 0,
                    'is_serialized'              => 0,
                    'quantity'                   => 1,
                    'discount'                   => $discount,
                    'discount_type'              => $discountType,
                    'in_stock'                   => 10,
                    'price'                      => $price,
                    'receiving_quantity'         => 1,
                    'receiving_quantity_choices' => [1 => 'x1'],
                    'total'                      => $price,
                ],
            ],
        ]));
    }

    private function postEditItem(string $line, string $price, string $discount = '0', string $quantity = '1', ?string $discountType = '0')
    {
        $params = [
            'price'              => $price,
            'quantity'           => $quantity,
            'discount'           => $discount,
            'receiving_quantity' => '1',
            'description'        => '',
            'serialnumber'       => '',
        ];

        if ($discountType !== null) {
            $params['discount_type'] = $discountType;
        }

        return $this->post('/receivings/editItem/' . $line, $params);
    }

    public function testPostChangeMode_RejectsUnauthorizedDestination(): void
    {
        $suffixA = bin2hex(random_bytes(8));
        $suffixB = bin2hex(random_bytes(8));

        $locationA = ['location_name' => "RecvAuth_{$suffixA}", 'deleted' => 0];
        $this->assertTrue($this->stock_location->saveValue($locationA, NEW_ENTRY));

        $locationB = ['location_name' => "RecvUnauth_{$suffixB}", 'deleted' => 0];
        $this->assertTrue($this->stock_location->saveValue($locationB, NEW_ENTRY));

        $locAId = (int) $locationA['location_id'];
        $locBId = (int) $locationB['location_id'];

        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'receivings', 'menu_group' => 'home'],
                ['permission_id' => 'receivings_' . $locationA['location_name'], 'menu_group' => 'home'],
            ]
        );
        $this->loginAsReceivingsEmployee($personId);

        $response = $this->post('/receivings/changeMode', [
            'stock_source'      => $locAId,
            'stock_destination' => $locBId,
            'mode'              => 'requisition',
        ]);

        $response->assertStatus(200);
        $this->assertNotEquals((string) $locBId, Services::session()->get('recv_stock_destination'));
    }

    public function testPostChangeMode_AcceptsAuthorizedDestination(): void
    {
        $suffix = bin2hex(random_bytes(8));

        $locationA = ['location_name' => "RecvAllowed_{$suffix}", 'deleted' => 0];
        $this->assertTrue($this->stock_location->saveValue($locationA, NEW_ENTRY));

        $locAId = (int) $locationA['location_id'];

        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'receivings', 'menu_group' => 'home'],
                ['permission_id' => 'receivings_' . $locationA['location_name'], 'menu_group' => 'home'],
            ]
        );
        $this->loginAsReceivingsEmployee($personId);

        $response = $this->post('/receivings/changeMode', [
            'stock_source'      => $locAId,
            'stock_destination' => $locAId,
            'mode'              => 'normal',
        ]);

        $response->assertStatus(200);
        $this->assertEquals((string) $locAId, Services::session()->get('recv_stock_destination'));
    }

    public function testPostEditItem_IgnoresPriceChangeWithoutItemsGrant(): void
    {
        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'receivings', 'menu_group' => 'home'],
                ['permission_id' => 'receivings_stock', 'menu_group' => 'home'],
            ]
        );
        $this->loginAsReceivingsEmployee($personId);
        $this->seedCartLine(10.00);

        $response = $this->postEditItem('1', '0.01');

        $response->assertStatus(200);
        $this->assertEqualsWithDelta(10.00, Services::session()->get('recv_cart')[1]['price'], 0.001);
    }

    public function testPostEditItem_IgnoresDiscountChangeWithoutItemsGrant(): void
    {
        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'receivings', 'menu_group' => 'home'],
                ['permission_id' => 'receivings_stock', 'menu_group' => 'home'],
            ]
        );
        $this->loginAsReceivingsEmployee($personId);
        $this->seedCartLine(10.00);

        $response = $this->postEditItem('1', '10.00', '5.00');

        $response->assertStatus(200);
        $this->assertEqualsWithDelta(0.00, Services::session()->get('recv_cart')[1]['discount'], 0.001);
    }

    public function testPostEditItem_IgnoresDiscountTypeChangeWithoutItemsGrant(): void
    {
        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'receivings', 'menu_group' => 'home'],
                ['permission_id' => 'receivings_stock', 'menu_group' => 'home'],
            ]
        );
        $this->loginAsReceivingsEmployee($personId);
        $this->seedCartLine(10.00, 5.00, 0);

        $response = $this->postEditItem('1', '10.00', '5', '1', '1');

        $response->assertStatus(200);
        $this->assertEquals(0, Services::session()->get('recv_cart')[1]['discount_type']);
    }

    public function testPostEditItem_IgnoresPriceChangeInRequisitionModeWithoutItemsGrant(): void
    {
        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'receivings', 'menu_group' => 'home'],
                ['permission_id' => 'receivings_stock', 'menu_group' => 'home'],
            ]
        );
        $this->loginAsReceivingsEmployee($personId);
        $this->withSession(array_merge($this->session, ['recv_mode' => 'requisition']));
        $this->seedCartLine(10.00);

        $response = $this->postEditItem('1', '0.01');

        $response->assertStatus(200);
        $this->assertEqualsWithDelta(10.00, Services::session()->get('recv_cart')[1]['price'], 0.001);
    }

    public function testPostEditItem_AcceptsUnchangedPriceWithoutItemsGrant(): void
    {
        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'receivings', 'menu_group' => 'home'],
                ['permission_id' => 'receivings_stock', 'menu_group' => 'home'],
            ]
        );
        $this->loginAsReceivingsEmployee($personId);
        $this->seedCartLine(10.00);

        $response = $this->postEditItem('1', '10.00', '0', '5');

        $response->assertStatus(200);
        $this->assertEqualsWithDelta(5.0, Services::session()->get('recv_cart')[1]['quantity'], 0.001);
        $this->assertEqualsWithDelta(10.00, Services::session()->get('recv_cart')[1]['price'], 0.001);
    }

    public function testPostEditItem_AcceptsPriceChangeWithItemsGrant(): void
    {
        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'receivings', 'menu_group' => 'home'],
                ['permission_id' => 'receivings_stock', 'menu_group' => 'home'],
                ['permission_id' => 'items', 'menu_group' => 'home'],
            ]
        );
        $this->loginAsReceivingsEmployee($personId);
        $this->seedCartLine(10.00);

        $response = $this->postEditItem('1', '0.01');

        $response->assertStatus(200);
        $this->assertEqualsWithDelta(0.01, Services::session()->get('recv_cart')[1]['price'], 0.001);
    }

    public function testIndex_EscapesMaliciousStockLocationName(): void
    {
        $locationData = ['location_name' => 'Recv' . bin2hex(random_bytes(4)) . '<svg/onload=alert(3)>'];
        $this->assertTrue($this->stock_location->saveValue($locationData, NEW_ENTRY));

        $personId = $this->createEmployee(grants: [
            ['permission_id' => 'receivings', 'menu_group' => 'home'],
            ['permission_id' => 'receivings_stock', 'menu_group' => 'home'],
            ['permission_id' => 'receivings_' . $locationData['location_name'], 'menu_group' => 'home'],
        ]);
        $this->loginAsReceivingsEmployee($personId);

        $response = $this->get('/receivings');

        $response->assertStatus(200);
        $body = $response->getBody();
        $this->assertStringNotContainsString('<svg', $body);
        $this->assertStringContainsString('&lt;svg/onload', $body);
    }
}
