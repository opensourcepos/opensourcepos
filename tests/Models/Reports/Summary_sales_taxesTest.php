<?php

declare(strict_types=1);

namespace Tests\Models\Reports;

use App\Models\Reports\Summary_sales_taxes;
use App\Models\Sale;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;
use Config\OSPOS;
use Tests\Support\DatabaseBootstrapTrait;

final class Summary_sales_taxesTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $seedOnce    = true;
    protected $refresh     = false;
    protected $namespace   = 'App';

    private const SALE_TIME = '2001-01-15 12:00:00';
    private const STATE = 'Test State';
    private const COUNTY = 'Test County';

    private array $seededSaleIds = [];
    private array $jurisdictionIds = [];

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();

        parent::setUp();

        config(OSPOS::class)->update_settings();
        config(OSPOS::class)->settings['date_or_time_format'] = '';

        foreach ([self::STATE, self::COUNTY] as $authority) {
            $this->jurisdictionIds[$authority] = $this->createJurisdiction($authority);
        }
    }

    protected function tearDown(): void
    {
        $db = Database::connect();

        if ($this->seededSaleIds !== []) {
            $db->table('sales_taxes')->whereIn('sale_id', $this->seededSaleIds)->delete();
            $db->table('sales')->whereIn('sale_id', $this->seededSaleIds)->delete();
            $this->seededSaleIds = [];
        }

        if ($this->jurisdictionIds !== []) {
            $db->table('tax_jurisdictions')->whereIn('jurisdiction_id', array_values($this->jurisdictionIds))->delete();
            $this->jurisdictionIds = [];
        }

        parent::tearDown();
    }

    public function testGetData_ExcludesCancelledSales(): void
    {
        $this->createSale('300.00', COMPLETED, SALE_TYPE_POS);
        $this->createCancelledSale('40.00');

        $this->assertSame([self::STATE => '300.00'], $this->getTaxByAuthority());
    }

    public function testGetData_ExcludesQuotes(): void
    {
        $this->createSale('300.00', COMPLETED, SALE_TYPE_POS);
        $this->createSale('100.00', SUSPENDED, SALE_TYPE_QUOTE);

        $this->assertSame([self::STATE => '300.00'], $this->getTaxByAuthority());
    }

    public function testGetData_ExcludesWorkOrders(): void
    {
        $this->createSale('300.00', COMPLETED, SALE_TYPE_POS);
        $this->createSale('70.00', SUSPENDED, SALE_TYPE_WORK_ORDER);

        $this->assertSame([self::STATE => '300.00'], $this->getTaxByAuthority());
    }

    public function testGetData_ExcludesUncompletedSalesWithTimeFilter(): void
    {
        config(OSPOS::class)->settings['date_or_time_format'] = '1';
        $this->createSale('300.00', COMPLETED, SALE_TYPE_POS);
        $this->createCancelledSale('40.00');
        $this->createSale('100.00', SUSPENDED, SALE_TYPE_QUOTE);

        $this->assertSame(
            [self::STATE => '300.00'],
            $this->getTaxByAuthority('2001-01-15 11:00:00', '2001-01-15 13:00:00'),
        );
    }

    public function testGetData_SubtractsReturns(): void
    {
        $this->createSale('300.00', COMPLETED, SALE_TYPE_POS);
        $this->createSale('-25.00', COMPLETED, SALE_TYPE_RETURN);

        $this->assertSame([self::STATE => '275.00'], $this->getTaxByAuthority());
    }

    public function testGetData_SumsCompletedSalesPerAuthority(): void
    {
        $this->createSale('120.00', COMPLETED, SALE_TYPE_POS);
        $this->createSale('80.00', COMPLETED, SALE_TYPE_INVOICE);
        $this->createSale('45.00', COMPLETED, SALE_TYPE_POS, self::COUNTY);

        $this->assertSame([self::COUNTY => '45.00', self::STATE => '200.00'], $this->getTaxByAuthority());
    }

    private function createJurisdiction(string $authority): int
    {
        $db = Database::connect();

        $db->table('tax_jurisdictions')->insert([
            'jurisdiction_name'   => $authority,
            'tax_group'           => $authority,
            'tax_type'            => 1,
            'reporting_authority' => $authority,
        ]);

        return (int) $db->insertID();
    }

    private function createSale(string $taxAmount, int $saleStatus, int $saleType, string $authority = self::STATE): int
    {
        $db = Database::connect();

        $db->table('sales')->insert([
            'sale_time'   => self::SALE_TIME,
            'customer_id' => null,
            'employee_id' => 1,
            'comment'     => '',
            'sale_status' => $saleStatus,
            'sale_type'   => $saleType,
        ]);
        $saleId                = (int) $db->insertID();
        $this->seededSaleIds[] = $saleId;

        $db->table('sales_taxes')->insert([
            'sale_id'         => $saleId,
            'jurisdiction_id' => $this->jurisdictionIds[$authority],
            'tax_type'        => 1,
            'tax_group'       => $authority,
            'sale_tax_basis'  => bcmul($taxAmount, '10', 2),
            'sale_tax_amount' => $taxAmount,
            'name'            => 'Sales Tax',
            'tax_rate'        => '10.0000',
        ]);

        return $saleId;
    }

    private function createCancelledSale(string $taxAmount): void
    {
        $saleId = $this->createSale($taxAmount, COMPLETED, SALE_TYPE_POS);

        $this->assertTrue(model(Sale::class)->delete($saleId, false, false));
    }

    /**
     * @return array<string, string> tax per reporting authority
     */
    private function getTaxByAuthority(string $startDate = '2001-01-01', string $endDate = '2001-01-31'): array
    {
        $rows = (new Summary_sales_taxes())->getData([
            'start_date'  => $startDate,
            'end_date'    => $endDate,
            'location_id' => 'all',
            'sale_type'   => 'complete',
        ]);

        $taxes = array_column($rows, 'tax', 'reporting_authority');
        ksort($taxes);

        return array_map(static fn ($tax): string => number_format((float) $tax, 2, '.', ''), $taxes);
    }
}
