<?php

declare(strict_types=1);

namespace Tests\Models\Reports;

use App\Models\Reports\Summary_categories;
use App\Models\Reports\Summary_items;
use App\Models\Reports\Summary_report;
use App\Models\Reports\Summary_sales;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;
use Config\OSPOS;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\ItemFixtureTrait;
use Tests\Support\SaleFixtureTrait;

/**
 * Summary_report is abstract, so its shared query is exercised through the sales, items and categories reports.
 */
final class Summary_reportTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use ItemFixtureTrait;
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
        $this->dropSaleTempTables();
    }

    protected function tearDown(): void
    {
        $this->deleteSalesWithLines();
        $this->dropSaleTempTables();

        parent::tearDown();
    }

    public function testGetData_CountsCashRoundingOncePerSale(): void
    {
        $this->createRoundedSales();

        $rows = $this->getRows(Summary_sales::class);

        $this->assertCount(1, $rows);
        $this->assertSame(2, (int) $rows[0]['sales']);
        // 12.30 + 10.00, and eight items at a cost of 1.00
        $this->assertSame('22.30', $this->money($rows[0]['total']));
        $this->assertSame('22.30', $this->money($rows[0]['subtotal']));
        $this->assertSame('14.30', $this->money($rows[0]['profit']));
    }

    public function testGetData_PutsCashRoundingOnFirstLineOfSale(): void
    {
        $this->createRoundedSales();

        $items = array_map($this->money(...), array_column($this->getRows(Summary_items::class), 'total', 'name'));
        $this->dropSaleTempTables();
        $categories = array_map($this->money(...), array_column($this->getRows(Summary_categories::class), 'total', 'category'));

        // Coffee: 2.50 - 0.02 + 3.50; Tea: 3.20 + 1.42 + 2.49; Bread: 4.10 + 1.10 + 4.00 + 0.01
        $this->assertSame(['Bread' => '9.21', 'Coffee' => '5.98', 'Tea' => '7.11'], $items);
        $this->assertSame(['Drinks' => '13.09', 'Food' => '9.21'], $categories);
        $this->assertSame('22.30', $this->money((string) array_sum($items)));
        $this->assertSame('22.30', $this->money((string) array_sum($categories)));
    }

    public function testGetSummaryData_CountsCashRoundingOnceWhenTaxIsExcluded(): void
    {
        $itemId = $this->createTestItem();
        $this->createSaleWithLines([
            1 => ['item_id' => $itemId, 'item_unit_price' => '10.00', 'tax' => '0.71', 'tax_type' => 1],
            2 => ['item_id' => $itemId, 'item_unit_price' => '5.00', 'tax' => '0.36', 'tax_type' => 1],
            3 => ['item_id' => $itemId, 'item_unit_price' => '2.00', 'tax' => '0.14', 'tax_type' => 1],
        ], [lang('Sales.cash') => '18.20', lang('Sales.cash_adjustment') => '-0.01']);

        // 17.00 + 1.21 tax = 18.21, paid with 18.20
        $this->assertSummary('16.99', '1.21', '18.20', $this->getSummary());
    }

    public function testGetSummaryData_CountsCashRoundingOnceWhenTaxIsIncluded(): void
    {
        config(OSPOS::class)->settings['tax_included'] = '1';
        $itemId = $this->createTestItem();
        $this->createSaleWithLines([
            1 => ['item_id' => $itemId, 'item_unit_price' => '10.00', 'tax' => '0.71'],
            2 => ['item_id' => $itemId, 'item_unit_price' => '5.00', 'tax' => '0.36'],
            3 => ['item_id' => $itemId, 'item_unit_price' => '2.23', 'tax' => '0.14'],
        ], [lang('Sales.cash') => '17.25', lang('Sales.cash_adjustment') => '0.02']);

        // 17.23 with 1.21 tax inside, paid with 17.25
        $this->assertSummary('16.04', '1.21', '17.25', $this->getSummary());
    }

    public function testGetSummaryData_CountsCashRoundingOnceOnReturn(): void
    {
        $itemId = $this->createTestItem();
        $this->createSaleWithLines([
            1 => ['item_id' => $itemId, 'item_unit_price' => '2.50', 'quantity_purchased' => '-1'],
            2 => ['item_id' => $itemId, 'item_unit_price' => '3.20', 'quantity_purchased' => '-1'],
            3 => ['item_id' => $itemId, 'item_unit_price' => '6.62', 'quantity_purchased' => '-1'],
        ], [lang('Sales.cash') => '-12.30', lang('Sales.cash_adjustment') => '0.02'], ['sale_type' => SALE_TYPE_RETURN]);

        $this->assertSummary('-12.30', '0.00', '-12.30', $this->getSummary(['sale_type' => 'returns']));
    }

    public function testGetSummaryData_KeepsTotalOfSalesWithoutCashRounding(): void
    {
        $itemId = $this->createTestItem();
        $lines  = [
            1 => ['item_id' => $itemId, 'item_unit_price' => '5.00'],
            2 => ['item_id' => $itemId, 'item_unit_price' => '2.77'],
        ];
        $this->createSaleWithLines($lines, [lang('Sales.credit') => '7.77']);
        $this->createSaleWithLines($lines, [], ['sale_type' => SALE_TYPE_QUOTE, 'sale_status' => SUSPENDED]);

        $this->assertSummary('7.77', '0.00', '7.77', $this->getSummary());
        $this->dropSaleTempTables();
        $this->assertSummary('7.77', '0.00', '7.77', $this->getSummary(['sale_type' => 'quotes']));
    }

    public function testGetSummaryData_LocationTotalsAddUpToSaleTotal(): void
    {
        $db = Database::connect();
        $db->table('stock_locations')->insert(['location_name' => 'Second', 'deleted' => 0]);
        $secondLocation = (int) $db->insertID();
        $itemId         = $this->createTestItem();
        $this->createSaleWithLines([
            1 => ['item_id' => $itemId, 'item_unit_price' => '2.50'],
            2 => ['item_id' => $itemId, 'item_unit_price' => '3.20', 'item_location' => $secondLocation],
            3 => ['item_id' => $itemId, 'item_unit_price' => '6.62', 'item_location' => $secondLocation],
        ], [lang('Sales.cash') => '12.30', lang('Sales.cash_adjustment') => '-0.02']);

        $this->assertSummary('12.30', '0.00', '12.30', $this->getSummary());
        $this->assertSummary('2.48', '0.00', '2.48', $this->getSummary(['location_id' => 1]));
        $this->assertSummary('9.82', '0.00', '9.82', $this->getSummary(['location_id' => $secondLocation]));
    }

    public function testGetSummaryData_RoundsTheFixedDiscountOfALine(): void
    {
        // 1.5 x 10.00 = 15.00, less 1.5 x 0.25 = 0.375, which the cart rounds to 0.38
        $this->createSaleWithLines([
            1 => ['item_id' => $this->createTestItem(), 'quantity_purchased' => '1.5', 'item_unit_price' => '10.00', 'discount' => '0.25'],
        ], [lang('Sales.cash') => '14.62']);

        $this->assertSummary('14.62', '0.00', '14.62', $this->getSummary());
    }

    public function testGetSummaryData_RoundsTheFixedDiscountOfAReturnedLine(): void
    {
        $this->createSaleWithLines([
            1 => ['item_id' => $this->createTestItem(), 'quantity_purchased' => '-1.5', 'item_unit_price' => '10.00', 'discount' => '0.25'],
        ], [lang('Sales.cash') => '-14.62'], ['sale_type' => SALE_TYPE_RETURN]);

        $this->assertSummary('-14.62', '0.00', '-14.62', $this->getSummary(['sale_type' => 'returns']));
    }

    /**
     * 12.32 paid with 12.30 cash, and 9.99 paid with 10.00 cash.
     */
    private function createRoundedSales(): void
    {
        $coffee = $this->createNamedItem('Coffee', 'Drinks');
        $tea    = $this->createNamedItem('Tea', 'Drinks');
        $bread  = $this->createNamedItem('Bread', 'Food');

        // The lines start at 3, as when the first two were removed from the cart.
        $this->createSaleWithLines([
            3 => ['item_id' => $coffee, 'item_unit_price' => '2.50'],
            4 => ['item_id' => $tea, 'item_unit_price' => '3.20'],
            5 => ['item_id' => $tea, 'item_unit_price' => '1.42'],
            6 => ['item_id' => $bread, 'item_unit_price' => '4.10'],
            7 => ['item_id' => $bread, 'item_unit_price' => '1.10'],
        ], [lang('Sales.cash') => '12.30', lang('Sales.cash_adjustment') => '-0.02']);
        $this->createSaleWithLines([
            1 => ['item_id' => $bread, 'item_unit_price' => '4.00'],
            2 => ['item_id' => $coffee, 'item_unit_price' => '3.50'],
            3 => ['item_id' => $tea, 'item_unit_price' => '2.49'],
        ], [lang('Sales.cash') => '10.00', lang('Sales.cash_adjustment') => '0.01']);
    }

    private function createNamedItem(string $name, string $category): int
    {
        $itemId = $this->createTestItem();
        Database::connect()->table('items')->where('item_id', $itemId)->update(['name' => $name, 'category' => $category]);

        return $itemId;
    }

    /**
     * @param class-string<Summary_report> $report
     *
     * @return list<array<string, mixed>>
     */
    private function getRows(string $report): array
    {
        return model($report)->getData($this->inputs());
    }

    /**
     * @param array<string, mixed> $inputs
     *
     * @return array<string, mixed>
     */
    private function getSummary(array $inputs = []): array
    {
        return model(Summary_sales::class)->getSummaryData($this->inputs($inputs));
    }

    /**
     * @param array<string, mixed> $inputs
     *
     * @return array<string, mixed>
     */
    private function inputs(array $inputs = []): array
    {
        return $inputs + [
            'start_date'  => '2001-01-01',
            'end_date'    => '2001-01-31',
            'location_id' => 'all',
            'sale_type'   => 'complete',
        ];
    }

    /**
     * @param array<string, mixed> $summary
     */
    private function assertSummary(string $subtotal, string $tax, string $total, array $summary): void
    {
        $this->assertSame(
            [$subtotal, $tax, $total],
            [$this->money($summary['subtotal']), $this->money($summary['tax']), $this->money($summary['total'])],
        );
    }

    private function money(string $amount): string
    {
        return number_format((float) $amount, 2, '.', '');
    }
}
