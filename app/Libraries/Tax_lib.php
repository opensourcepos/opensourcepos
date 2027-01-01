<?php

namespace App\Libraries;

use App\Libraries\Sale_lib;
use App\Models\Customer;
use App\Models\Enums\Rounding_mode;
use App\Models\Item_taxes;
use App\Models\Sale;
use App\Models\Tax;
use App\Models\Tax_category;
use App\Models\Tax_code;
use App\Models\Tax_jurisdiction;
use Config\OSPOS;

/**
 * Tax library
 *
 * Library with utilities to manage taxes
 */
class Tax_lib
{
    public const TAX_TYPE_EXCLUDED = '1';
    public const TAX_TYPE_INCLUDED = '0';

    /**
     * Tax rates have 4 decimals, so rate / 100 needs 6. The bcscale() of the settings can be 2, that would cut 8.25% to 8%
     */
    public const TAX_SCALE = 12;

    private readonly Sale_lib $sale_lib;
    private readonly Customer $customer;
    private readonly Item_taxes $itemTaxes;
    private readonly Sale $sale;
    private readonly Tax $tax;
    private readonly Tax_category $tax_category;
    private readonly Tax_code $tax_code;
    private readonly Tax_jurisdiction $tax_jurisdiction;
    private readonly array $config;

    public function __construct()
    {
        $this->sale_lib = new Sale_lib();

        $this->customer = model(Customer::class);
        $this->itemTaxes = model(Item_taxes::class);
        $this->sale = model(Sale::class);
        $this->tax = model(Tax::class);
        $this->tax_category = model(Tax_category::class);
        $this->tax_code = model(Tax_code::class);
        $this->tax_jurisdiction = model(Tax_jurisdiction::class);
        $this->config = config(OSPOS::class)->settings;
    }

    /**
     * @return array<int, mixed>
     */
    public function get_tax_types(): array
    {
        return [
            self::TAX_TYPE_EXCLUDED => lang('Taxes.tax_excluded'),
            self::TAX_TYPE_INCLUDED => lang('Taxes.tax_included'),
        ];
    }

    /**
     * Compute the tax basis and returns the tax amount
     */
    public function get_item_sales_tax(string $quantity, string $price, string $discount, int $discount_type, string $tax_percentage, int $roundingCode): string
    {
        $decimals = tax_decimals();

        // The tax basis should be returned to the currency scale
        $taxBasis = $this->sale_lib->get_item_total($quantity, $price, $discount, $discount_type, true);

        return $this->get_tax_for_amount($taxBasis, $tax_percentage, $roundingCode, $decimals);
    }

    /**
     * Computes the item level sales tax amount for a given tax basis
     */
    public function get_tax_for_amount(string $taxBasis, string $tax_percentage, int $rounding_mode, int $decimals): string
    {
        $taxAmount = bcmul($taxBasis, bcdiv($tax_percentage, '100', self::TAX_SCALE), self::TAX_SCALE);

        return rounding_mode::round_number($rounding_mode, $taxAmount, $decimals);
    }

    /**
     * Compute taxes for all items in the cart
     */
    public function get_taxes(array &$cart, int $saleId = -1): array
    {
        $registerMode = $this->sale_lib->get_mode();
        $taxDecimals = tax_decimals();
        $customerId = $this->sale_lib->get_customer();
        $customerInfo = $this->customer->getInfo($customerId);
        $taxes = [];
        $itemTaxes = [];

        // Charge sales tax if customer is not selected (walk-in) or customer is flagged as taxable
        if ($customerId === -1 || $customerInfo->taxable) {
            foreach ($cart as $line => $item) {
                $taxed = false;

                if (!$this->config['use_destination_based_tax']) {
                    // Start of current Base System tax calculations

                    if ($saleId === -1) {
                        $taxInfo = $this->itemTaxes->get_info($item['item_id']);
                    } else {
                        $taxInfo = $this->sale->get_sales_item_taxes($saleId, $item['item_id']);
                    }

                    $taxGroupSequence = 0;
                    $cascadeLevel = 0;
                    $cascadeBasisLevel = 0;

                    foreach ($taxInfo as $tax) {
                        // This computes tax for each line item and adds it to the tax type total
                        $taxBasis = $this->sale_lib->get_item_total($item['quantity'], $item['price'], $item['discount'], $item['discount_type'], true);

                        if ($this->config['tax_included']) {
                            $taxType = self::TAX_TYPE_INCLUDED;
                            $taxAmount = $this->get_included_tax($item['quantity'], $item['price'], $item['discount'], $item['discount_type'], $tax['percent'], $taxDecimals, Rounding_mode::HALF_UP);
                        } else {
                            $taxType = self::TAX_TYPE_EXCLUDED;
                            $taxAmount = $this->get_tax_for_amount($taxBasis, $tax['percent'], Rounding_mode::HALF_UP, $taxDecimals);
                        }

                        if ($taxAmount != 0) {
                            $taxGroupSequence++;
                            $this->update_taxes($taxes, $taxType, $tax['name'], $tax['percent'], $taxBasis, $taxAmount, $taxGroupSequence, Rounding_mode::HALF_UP, -1, $tax['name']);
                            $taxGroupSequence += 1;
                            $taxed = true;
                        }

                        $itemsTaxesDetail = [];
                        $itemsTaxesDetail['item_id'] = $item['item_id'];
                        $itemsTaxesDetail['line'] = $item['line'];
                        $itemsTaxesDetail['name'] = $tax['name'];
                        $itemsTaxesDetail['percent'] = $tax['percent'];
                        $itemsTaxesDetail['tax_type'] = $taxType;
                        $itemsTaxesDetail['rounding_code'] = Rounding_mode::HALF_UP;
                        $itemsTaxesDetail['cascade_sequence'] = 0;
                        $itemsTaxesDetail['item_tax_amount'] = $this->roundItemTax($taxAmount);
                        $itemsTaxesDetail['sales_tax_code_id'] = null;
                        $itemsTaxesDetail['jurisdiction_id'] = null;
                        $itemsTaxesDetail['tax_category_id'] = null;

                        $itemTaxes[] = $itemsTaxesDetail;
                    }
                } else {
                    // Start of destination based tax calculations
                    if ($item['tax_category_id'] == null) {
                        $item['tax_category_id'] = $this->config['default_tax_category'];
                    }

                    $taxed = $this->apply_destination_tax($item, $customerInfo->city, $customerInfo->state, $customerInfo->sales_tax_code_id, $registerMode, 0, $taxes, $itemTaxes, $item['line']);
                }

                if ($taxed) {
                    $cart[$line]['taxed_flag'] = lang('Sales.taxed_ind');
                } else {
                    $cart[$line]['taxed_flag'] = lang('Sales.nontaxed_ind');
                }
            }
            $this->round_taxes($taxes);
        }

        $taxDetails = [];
        $taxDetails[0] = $taxes;
        $taxDetails[1] = $itemTaxes;

        return $taxDetails;
    }

    public function get_included_tax(string $quantity, string $price, string $discount_percentage, int $discount_type, string $tax_percentage, $tax_decimal, $roundingCode): string
    {
        $item_total = $this->sale_lib->get_item_total($quantity, $price, $discount_percentage, $discount_type, true);
        $tax_fraction = bcdiv(bcadd('100', $tax_percentage, self::TAX_SCALE), '100', self::TAX_SCALE);
        $price_tax_excl = bcdiv($item_total, $tax_fraction, self::TAX_SCALE);

        // Not rounded here, round_taxes() rounds the sum
        return bcsub($item_total, $price_tax_excl, self::TAX_SCALE);
    }

    /**
     * The tax amount of a line is stored with 4 decimals
     */
    private function roundItemTax(string $taxAmount): string
    {
        return Rounding_mode::round_number(Rounding_mode::HALF_UP, (float) $taxAmount, 4);
    }

    /**
     * Updates the sales_tax array which is later saved to the `sales_taxes` table and used for printing taxes on receipts and invoices
     * @param array<string, mixed> $taxes
     */
    public function update_taxes(array &$taxes, string $taxType, string $tax_group, string $taxRate, string $taxBasis, string $item_tax_amount, int $taxGroupSequence, int $roundingCode, int $saleId, string $name = '', ?int $taxCodeId = null, ?int $jurisdiction_id = null, ?int $tax_category_id = null): void
    {
        $tax_group_index = $this->clean('X' . (float)$taxRate . '% ' . $tax_group);

        if (!array_key_exists($tax_group_index, $taxes)) {
            $insertkey = $tax_group_index;

            $tax = [
                $insertkey => [
                    'sale_id'           => $saleId,
                    'tax_type'          => $taxType,
                    'tax_group'         => $tax_group,
                    'sale_tax_basis'    => $taxBasis,
                    'sale_tax_amount'   => $item_tax_amount,
                    'print_sequence'    => $taxGroupSequence,
                    'name'              => $name,
                    'tax_rate'          => $taxRate,
                    'sales_tax_code_id' => $taxCodeId,
                    'jurisdiction_id'   => $jurisdiction_id,
                    'tax_category_id'   => $tax_category_id,
                    'rounding_code'     => $roundingCode,
                ],
            ];

            // Add to existing array
            $taxes += $tax;
        } else {
            // The basis is accumulated at the maximum configurable scale value of 4. The tax keeps all its decimals,
            // round_taxes() would otherwise round included tax a second time
            $taxes[$tax_group_index]['sale_tax_basis'] = bcadd($taxes[$tax_group_index]['sale_tax_basis'], $taxBasis, 4);
            $taxes[$tax_group_index]['sale_tax_amount'] = bcadd($taxes[$tax_group_index]['sale_tax_amount'], $item_tax_amount, self::TAX_SCALE);
        }
    }

    /**
     * If invoice taxing (as opposed to invoice_item_taxing) rules apply then recalculate the sales tax after tax group totals are final
     * This is currently used ONLY for the original sales tax migration.
     */
    public function apply_invoice_taxing(array &$taxes): void
    {
        if ($taxes !== []) {
            $sort = [];
            foreach ($taxes as $k => $v) {
                $sort['print_sequence'][$k] = $v['print_sequence'];
            }
            array_multisort($sort['print_sequence'], SORT_ASC, $taxes);
        }

        $decimals = totals_decimals();

        foreach ($taxes as $rowNumber => $tax) {
            $taxes[$rowNumber]['sale_tax_amount'] = $this->get_tax_for_amount($tax['sale_tax_basis'], $tax['tax_rate'], $tax['rounding_code'], $decimals);
        }
    }

    /**
     * Apply rounding rules to the accumulated sales tax amounts
     */
    public function round_taxes(array &$taxes): void
    {
        if ($taxes !== []) {
            $sort = [];
            foreach ($taxes as $k => $v) {
                $sort['print_sequence'][$k] = $v['print_sequence'];
            }
            array_multisort($sort['print_sequence'], SORT_ASC, $taxes);
        }

        // If tax included then round decimal to tax decimals, otherwise round it to currency_decimals
        if ($this->config['tax_included']) {
            $decimals = tax_decimals();
        } else {
            $decimals = totals_decimals();
        }

        foreach ($taxes as $rowNumber => $salesTax) {
            $taxAmount = $salesTax['sale_tax_amount'];
            $roundingCode = $salesTax['rounding_code'];
            $rounded_tax_amount = $taxAmount;

            if ($roundingCode == Rounding_mode::HALF_UP) {
                $rounded_tax_amount = round($taxAmount, $decimals, PHP_ROUND_HALF_UP);
            } elseif ($roundingCode == Rounding_mode::HALF_DOWN) {
                $rounded_tax_amount = round($taxAmount, $decimals, PHP_ROUND_HALF_DOWN);
            } elseif ($roundingCode == Rounding_mode::HALF_EVEN) {
                $rounded_tax_amount = round($taxAmount, $decimals, PHP_ROUND_HALF_EVEN);
            } elseif ($roundingCode == Rounding_mode::HALF_ODD) {
                $rounded_tax_amount = round($taxAmount, $decimals, PHP_ROUND_HALF_UP);
            } elseif ($roundingCode == Rounding_mode::ROUND_UP) {
                $fig = (int)str_pad('1', $decimals, '0');
                $rounded_tax_amount = ceil($taxAmount * $fig) / $fig;
            } elseif ($roundingCode == Rounding_mode::ROUND_DOWN) {
                $fig = (int)str_pad('1', $decimals, '0');
                $rounded_tax_amount = floor($taxAmount * $fig) / $fig;
            } elseif ($roundingCode == Rounding_mode::HALF_FIVE) {
                $rounded_tax_amount = round($taxAmount / 5) * 5;
            }

            $taxes[$rowNumber]['sale_tax_amount'] = $rounded_tax_amount;
        }
    }

    /**
     * Determine the applicable tax code and then determine the tax amount to be applied.
     * If a tax amount was identified then accumulate into the sales_taxes array
     * @param array<string, mixed> $item
     */
    public function apply_destination_tax(array &$item, string $city, string $state, int $salesTaxCodeId, string $registerMode, int $saleId, array &$taxes, array &$itemTaxes, int $line): bool
    {
        $taxed = false;

        $taxCodeId = $this->get_applicable_tax_code($registerMode, $city, $state, $salesTaxCodeId);

        // If tax code cannot be determined or the price is zero then skip this item
        if ($taxCodeId !== -1 && $item['price'] != 0) {
            $taxDecimals = tax_decimals();

            $taxDefinition = $this->tax->get_taxes($taxCodeId, $item['tax_category_id']);

            // The tax basis should be returned to the currency scale
            $taxBasis = $this->sale_lib->get_item_total($item['quantity'], $item['price'], $item['discount'], $item['discount_type'], true);

            $row = 0;

            $lastCascadeSequence = 0;
            $cascadeTaxAmount = '0.0';

            foreach ($taxDefinition as $tax) {
                $cascadeSequence = $tax['cascade_sequence'];
                if ($cascadeSequence != $lastCascadeSequence) {
                    $lastCascadeSequence = $cascadeSequence;
                    $taxBasis = bcadd($taxBasis, $cascadeTaxAmount);
                }

                $taxRate = $tax['tax_rate'];
                $roundingCode = $tax['tax_rounding_code'];

                // This computes tax for each line item and adds it to the tax type total
                $taxType = $tax['tax_type'];

                if ($taxType == self::TAX_TYPE_INCLUDED) {
                    $taxAmount = $this->get_included_tax($item['quantity'], $item['price'], $item['discount'], $item['discount_type'], $taxRate, $taxDecimals, $roundingCode);
                } else {
                    $taxAmount = $this->get_tax_for_amount($taxBasis, $taxRate, $roundingCode, $taxDecimals);
                    $cascadeTaxAmount = bcadd($cascadeTaxAmount, $taxAmount);
                }

                if ($taxAmount != 0) {
                    $taxed = true;
                    $this->update_taxes($taxes, $taxType, $tax['tax_group'], $taxRate, $taxBasis, $taxAmount, $tax['tax_group_sequence'], $roundingCode, $saleId, $tax['tax_group'], $taxCodeId, $tax['rate_jurisdiction_id'], $item['tax_category_id']);
                }

                $itemTaxesDetail = [];
                $itemTaxesDetail['line'] = $line;
                $itemTaxesDetail['item_id'] = $item['item_id'];
                $itemTaxesDetail['name'] = $tax['tax_group'];
                $itemTaxesDetail['percent'] = $tax['tax_rate'];
                $itemTaxesDetail['tax_type'] = $taxType;
                $itemTaxesDetail['rounding_code'] = $roundingCode;
                $itemTaxesDetail['cascade_sequence'] = $cascadeSequence;
                $itemTaxesDetail['item_tax_amount'] = $this->roundItemTax($taxAmount);
                $itemTaxesDetail['sales_tax_code_id'] = $taxCodeId;
                $itemTaxesDetail['jurisdiction_id'] = $tax['rate_jurisdiction_id'];
                $itemTaxesDetail['tax_category_id'] = $tax['rate_tax_category_id'];
                $itemTaxesDetail['tax_group_sequence'] = $tax['tax_group_sequence'];

                $itemTaxes[] = $itemTaxesDetail;
            }
        }

        return $taxed;
    }

    public function get_applicable_tax_code(string $registerMode, string $city, string $state, int $salesTaxCodeId): int
    {
        if ($registerMode === 'sale') {
            $salesTaxCodeId = $this->config['default_tax_code']; // Overrides customer assigned code
        } else {
            if ($salesTaxCodeId == null || $salesTaxCodeId === 0) {
                $salesTaxCodeId = $this->tax_code->get_sales_tax_code($city, $state);

                if ($salesTaxCodeId == null || $salesTaxCodeId == 0) {
                    $salesTaxCodeId = $this->config['default_tax_code']; // Overrides customer assigned code
                }
            }
        }

        return $salesTaxCodeId;
    }

    public function clean(string $string): string
    {
        $string = str_replace(' ', '-', $string); // Replaces all spaces with hyphens.

        return preg_replace('/[^A-Za-z0-9\-]/', '', $string); // Removes special chars.
    }

    public function get_tax_code_options(): array
    {
        $tax_codes = $this->tax_code->get_all()->getResultArray();
        $tax_code_options = [];
        $tax_code_options[''] = '';

        foreach ($tax_codes as $tax_code) {
            $a = $tax_code['tax_code_id'];
            $b = $tax_code['tax_code_name'];
            $tax_code_options[$a] = $b;
        }

        return $tax_code_options;
    }

    public function get_tax_jurisdiction_options(): array
    {
        $tax_jurisdictions = $this->tax_jurisdiction->get_all()->getResultArray();
        $tax_jurisdiction_options = [];
        $tax_jurisdiction_options[0] = '';

        foreach ($tax_jurisdictions as $tax_jurisdiction) {
            $a = $tax_jurisdiction['jurisdiction_id'];
            $b = $tax_jurisdiction['jurisdiction_name'];
            $tax_jurisdiction_options[$a] = $b;
        }

        return $tax_jurisdiction_options;
    }

    public function get_tax_category_options(): array
    {
        $tax_categories = $this->tax_category->get_all()->getResultArray();
        $tax_category_options = [];
        $tax_category_options[0] = '';

        foreach ($tax_categories as $tax_category) {
            $a = $tax_category['tax_category_id'];
            $b = $tax_category['tax_category'];

            $tax_category_options[$a] = $b;
        }

        return $tax_category_options;
    }

    public function get_tax_type_options(string $selectedTaxType): string
    {
        $selected = 'selected=\"selected\" ';

        $s1 = '';
        $s2 = '';

        if ($selectedTaxType === self::TAX_TYPE_EXCLUDED) {
            $s1 = $selected;
        } elseif ($selectedTaxType === self::TAX_TYPE_INCLUDED) {
            $s2 = $selected;
        }

        return '<option value=\"' . self::TAX_TYPE_EXCLUDED . '\" ' . $s1 . '> ' . lang('Taxes.sales_tax') . '</option>'
            . '<option value=\"' . self::TAX_TYPE_INCLUDED . '\" ' . $s2 . '> ' . lang('Taxes.vat_tax') . '</option>';
    }
}
