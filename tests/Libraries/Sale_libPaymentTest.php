<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\Sale_lib;
use App\Models\Attribute;
use App\Models\Customer;
use App\Models\Dinner_table;
use App\Models\Item;
use App\Models\Item_kit_items;
use App\Models\Item_quantity;
use App\Models\Item_taxes;
use App\Models\Sale;
use App\Models\Stock_location;
use CodeIgniter\Config\Factories;
use CodeIgniter\Test\CIUnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Tests\Support\OsposConfigFixtureTrait;

final class Sale_libPaymentTest extends CIUnitTestCase
{
    use OsposConfigFixtureTrait;

    private Sale_lib $saleLib;

    private int $priorBcscale;

    protected function setUp(): void
    {
        parent::setUp();

        // The app sets a global bcscale() from app config on config load
        // (see app/Events/Load_config.php), and whichever value a prior test
        // class triggered leaks into bcadd/bcmul here. Pin a known scale so the
        // accumulation math in these tests is deterministic regardless of suite
        // order; restore it in tearDown.
        $this->priorBcscale = bcscale();
        bcscale(0);

        // Inject mock OSPOS config so Sale_lib constructor and helpers don't need real settings
        $this->injectOsposSettings([
            'cash_rounding_code' => '',
            'cash_decimals'      => 2,
            'currency_decimals'  => 2,
            'tax_decimals'       => 2,
            'quantity_decimals'  => 2,
            'tax_included'       => true,
        ]);

        // Inject stub models so model() calls in Sale_lib::__construct() skip DB
        foreach ([
            Attribute::class,
            Customer::class,
            Dinner_table::class,
            Item::class,
            Item_kit_items::class,
            Item_quantity::class,
            Item_taxes::class,
            Sale::class,
            Stock_location::class,
        ] as $modelClass) {
            $mock = $this->createMock($modelClass);
            Factories::injectMock('models', $modelClass, $mock);
        }

        session()->destroy();
        $this->saleLib = new Sale_lib();
    }

    protected function tearDown(): void
    {
        bcscale($this->priorBcscale);
        Factories::reset();
        parent::tearDown();
    }

    // ========== getPayments / setPayments ==========

    public function testGetPaymentsReturnsEmptyArrayInitially(): void
    {
        $payments = $this->saleLib->getPayments();
        $this->assertIsArray($payments);
        $this->assertEmpty($payments);
    }

    public function testSetPaymentsPersistsToSession(): void
    {
        $data = [
            'cash' => [
                'payment_type'    => 'cash',
                'payment_amount'  => '10.00',
                'cash_refund'     => 0,
                'cash_adjustment' => CASH_ADJUSTMENT_FALSE,
                'reference_code'  => null,
            ],
        ];
        $this->saleLib->setPayments($data);
        $this->assertSame($data, $this->saleLib->getPayments());
    }

    // ========== addPayment ==========

    public function testAddPaymentCreatesNewEntry(): void
    {
        $this->saleLib->addPayment('credit', '25.00', 'ABC123');

        $payments = $this->saleLib->getPayments();
        $this->assertArrayHasKey('credit', $payments);
        $this->assertSame('credit', $payments['credit']['payment_type']);
        $this->assertSame('25.00', $payments['credit']['payment_amount']);
        $this->assertSame(0, $payments['credit']['cash_refund']);
        $this->assertSame(CASH_ADJUSTMENT_FALSE, $payments['credit']['cash_adjustment']);
    }

    public function testAddPaymentStoresReferenceCode(): void
    {
        $this->saleLib->addPayment('debit', '50.00', 'REF9876');

        $payments = $this->saleLib->getPayments();
        $this->assertSame('REF9876', $payments['debit']['reference_code']);
    }

    public function testAddPaymentNullReferenceCodeStoredAsNull(): void
    {
        $this->saleLib->addPayment('cash', '15.00');

        $payments = $this->saleLib->getPayments();
        $this->assertNull($payments['cash']['reference_code']);
    }

    public function testAddPaymentAccumulatesAmountForExistingId(): void
    {
        $this->saleLib->addPayment('credit', '10.00', 'REF001');
        $this->saleLib->addPayment('credit', '5.00', 'REF001');

        $payments = $this->saleLib->getPayments();
        // bcadd strips trailing zeros: '10.00' + '5.00' = '15'
        $this->assertSame('15', $payments['credit']['payment_amount']);
    }

    public function testAddPaymentCashAdjustmentFlagStored(): void
    {
        $this->saleLib->addPayment('cash_adjustment', '0.05', null, CASH_ADJUSTMENT_TRUE);

        $payments = $this->saleLib->getPayments();
        $this->assertSame(CASH_ADJUSTMENT_TRUE, $payments['cash_adjustment']['cash_adjustment']);
    }

    public function testAddPaymentMultipleDistinctTypesAllStored(): void
    {
        $this->saleLib->addPayment('credit', '30.00', 'REF1');
        $this->saleLib->addPayment('debit', '20.00', 'REF2');

        $payments = $this->saleLib->getPayments();
        $this->assertCount(2, $payments);
        $this->assertArrayHasKey('credit', $payments);
        $this->assertArrayHasKey('debit', $payments);
    }

    // ========== edit_payment ==========

    public function testEditPaymentUpdatesAmount(): void
    {
        $this->saleLib->addPayment('credit', '10.00', 'REF001');
        $result = $this->saleLib->edit_payment('credit', 99.99);

        $this->assertTrue($result);
        $payments = $this->saleLib->getPayments();
        $this->assertSame(99.99, $payments['credit']['payment_amount']);
    }

    public function testEditPaymentReturnsFalseForMissingId(): void
    {
        $result = $this->saleLib->edit_payment('nonexistent', 10.00);
        $this->assertFalse($result);
    }

    // ========== delete_payment ==========

    public function testDeletePaymentRemovesEntry(): void
    {
        $this->saleLib->addPayment('credit', '25.00', 'REF999');
        $this->saleLib->delete_payment('credit');

        $payments = $this->saleLib->getPayments();
        $this->assertArrayNotHasKey('credit', $payments);
    }

    public function testDeletePaymentLeavesOtherEntriesIntact(): void
    {
        $this->saleLib->addPayment('credit', '25.00', 'REF1');
        $this->saleLib->addPayment('debit', '10.00', 'REF2');
        $this->saleLib->delete_payment('credit');

        $payments = $this->saleLib->getPayments();
        $this->assertArrayNotHasKey('credit', $payments);
        $this->assertArrayHasKey('debit', $payments);
    }

    /**
     * @return array<string, string[]>
     */
    public static function fractionalStockCases(): array
    {
        return [
            'one gram above reorder level' => ['0.099', ''],
            'exactly at reorder level' => ['0.100', ''],
            'less than a gram below reorder level' => ['0.1006', 'Sales.quantity_less_than_reorder_level'],
            'one gram below reorder level' => ['0.101', 'Sales.quantity_less_than_reorder_level'],
            'zero stock' => ['0.300', 'Sales.quantity_less_than_reorder_level'],
            'less than a gram short' => ['0.3006', 'Sales.quantity_less_than_zero'],
            'one gram short' => ['0.301', 'Sales.quantity_less_than_zero'],
        ];
    }

    #[DataProvider('fractionalStockCases')]
    public function testOutOfStock_RespectsFractionalThresholds(string $quantity, string $warning): void
    {
        /** @var Item&MockObject $item */
        $item = model(Item::class);
        $item->method('get_info_by_id_or_number')->willReturn((object) [
            'stock_type' => HAS_STOCK,
            'reorder_level' => '0.200',
        ]);
        /** @var Item_quantity&MockObject $stock */
        $stock = model(Item_quantity::class);
        $stock->method('get_item_quantity')->willReturn((object) ['quantity' => '0.300']);
        $this->saleLib->set_cart([['item_id' => 7, 'item_location' => 1, 'quantity' => $quantity]]);

        $this->assertSame($warning === '' ? '' : lang($warning), $this->saleLib->out_of_stock(7, 1));
    }

    public function testGetQuantityAlreadyAdded_OffsetsFractionalReturnsForTheSameItemAndLocation(): void
    {
        $this->saleLib->set_cart([
            ['item_id' => '7', 'item_location' => '1', 'quantity' => '0.100'],
            ['item_id' => 7, 'item_location' => 1, 'quantity' => '0.200'],
            ['item_id' => 7, 'item_location' => 2, 'quantity' => '1.000'],
            ['item_id' => 8, 'item_location' => 1, 'quantity' => '1.000'],
            ['item_id' => 7, 'item_location' => 1, 'quantity' => '-0.300'],
        ]);

        $this->assertSame(0.0, (float) $this->saleLib->get_quantity_already_added(7, 1));
    }

    public function testGetQuantityAlreadyAdded_KeepsExtraDecimalsWhenTheNextLineHasFewer(): void
    {
        $this->saleLib->set_cart([
            ['item_id' => 7, 'item_location' => 1, 'quantity' => '0.0006'],
            ['item_id' => 7, 'item_location' => 1, 'quantity' => '0.100'],
        ]);

        $this->assertSame('0.1006', $this->saleLib->get_quantity_already_added(7, 1));
    }

    public function testGetQuantityAlreadyAdded_PreservesAllDigitsOfAStoredQuantity(): void
    {
        $this->saleLib->set_cart([
            ['item_id' => 7, 'item_location' => 1, 'quantity' => '123456789012.340'],
            ['item_id' => 7, 'item_location' => 1, 'quantity' => '0.005'],
        ]);

        $this->assertSame('123456789012.345', $this->saleLib->get_quantity_already_added(7, 1));
    }

    // ========== totals ==========

    /**
     * @return array<string, array{int, list<array{string, string, string, int}>, string}>
     */
    public static function totalCases(): array
    {
        return [
            // bcscale, lines of quantity, price, discount, discount type, expected total
            'weight with 2 decimals'       => [2, [['0.234', '9.99', '0', PERCENT]], '2.34'],
            'weight with 4 decimals'       => [4, [['0.234', '9.99', '0', PERCENT]], '2.34'],
            'returned weight'              => [2, [['-0.234', '9.99', '0', PERCENT]], '-2.34'],
            'half a cent'                  => [4, [['0.5', '4.25', '0', PERCENT]], '2.13'],
            'sum is rounded, not the lines' => [2, [['0.1', '0.14', '0', PERCENT], ['0.1', '0.14', '0', PERCENT]], '0.03'],
            'percent discount'             => [2, [['0.234', '9.99', '10', PERCENT]], '2.11'],
            'percent discount half a cent' => [2, [['1.333', '9.99', '30', PERCENT]], '9.32'],
            'fractional percent discount'  => [2, [['1', '100', '12.5', PERCENT]], '87.5'],
            'fixed discount'               => [2, [['1.5', '9.99', '1', FIXED]], '13.49'],
            'whole quantity'               => [2, [['3', '19.99', '0', PERCENT]], '59.97'],
        ];
    }

    /**
     * @param list<array{string, string, string, int}> $lines
     */
    #[DataProvider('totalCases')]
    public function testGetTotals_RoundsTheSumToCents(int $scale, array $lines, string $total): void
    {
        bcscale($scale);
        $this->setCartLines($lines);

        $this->assertSame($total, $this->saleLib->get_totals([])['total']);
        $this->assertSame($total, $this->saleLib->get_total());
    }

    public function testGetTotals_IsCoveredByThePaymentOfTheShownTotal(): void
    {
        bcscale(2);
        $this->setCartLines([['0.234', '9.99', '0', PERCENT]]);

        $this->assertSame('2.34', $this->saleLib->get_amount_due());

        $this->saleLib->addPayment('credit', '2.34');
        $totals = $this->saleLib->get_totals([]);

        $this->assertEquals(0, $totals['amount_due']);
        $this->assertTrue($totals['payments_cover_total']);
        $this->assertSame('0', $this->saleLib->get_amount_due());
    }

    /**
     * @param list<array{string, string, string, int}> $lines
     */
    private function setCartLines(array $lines): void
    {
        $this->saleLib->set_cart(array_map(static fn (array $line): array => [
            'item_id'       => 7,
            'item_location' => 1,
            'stock_type'    => HAS_STOCK,
            'quantity'      => $line[0],
            'price'         => $line[1],
            'discount'      => $line[2],
            'discount_type' => $line[3],
        ], $lines));
    }
}
