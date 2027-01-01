<?php

declare(strict_types=1);

namespace Tests\Models\Reports;

use App\Models\Reports\Detailed_sales;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\OSPOS;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\ItemFixtureTrait;
use Tests\Support\SaleFixtureTrait;

final class Detailed_salesTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use ItemFixtureTrait;
    use SaleFixtureTrait;

    private const INPUTS = [
        'start_date'     => '2001-01-01',
        'end_date'       => '2001-01-31',
        'location_id'    => 'all',
        'sale_type'      => 'all',
        'definition_ids' => [],
    ];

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

    public function testGetData_RoundsTheFixedDiscountOfALine(): void
    {
        $this->createSaleWithFixedDiscount();

        $this->assertSame(['14.62'], $this->getTotals());
    }

    public function testGetData_RoundsTheSumOfTheLinesOnce(): void
    {
        $this->createSaleOfTwoLines('0.14');
        $this->createSaleOfTwoLines('0.16');

        // 0.014 + 0.014 = 0.028, and 0.016 + 0.016 = 0.032
        $this->assertSame(['0.03', '0.03'], $this->getTotals());
    }

    public function testGetSummaryData_AddsUpTheTotalsOfTheSales(): void
    {
        $this->createSaleOfTwoLines('0.14');
        $this->createSaleOfTwoLines('0.14');

        $report = model(Detailed_sales::class);
        $report->create(self::INPUTS);

        $this->assertSame('0.06', $this->money($report->getSummaryData(self::INPUTS)['total']));
    }

    /**
     * 1.5 x 10.00 = 15.00, less 1.5 x 0.25 = 0.375, which the cart rounds to 0.38.
     */
    private function createSaleWithFixedDiscount(): void
    {
        $this->createSaleWithLines([
            1 => ['item_id' => $this->createTestItem(), 'quantity_purchased' => '1.5', 'item_unit_price' => '10.00', 'discount' => '0.25'],
        ], [lang('Sales.cash') => '14.62']);
    }

    private function createSaleOfTwoLines(string $price): void
    {
        $this->createSaleWithLines([
            1 => ['item_id' => $this->createTestItem(), 'quantity_purchased' => '0.1', 'item_unit_price' => $price],
            2 => ['item_id' => $this->createTestItem(), 'quantity_purchased' => '0.1', 'item_unit_price' => $price],
        ], []);
    }

    /**
     * @return list<string>
     */
    private function getTotals(): array
    {
        $report = model(Detailed_sales::class);
        $report->create(self::INPUTS);

        return array_map($this->money(...), array_column($report->getData(self::INPUTS)['summary'], 'total'));
    }

    private function money(string $amount): string
    {
        return number_format((float) $amount, 2, '.', '');
    }
}
