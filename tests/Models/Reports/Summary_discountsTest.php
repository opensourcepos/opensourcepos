<?php

declare(strict_types=1);

namespace Tests\Models\Reports;

use App\Models\Reports\Summary_discounts;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;
use Config\OSPOS;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\ItemFixtureTrait;

final class Summary_discountsTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use ItemFixtureTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $seedOnce    = true;
    protected $refresh     = false;
    protected $namespace   = 'App';

    private const SALE_TIME = '2001-01-15 12:00:00';
    private const LOCATION_ID = 1;

    private array $seededSaleIds = [];

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();

        parent::setUp();

        config(OSPOS::class)->update_settings();
    }

    protected function tearDown(): void
    {
        if ($this->seededSaleIds !== []) {
            $db = Database::connect();
            $db->table('sales_items')->whereIn('sale_id', $this->seededSaleIds)->delete();
            $db->table('sales')->whereIn('sale_id', $this->seededSaleIds)->delete();
            $this->seededSaleIds = [];
        }

        parent::tearDown();
    }

    public function testGetData_FixedDiscountIsMultipliedByQuantity(): void
    {
        $itemId = $this->createTestItem();
        $this->createSale(SALE_TYPE_POS, [
            [$itemId, '3', '10.00', '2.00', FIXED],
            [$itemId, '1', '20.00', '2.00', FIXED],
            [$itemId, '5', '10.00', '0.00', FIXED],
        ]);

        $rows = $this->getRowsByDiscount(FIXED);

        $this->assertSame([$this->currencyLabel('2.00')], array_keys($rows));
        $this->assertEqualsWithDelta(8.00, (float) $rows[$this->currencyLabel('2.00')]['total'], 0.001);
        $this->assertSame(2, (int) $rows[$this->currencyLabel('2.00')]['count']);
    }

    public function testGetData_PercentDiscountIsAppliedToLineTotal(): void
    {
        $itemId = $this->createTestItem();
        $this->createSale(SALE_TYPE_POS, [
            [$itemId, '3', '10.00', '10.00', PERCENT],
            [$itemId, '1', '20.00', '10.00', PERCENT],
            [$itemId, '5', '10.00', '0.00', PERCENT],
        ]);

        $rows = $this->getRowsByDiscount(PERCENT);

        $this->assertSame(['10.00%'], array_keys($rows));
        $this->assertEqualsWithDelta(5.00, (float) $rows['10.00%']['total'], 0.001);
        $this->assertSame(2, (int) $rows['10.00%']['count']);
    }

    public function testGetData_ReturnedDiscountIsNegative(): void
    {
        $itemId = $this->createTestItem();
        $this->createSale(SALE_TYPE_RETURN, [
            [$itemId, '-1', '10.00', '1.00', FIXED],
            [$itemId, '-1', '20.00', '5.00', PERCENT],
        ]);

        $fixedRows   = $this->getRowsByDiscount(FIXED);
        $percentRows = $this->getRowsByDiscount(PERCENT);

        $this->assertEqualsWithDelta(-1.00, (float) $fixedRows[$this->currencyLabel('1.00')]['total'], 0.001);
        $this->assertEqualsWithDelta(-1.00, (float) $percentRows['5.00%']['total'], 0.001);
    }

    public function testGetData_PercentDiscountOnFractionalQuantityMatchesCart(): void
    {
        $this->setDecimals(2, 2);
        $itemId = $this->createTestItem();
        $this->createSale(SALE_TYPE_POS, [
            [$itemId, '1.333', '9.99', '30.00', PERCENT],
            [$itemId, '1.667', '0.01', '30.00', PERCENT],
        ]);

        $rows = $this->getRowsByDiscount(PERCENT);

        // Cart at bcscale 4: 1.333 * 9.99 = 13.3166, * 0.30 = 3.9949, rounds to 3.99.
        // 1.667 * 0.01 = 0.0166, * 0.30 = 0.0049, rounds to 0.00.
        // Rounding the exact products instead gives 4.00 + 0.01 = 4.01.
        $this->assertSame('3.99', number_format((float) $rows['30.00%']['total'], 2, '.', ''));
        $this->assertSame(2, (int) $rows['30.00%']['count']);
    }

    public function testGetData_ReturnedPercentDiscountOnFractionalQuantityMatchesCart(): void
    {
        $this->setDecimals(2, 2);
        $itemId = $this->createTestItem();
        $this->createSale(SALE_TYPE_RETURN, [
            [$itemId, '-1.333', '9.99', '30.00', PERCENT],
        ]);

        $rows = $this->getRowsByDiscount(PERCENT);

        $this->assertSame('-3.99', number_format((float) $rows['30.00%']['total'], 2, '.', ''));
    }

    public function testGetData_FixedDiscountUsesCartScale(): void
    {
        // With tax_decimals 0 the cart runs at bcscale 2: 1.5 * 0.25 = 0.37 (truncated), not 0.38.
        $this->setDecimals(2, 0);
        $itemId = $this->createTestItem();
        $this->createSale(SALE_TYPE_POS, [
            [$itemId, '1.5', '10.00', '0.25', FIXED],
        ]);

        $rows = $this->getRowsByDiscount(FIXED);

        $this->assertSame('0.37', number_format((float) $rows[$this->currencyLabel('0.25')]['total'], 2, '.', ''));
    }

    public function testGetData_SaleWithoutDiscountsReturnsNoRows(): void
    {
        $itemId = $this->createTestItem();
        $this->createSale(SALE_TYPE_POS, [
            [$itemId, '2', '10.00', '0.00', FIXED],
            [$itemId, '2', '10.00', '0.00', PERCENT],
        ]);

        $this->assertSame([], $this->getRowsByDiscount(FIXED));
        $this->assertSame([], $this->getRowsByDiscount(PERCENT));
    }

    /**
     * @param list<array{int, string, string, string, int}> $lines item id, quantity, unit price, discount, discount type
     */
    private function createSale(int $saleType, array $lines): void
    {
        $db = Database::connect();

        $db->table('sales')->insert([
            'sale_time'   => self::SALE_TIME,
            'customer_id' => null,
            'employee_id' => 1,
            'comment'     => '',
            'sale_status' => COMPLETED,
            'sale_type'   => $saleType,
        ]);
        $saleId                = (int) $db->insertID();
        $this->seededSaleIds[] = $saleId;

        foreach ($lines as $index => [$itemId, $quantity, $price, $discount, $discountType]) {
            $db->table('sales_items')->insert([
                'sale_id'            => $saleId,
                'item_id'            => $itemId,
                'line'               => $index + 1,
                'description'        => '',
                'serialnumber'       => '',
                'quantity_purchased' => $quantity,
                'item_cost_price'    => '1.00',
                'item_unit_price'    => $price,
                'discount'           => $discount,
                'discount_type'      => $discountType,
                'item_location'      => self::LOCATION_ID,
                'print_option'       => PRINT_YES,
            ]);
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function getRowsByDiscount(int $discountType): array
    {
        $rows = model(Summary_discounts::class)->getData([
            'start_date'    => '2001-01-01',
            'end_date'      => '2001-01-31',
            'location_id'   => 'all',
            'sale_type'     => 'complete',
            'discount_type' => $discountType,
        ]);

        return array_column($rows, null, 'discount');
    }

    private function setDecimals(int $currencyDecimals, int $taxDecimals): void
    {
        config(OSPOS::class)->settings['currency_decimals'] = $currencyDecimals;
        config(OSPOS::class)->settings['tax_decimals']      = $taxDecimals;
    }

    private function currencyLabel(string $amount): string
    {
        return config(OSPOS::class)->settings['currency_symbol'] . $amount;
    }
}
