<?php

declare(strict_types=1);

namespace Tests\Models\Reports;

use App\Models\Reports\Detailed_sales;
use App\Models\Reports\Summary_payments;
use App\Models\Reports\Summary_sales;
use App\Models\Reports\Summary_taxes;
use App\Models\Sale;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;
use Config\OSPOS;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\ItemFixtureTrait;
use Tests\Support\SaleFixtureTrait;

/**
 * The cart rounds the discount of each line, and then the sum of the lines once. Sales and reports have to give the same total.
 */
final class Sale_roundingTest extends CIUnitTestCase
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
        $this->dropTempTables();
    }

    protected function tearDown(): void
    {
        $this->deleteSalesWithLines();
        $this->dropTempTables();

        parent::tearDown();
    }

    public function testGetInfo_RoundsTheFixedDiscountOfALine(): void
    {
        $saleId = $this->createDiscountedSale();

        $info = model(Sale::class)->getInfo($saleId)->getRowArray();

        $this->assertSame('14.62', $this->money($info['amount_due']));
        $this->assertSame('0.00', $this->money($info['change_due']));
    }

    public function testSearch_RoundsTheFixedDiscountOfALine(): void
    {
        $this->createDiscountedSale();

        $row = model(Sale::class)->search('', $this->inputs() + [
            'only_cash'          => false,
            'only_due'           => false,
            'only_check'         => false,
            'selected_customer'  => false,
            'only_creditcard'    => false,
            'only_debit'         => false,
            'only_bank_transfer' => false,
            'only_wallet'        => false,
            'only_invoices'      => false,
            'is_valid_receipt'   => false,
        ])->getRowArray();

        $this->assertSame('14.62', $this->money($row['total']));
    }

    public function testDetailedSales_RoundsTheFixedDiscountOfALine(): void
    {
        $this->createDiscountedSale();

        $this->assertSame(['14.62'], $this->detailedTotals());
    }

    public function testSummarySales_RoundsTheFixedDiscountOfALine(): void
    {
        $this->createDiscountedSale();

        $this->assertSame('14.62', $this->money(model(Summary_sales::class)->getSummaryData($this->inputs())['total']));
    }

    public function testSummaryTaxes_RoundsTheFixedDiscountOfALine(): void
    {
        $this->createDiscountedSale();

        $this->assertSame('14.62', $this->money(model(Summary_taxes::class)->getData($this->inputs())[0]['total']));
    }

    public function testSummaryPayments_RoundsTheFixedDiscountOfALine(): void
    {
        $this->createDiscountedSale();

        $row = model(Summary_payments::class)->getData($this->inputs())[0];

        $this->assertSame('14.62', $this->money($row['trans_amount']));
        $this->assertSame('0.00', $this->money($row['trans_due']));
    }

    public function testSummarySales_RoundsTheFixedDiscountOfAReturnedLine(): void
    {
        $this->createDiscountedSale('-1.5', '-14.62');

        $this->assertSame('-14.62', $this->money(model(Summary_sales::class)->getSummaryData($this->inputs())['total']));
    }

    public function testDetailedSales_RoundsTheSumOfTheLinesOnce(): void
    {
        // 0.014 + 0.014 = 0.028, and 0.016 + 0.016 = 0.032
        $this->createSaleOfTwoLines('0.14');
        $this->createSaleOfTwoLines('0.16');

        $this->assertSame(['0.03', '0.03'], $this->detailedTotals());
        $this->assertSame('0.06', $this->money(model(Detailed_sales::class)->getSummaryData($this->inputs())['total']));
    }

    public function testCreateTempTable_PutsTheRoundingOnTheFirstLineOfSale(): void
    {
        $up   = $this->createSaleOfTwoLines('0.14');
        $down = $this->createSaleOfTwoLines('0.16');

        model(Sale::class)->create_temp_table($this->inputs());

        $this->assertSame(['0.02', '0.01'], $this->lineAmounts($up, 'total'));
        $this->assertSame(['0.02', '0.01'], $this->lineAmounts($up, 'subtotal'));
        $this->assertSame(['0.01', '0.02'], $this->lineAmounts($down, 'total'));
    }

    public function testCreateTempTable_AddsTheRoundingToTheCashRounding(): void
    {
        config(OSPOS::class)->settings['tax_included'] = '1';
        // 0.03 paid with 0.05 cash
        $saleId = $this->createSaleOfTwoLines('0.14', [lang('Sales.cash') => '0.05', lang('Sales.cash_adjustment') => '0.02']);

        model(Sale::class)->create_temp_table($this->inputs());

        $this->assertSame(['0.04', '0.01'], $this->lineAmounts($saleId, 'total'));
    }

    /**
     * 1.5 x 10.00 = 15.00, less 1.5 x 0.25 = 0.375, rounded to 0.38.
     */
    private function createDiscountedSale(string $quantity = '1.5', string $paid = '14.62'): int
    {
        return $this->createSaleWithLines([
            1 => ['item_id' => $this->createTestItem(), 'quantity_purchased' => $quantity, 'item_unit_price' => '10.00', 'discount' => '0.25'],
        ], [lang('Sales.cash') => $paid]);
    }

    /**
     * @param array<string, string> $payments
     */
    private function createSaleOfTwoLines(string $price, array $payments = []): int
    {
        return $this->createSaleWithLines([
            1 => ['item_id' => $this->createTestItem(), 'quantity_purchased' => '0.1', 'item_unit_price' => $price],
            2 => ['item_id' => $this->createTestItem(), 'quantity_purchased' => '0.1', 'item_unit_price' => $price],
        ], $payments);
    }

    /**
     * @return list<string>
     */
    private function detailedTotals(): array
    {
        $report = model(Detailed_sales::class);
        $report->create($this->inputs());

        return array_map($this->money(...), array_column($report->getData($this->inputs())['summary'], 'total'));
    }

    /**
     * @return list<string>
     */
    private function lineAmounts(int $saleId, string $column): array
    {
        $rows = Database::connect()->table('sales_items_temp')
            ->select($column)
            ->where('sale_id', $saleId)
            ->orderBy('line')
            ->get()
            ->getResultArray();

        return array_map($this->money(...), array_column($rows, $column));
    }

    /**
     * @return array<string, mixed>
     */
    private function inputs(): array
    {
        return [
            'start_date'     => '2001-01-01',
            'end_date'       => '2001-01-31',
            'location_id'    => 'all',
            'sale_type'      => 'all',
            'definition_ids' => [],
        ];
    }

    private function dropTempTables(): void
    {
        $this->dropSaleTempTables();
        $db = Database::connect();

        foreach (['sumpay_taxes_temp', 'sumpay_items_temp', 'sumpay_payments_temp'] as $table) {
            $db->query('DROP TEMPORARY TABLE IF EXISTS ' . $db->prefixTable($table));
        }
    }

    private function money(string $amount): string
    {
        return number_format((float) $amount, 2, '.', '');
    }
}
