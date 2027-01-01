<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\Receiving_lib;
use App\Models\Attribute;
use App\Models\Item;
use App\Models\Item_kit_items;
use App\Models\Item_quantity;
use App\Models\Receiving;
use App\Models\Stock_location;
use CodeIgniter\Config\Factories;
use CodeIgniter\Database\ResultInterface;
use CodeIgniter\Test\CIUnitTestCase;
use Tests\Support\OsposConfigFixtureTrait;

final class Receiving_libTest extends CIUnitTestCase
{
    use OsposConfigFixtureTrait;

    private Receiving_lib $receivingLib;
    private int $priorBcscale;

    protected function setUp(): void
    {
        parent::setUp();

        $this->priorBcscale = bcscale();
        bcscale(4);

        $this->injectOsposSettings(['multi_pack_enabled' => false, 'currency_decimals' => 2]);

        $itemInfo = (object) [
            'item_id'               => 1,
            'item_number'           => '12345',
            'name'                  => 'Cheese',
            'description'           => '',
            'cost_price'            => '10.00',
            'receiving_quantity'    => 1,
            'allow_alt_description' => 0,
            'is_serialized'         => 0,
        ];

        $item = $this->createStub(Item::class);
        $item->method('get_info_by_id_or_number')->willReturn($itemInfo);
        $item->method('getInfo')->willReturn($itemInfo);

        $attributeLinks = $this->createStub(ResultInterface::class);
        $attributeLinks->method('getRowObject')->willReturn((object) ['attribute_values' => null, 'attribute_dtvalues' => null]);
        $attribute = $this->createStub(Attribute::class);
        $attribute->method('get_link_values')->willReturn($attributeLinks);

        $itemQuantity = $this->createStub(Item_quantity::class);
        $itemQuantity->method('get_item_quantity')->willReturn((object) ['quantity' => 5]);

        Factories::injectMock('models', Item::class, $item);
        Factories::injectMock('models', Attribute::class, $attribute);
        Factories::injectMock('models', Item_quantity::class, $itemQuantity);
        Factories::injectMock('models', Item_kit_items::class, $this->createStub(Item_kit_items::class));
        Factories::injectMock('models', Receiving::class, $this->createStub(Receiving::class));
        Factories::injectMock('models', Stock_location::class, $this->createStub(Stock_location::class));

        session()->destroy();
        $this->receivingLib = new Receiving_lib();
    }

    protected function tearDown(): void
    {
        bcscale($this->priorBcscale);
        Factories::reset();
        parent::tearDown();
    }

    public function testAddItem_KeepsFractionalQuantity(): void
    {
        $this->receivingLib->add_item('12345', 0.234, 1);
        $this->receivingLib->add_item('12345', 1.5, 1);

        $cart = $this->receivingLib->get_cart();

        $this->assertCount(1, $cart);
        $this->assertEqualsWithDelta(1.734, $cart[1]['quantity'], 0.0001);
        $this->assertEqualsWithDelta(17.34, (float) $cart[1]['total'], 0.0001);
    }

    public function testAddItem_ReturnCancelsFractionalQuantity(): void
    {
        $this->receivingLib->add_item('12345', 0.1, 1);
        $this->receivingLib->add_item('12345', 0.2, 1);
        $this->receivingLib->add_item('12345', -0.3, 1);

        $cart = $this->receivingLib->get_cart();

        $this->assertEquals(0, $cart[1]['quantity']);
        $this->assertEquals(0, $cart[1]['total']);
    }

    public function testEditItem_RoundsQuantitiesToThreeDecimals(): void
    {
        $this->receivingLib->add_item('12345', 1, 1);
        $this->receivingLib->edit_item(1, '', '', 1.2344, 0, PERCENT, 100, 0.1254);

        $line = $this->receivingLib->get_cart()[1];

        $this->assertSame(1.234, $line['quantity']);
        $this->assertSame(0.125, $line['receiving_quantity']);
        $this->assertEquals(15.425, $line['total']);
        $this->assertSame('15.43', $this->receivingLib->get_total());
    }

    public function testGetItemTotal_KeepsGramsWithTwoDecimals(): void
    {
        bcscale(2);

        $this->assertEquals(2.34, $this->receivingLib->get_item_total(0.234, 10, 0, PERCENT, 1));
    }

    public function testGetItemTotal_KeepsFractionalPackSize(): void
    {
        $this->assertEquals(0.1, $this->receivingLib->get_item_total(0.001, 800, 0, PERCENT, 0.125));
    }

    public function testGetTotal_RoundsTheSumToCents(): void
    {
        bcscale(2);
        $this->receivingLib->add_item('12345', 0.234, 1, 0, PERCENT, 9.99);

        // 0.234 x 9.99 = 2.33766
        $this->assertSame('2.34', $this->receivingLib->get_total());
    }

    public function testGetTotal_KeepsAFractionalPercentDiscount(): void
    {
        bcscale(2);
        $this->receivingLib->add_item('12345', 1, 1, 12.5, PERCENT, 100);

        $this->assertSame('87.5', $this->receivingLib->get_total());
    }
}
