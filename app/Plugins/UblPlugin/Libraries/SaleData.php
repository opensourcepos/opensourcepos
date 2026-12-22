<?php

declare(strict_types=1);

namespace App\Plugins\UblPlugin\Libraries;

use App\Libraries\Barcode_lib;
use App\Libraries\Email_lib;
use App\Libraries\Sale_lib;
use App\Libraries\Tax_lib;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Sale;
use App\Models\Stock_location;
use Config\OSPOS;

/**
 * Assembles the sale data the UBL generator and PDF renderer need for a historical sale.
 *
 * `Sales::_load_sale_data()` is private, so this mirrors the subset of it the
 * generator and invoice_email.php view consume. Loading a sale into the register
 * cart mutates session state, so the operator's in-progress sale is snapshotted
 * and restored around every build — the same approach the WhatsApp plugin's
 * SaleDocument uses.
 */
class SaleData
{
    private const REGISTER_SESSION_KEYS = [
        'cash_adjustment_amount',
        'cash_mode',
        'cash_rounding',
        'dinner_table',
        'payment_type',
        'return_original_sale_id',
        'sale_id',
        'sale_type',
        'sales_cart',
        'sales_comment',
        'sales_customer',
        'sales_email_receipt',
        'sales_employee',
        'sales_giftcard_remainder',
        'sales_invoice_number',
        'sales_location',
        'sales_mode',
        'sales_payments',
        'sales_price_work_orders',
        'sales_print_after_sale',
        'sales_quote_number',
        'sales_rewards_remainder',
        'sales_work_order_number',
        'suspended_id',
    ];

    private readonly array $config;

    public function __construct()
    {
        $this->config = config(OSPOS::class)->settings;
    }

    /**
     * @return array|null Null when the sale does not exist.
     */
    public function build(int $saleId): ?array
    {
        $register = $this->snapshotRegister();

        try {
            return $this->buildData($saleId);
        } finally {
            $this->restoreRegister($register);
        }
    }

    private function buildData(int $saleId): ?array
    {
        $saleModel = model(Sale::class);
        $saleLib   = new Sale_lib();
        $taxLib    = new Tax_lib();

        $saleInfo = $saleModel->getInfo($saleId)->getRowArray();

        if ($saleInfo === null) {
            return null;
        }

        $saleLib->clear_all();
        $saleLib->copy_entire_sale($saleId);

        $cart = $saleLib->get_cart();

        $data = [
            'cash_rounding'         => $saleLib->reset_cash_rounding(),
            'cart'                  => $cart,
            'payments'              => $saleLib->getPayments(),
            'selected_payment_type' => $saleLib->get_payment_type(),
            'item_taxes'            => $this->buildItemTaxes($saleId, $cart),
            'taxes'                 => $saleModel->get_sales_taxes($saleId),
            'tax_included'          => (bool) $this->config['tax_included'],
            'currency_code'         => CountryMapper::getCurrency(CountryMapper::getCode((string) ($this->config['country'] ?? ''))),
            'transaction_time'      => to_datetime(strtotime((string) $saleInfo['sale_time'])),
            'transaction_date'      => to_date(strtotime((string) $saleInfo['sale_time'])),
            'show_stock_locations'  => model(Stock_location::class)->showLocations('sales'),
            'include_hsn'           => (bool) $this->config['include_hsn'],
            'discount'              => $saleLib->get_discount(),
            'invoice_number'        => (string) ($saleInfo['invoice_number'] ?? ''),
            'quote_number'          => (string) ($saleInfo['quote_number'] ?? ''),
            'sale_status'           => (string) ($saleInfo['sale_status'] ?? ''),
            'comments'              => (string) ($saleInfo['comment'] ?? ''),
            'config'                => $this->config,
        ];

        if ($data['invoice_number'] === '') {
            $data['invoice_number'] = (string) $saleId;
        }

        $taxDetails                   = $taxLib->get_taxes($cart, $saleId);
        $totals                       = $saleLib->get_totals($taxDetails[0]);
        $session                      = session();
        $session->set('cash_adjustment_amount', $totals['cash_adjustment_amount']);

        $data['subtotal']             = $totals['subtotal'];
        $data['payments_total']       = $totals['payment_total'];
        $data['payments_cover_total'] = $totals['payments_cover_total'];
        $data['cash_mode']            = $session->get('cash_mode');
        $data['prediscount_subtotal'] = $totals['prediscount_subtotal'];
        $data['cash_total']           = $totals['cash_total'];
        $data['non_cash_total']       = $totals['total'];
        $data['cash_amount_due']      = $totals['cash_amount_due'];
        $data['non_cash_amount_due']  = $totals['amount_due'];

        if ($data['cash_mode'] && ($data['selected_payment_type'] === lang('Sales.cash') || $data['payments_total'] > 0)) {
            $data['total']      = $totals['cash_total'];
            $data['amount_due'] = $totals['cash_amount_due'];
        } else {
            $data['total']      = $totals['total'];
            $data['amount_due'] = $totals['amount_due'];
        }

        $data['amount_change'] = $data['amount_due'] * -1;

        $employeeInfo     = model(Employee::class)->getInfo($saleLib->get_employee());
        $data['employee'] = $employeeInfo->first_name . ' ' . mb_substr($employeeInfo->last_name, 0, 1);

        $this->loadCustomer($saleLib->get_customer(), $data);

        $data['sale_id_num']    = $saleId;
        $data['sale_id']        = 'POS ' . $saleId;
        $data['work_order_number'] = $saleModel->get_work_order_number($saleId);

        $data['company_info'] = implode("\n", [$this->config['address'], $this->config['phone']]);

        if ($this->config['account_number']) {
            $data['company_info'] .= "\n" . lang('Sales.account_number') . ': ' . $this->config['account_number'];
        }

        if ($this->config['tax_id'] !== '') {
            $data['company_info'] .= "\n" . lang('Sales.tax_id') . ': ' . $this->config['tax_id'];
        }

        $emailLib                  = new Email_lib();
        $data['mimetype']          = $emailLib->getLogoMimeType();
        $data['img_tag']           = $emailLib->buildLogoImgTag();
        $data['barcode']           = (new Barcode_lib())->generate_receipt_barcode($data['sale_id']);
        $data['print_after_sale']  = false;
        $data['price_work_orders'] = false;

        return $data;
    }

    /**
     * Maps each cart item_id to its taxes so the generator can pick the primary
     * (first) tax rate per line.
     */
    private function buildItemTaxes(int $saleId, array $cart): array
    {
        $saleModel = model(Sale::class);
        $itemTaxes = [];

        foreach ($cart as $item) {
            $itemId = (int) ($item['item_id'] ?? 0);

            if ($itemId === 0 || isset($itemTaxes[$itemId])) {
                continue;
            }

            $itemTaxes[$itemId] = $saleModel->get_sales_item_taxes($saleId, $itemId);
        }

        return $itemTaxes;
    }

    private function loadCustomer(int $customerId, array &$data): void
    {
        $data['customer_object'] = null;

        if ($customerId === NEW_ENTRY || $customerId === 0) {
            return;
        }

        $customerInfo = model(Customer::class)->getInfo($customerId);

        $data['customer_object'] = $customerInfo;
        $data['customer_id']     = $customerId;
        $data['customer']        = !empty($customerInfo->company_name)
            ? $customerInfo->company_name
            : $customerInfo->first_name . ' ' . $customerInfo->last_name;
        $data['first_name']           = $customerInfo->first_name;
        $data['last_name']            = $customerInfo->last_name;
        $data['customer_email']       = $customerInfo->email;
        $data['customer_phone']       = $customerInfo->phone_number;
        $data['customer_address']     = $customerInfo->address_1;
        $data['customer_location']    = !empty($customerInfo->zip) || !empty($customerInfo->city)
            ? $customerInfo->zip . ' ' . $customerInfo->city . "\n" . $customerInfo->state
            : '';
        $data['customer_account_number'] = $customerInfo->account_number;
        $data['customer_discount']       = $customerInfo->discount;
        $data['customer_discount_type']  = $customerInfo->discount_type;

        $data['customer_info'] = implode("\n", [
            $data['customer'],
            $data['customer_address'],
            $data['customer_location'],
        ]);

        if ($data['customer_account_number']) {
            $data['customer_info'] .= "\n" . lang('Sales.account_number') . ': ' . $data['customer_account_number'];
        }

        if ($customerInfo->tax_id !== '') {
            $data['customer_info'] .= "\n" . lang('Sales.tax_id') . ': ' . $customerInfo->tax_id;
        }

        $data['tax_id'] = $customerInfo->tax_id;
    }

    private function snapshotRegister(): array
    {
        $session  = session();
        $snapshot = [];

        foreach (self::REGISTER_SESSION_KEYS as $key) {
            if ($session->has($key)) {
                $snapshot[$key] = $session->get($key);
            }
        }

        return $snapshot;
    }

    private function restoreRegister(array $snapshot): void
    {
        $session = session();

        foreach (self::REGISTER_SESSION_KEYS as $key) {
            if (array_key_exists($key, $snapshot)) {
                $session->set($key, $snapshot[$key]);
            } else {
                $session->remove($key);
            }
        }
    }
}