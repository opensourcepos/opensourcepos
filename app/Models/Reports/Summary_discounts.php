<?php

namespace App\Models\Reports;

use Config\OSPOS;

class Summary_discounts extends Summary_report
{
    /**
     * @return array[]
     */
    protected function _get_data_columns(): array
    {
        return [
            ['discount' => lang('Reports.discount'), 'sorter' => 'number_sorter'],
            ['count'    => lang('Reports.count')],
            ['total'    => lang('Reports.total')],
        ];
    }

    public function getData(array $inputs): array
    {
        $config   = config(OSPOS::class)->settings;
        $decimals = totals_decimals();
        // Match Sale_lib::get_item_discount(): bcmath truncates each step to the
        // bcscale() set in Load_config, then the line is rounded half up.
        $scale   = max(2, totals_decimals() + tax_decimals());
        $builder = $this->db->table('sales_items AS sales_items');

        if ($inputs['discount_type'] == FIXED) {
            $currencySymbol = $this->db->escape($config['currency_symbol']);
            $lineDiscount   = 'TRUNCATE(sales_items.quantity_purchased * sales_items.discount, ' . $scale . ')';
            $builder->select('SUM(ROUND(' . $lineDiscount . ', ' . $decimals . ')) AS total, MAX(CONCAT(' . $currencySymbol . ', sales_items.discount)) AS discount, count(*) AS count');
            $builder->where('discount_type', FIXED);
        } elseif ($inputs['discount_type'] == PERCENT) {
            $lineTotal    = 'TRUNCATE(sales_items.quantity_purchased * sales_items.item_unit_price, ' . $scale . ')';
            $rate         = 'TRUNCATE(sales_items.discount / 100, ' . $scale . ')';
            $lineDiscount = 'TRUNCATE(' . $lineTotal . ' * ' . $rate . ', ' . $scale . ')';
            $builder->select('SUM(ROUND(' . $lineDiscount . ', ' . $decimals . ')) AS total, MAX(CONCAT(sales_items.discount, "%")) AS discount, count(*) AS count');
            $builder->where('discount_type', PERCENT);
        }

        $builder->where('discount >', 0);
        $builder->groupBy('sales_items.discount');
        $builder->orderBy('sales_items.discount');

        $builder->join('sales AS sales', 'sales_items.sale_id = sales.sale_id', 'inner');

        $this->_where($inputs, $builder);

        return $builder->get()->getResultArray();
    }
}
