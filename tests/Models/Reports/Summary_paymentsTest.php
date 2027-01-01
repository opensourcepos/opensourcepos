<?php

declare(strict_types=1);

namespace Tests\Models\Reports;

use App\Models\Reports\Summary_payments;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;
use Config\OSPOS;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\ItemFixtureTrait;
use Tests\Support\SaleFixtureTrait;

final class Summary_paymentsTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use ItemFixtureTrait;
    use SaleFixtureTrait;

    private const INPUTS = [
        'start_date'  => '2001-01-01',
        'end_date'    => '2001-01-31',
        'location_id' => 'all',
        'sale_type'   => 'all',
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
        $this->dropTempTables();
    }

    protected function tearDown(): void
    {
        $this->deleteSalesWithLines();
        $this->dropTempTables();

        parent::tearDown();
    }

    public function testGetData_RoundsTheFixedDiscountOfALine(): void
    {
        $this->createSaleWithFixedDiscount();

        $row = model(Summary_payments::class)->getData(self::INPUTS)[0];

        $this->assertSame('14.62', $this->money($row['trans_amount']));
        $this->assertSame('0.00', $this->money($row['trans_due']));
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
