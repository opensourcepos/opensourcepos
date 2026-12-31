<?php

namespace Tests\Support;

use App\Models\Sale;
use Config\Database;

trait SaleFixtureTrait
{
    protected const SALE_FIXTURE_TIME = '2001-01-15 12:00:00';

    /** @var list<int> */
    private array $fixtureSaleIds = [];

    /**
     * Inserts a minimal completed sale row directly, bypassing Sale::save_value()
     * (which requires a full cart/inventory/tax pipeline unrelated to authorization
     * checks). Sale::get_info() inner-joins sales_items, so a matching item/
     * sales_items row is required for the sale to be found.
     */
    protected function createSale(int $employeeId): int
    {
        $unique = uniqid();
        $db = Database::connect();

        $db->table('items')->insert([
            'name'        => "Test Item {$unique}",
            'category'    => 'Test',
            'description' => 'Test item',
            'cost_price'  => 1,
            'unit_price'  => 1,
            'item_number' => "TEST-{$unique}",
        ]);
        $itemId = (int) $db->insertID();

        $db->table('sales')->insert([
            'sale_time'      => date('Y-m-d H:i:s'),
            'customer_id'    => null,
            'employee_id'    => $employeeId,
            'comment'        => 'test sale',
            'invoice_number' => null,
        ]);
        $saleId = (int) $db->insertID();

        $db->table('sales_items')->insert([
            'sale_id'            => $saleId,
            'item_id'            => $itemId,
            'line'               => 1,
            'quantity_purchased' => 1,
            'item_cost_price'    => 1,
            'item_unit_price'    => 1,
            'item_location'      => 1,
        ]);

        return $saleId;
    }

    /**
     * Same as createSale(), but flips the sale to SUSPENDED afterward so
     * postUnsuspend's status check can be exercised.
     */
    protected function createSuspendedSale(int $employeeId): int
    {
        $saleId = $this->createSale($employeeId);

        model(Sale::class)->update_sale_status($saleId, SUSPENDED);

        return $saleId;
    }

    protected function createSalePayment(int $saleId, int $employeeId, string $paymentType, float $amount): int
    {
        $db = Database::connect();

        $db->table('sales_payments')->insert([
            'sale_id'         => $saleId,
            'payment_type'    => $paymentType,
            'payment_amount'  => $amount,
            'cash_refund'     => 0,
            'cash_adjustment' => 0,
            'employee_id'     => $employeeId,
            'payment_time'    => date('Y-m-d H:i:s'),
            'reference_code'  => '',
        ]);

        return (int) $db->insertID();
    }

    /**
     * Inserts a sale with explicit lines, payments and line taxes at SALE_FIXTURE_TIME.
     *
     * @param array<int, array<string, mixed>> $lines    sales_items columns keyed by line number, plus an optional 'tax' (item_tax_amount) and 'tax_type'
     * @param array<string, string>            $payments payment amount keyed by payment type; the Sales.cash_adjustment type is flagged as the cash adjustment
     * @param array<string, mixed>             $sale     sales columns to override
     */
    protected function createSaleWithLines(array $lines, array $payments, array $sale = []): int
    {
        $db = Database::connect();

        $db->table('sales')->insert($sale + [
            'sale_time'   => self::SALE_FIXTURE_TIME,
            'customer_id' => null,
            'employee_id' => 1,
            'comment'     => '',
            'sale_status' => COMPLETED,
            'sale_type'   => SALE_TYPE_POS,
        ]);
        $saleId                 = (int) $db->insertID();
        $this->fixtureSaleIds[] = $saleId;

        foreach ($lines as $line => $columns) {
            $tax     = $columns['tax'] ?? null;
            $taxType = $columns['tax_type'] ?? 0;
            unset($columns['tax'], $columns['tax_type']);

            $db->table('sales_items')->insert($columns + [
                'sale_id'            => $saleId,
                'line'               => $line,
                'description'        => '',
                'serialnumber'       => '',
                'quantity_purchased' => '1',
                'item_cost_price'    => '1.00',
                'discount'           => '0.00',
                'discount_type'      => FIXED,
                'item_location'      => 1,
                'print_option'       => PRINT_YES,
            ]);

            if ($tax !== null) {
                $db->table('sales_items_taxes')->insert([
                    'sale_id'         => $saleId,
                    'item_id'         => $columns['item_id'],
                    'line'            => $line,
                    'name'            => 'VAT',
                    'percent'         => '7.0000',
                    'tax_type'        => $taxType,
                    'item_tax_amount' => $tax,
                ]);
            }
        }

        foreach ($payments as $paymentType => $amount) {
            $db->table('sales_payments')->insert([
                'sale_id'         => $saleId,
                'payment_type'    => $paymentType,
                'payment_amount'  => $amount,
                'cash_refund'     => '0.00',
                'cash_adjustment' => $paymentType === lang('Sales.cash_adjustment') ? CASH_ADJUSTMENT_TRUE : CASH_ADJUSTMENT_FALSE,
                'employee_id'     => 1,
                'reference_code'  => '',
            ]);
        }

        return $saleId;
    }

    protected function deleteSalesWithLines(): void
    {
        if ($this->fixtureSaleIds === []) {
            return;
        }

        foreach (['sales_items_taxes', 'sales_payments', 'sales_items', 'sales'] as $table) {
            Database::connect()->table($table)->whereIn('sale_id', $this->fixtureSaleIds)->delete();
        }

        $this->fixtureSaleIds = [];
    }

    /**
     * The sale and report models create these with IF NOT EXISTS on the shared
     * connection, so a second query in the same test run would read stale rows.
     */
    protected function dropSaleTempTables(): void
    {
        $db = Database::connect();

        foreach (['sales_items_taxes_temp', 'sales_payments_temp', 'sales_search_payments_temp', 'sales_report_payments_temp', 'sales_items_temp'] as $table) {
            $db->query('DROP TEMPORARY TABLE IF EXISTS ' . $db->prefixTable($table));
        }
    }
}
