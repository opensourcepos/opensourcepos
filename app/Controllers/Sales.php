<?php

namespace App\Controllers;

use App\Libraries\Barcode_lib;
use App\Libraries\Email_lib;
use App\Libraries\Sale_lib;
use App\Libraries\Tax_lib;
use App\Libraries\Token_lib;
use App\Models\Customer;
use App\Models\Customer_rewards;
use App\Models\Dinner_table;
use App\Models\Employee;
use App\Models\Giftcard;
use App\Models\Inventory;
use App\Models\Item;
use App\Models\Item_kit;
use App\Models\Sale;
use App\Models\Stock_location;
use App\Models\Tokens\Token_customer;
use App\Models\Tokens\Token_invoice_count;
use App\Models\Tokens\Token_invoice_sequence;
use CodeIgniter\HTTP\ResponseInterface;
use Config\OSPOS;
use Config\Services;
use ReflectionException;
use stdClass;

class Sales extends Secure_Controller
{
    protected $helpers = ['file'];
    private readonly Barcode_lib $barcode_lib;
    private readonly Email_lib $email_lib;
    private readonly Sale_lib $sale_lib;
    private readonly Tax_lib $tax_lib;
    private readonly Token_lib $token_lib;
    private readonly Customer $customer;
    private readonly Customer_rewards $customer_rewards;
    private readonly Dinner_table $dinner_table;
    protected Employee $employee;
    private readonly Item $item;
    private readonly Item_kit $item_kit;
    private readonly Sale $sale;
    private readonly Stock_location $stock_location;
    private array $config;

    public function __construct()
    {
        parent::__construct('sales');

        $this->session     = session();
        $this->barcode_lib = new Barcode_lib();
        $this->email_lib   = new Email_lib();
        $this->sale_lib    = new Sale_lib();
        $this->tax_lib     = new Tax_lib();
        $this->token_lib   = new Token_lib();
        $this->config      = config(OSPOS::class)->settings;

        $this->customer         = model(Customer::class);
        $this->sale             = model(Sale::class);
        $this->item             = model(Item::class);
        $this->item_kit         = model(Item_kit::class);
        $this->stock_location   = model(Stock_location::class);
        $this->customer_rewards = model(Customer_rewards::class);
        $this->dinner_table     = model(Dinner_table::class);
        $this->employee         = model(Employee::class);
    }

    public function getIndex(): ResponseInterface|string
    {
        $this->session->set('allow_temp_items', 1);

        return $this->reload();
    }

    /**
     * Load the sale edit modal. Used in app/Views/sales/register.php.
     *
     * @noinspection PhpUnused
     */
    public function getManage(): ResponseInterface|string
    {
        $personId = $this->session->get('person_id');

        if (!$this->employee->has_grant('reports_sales', $personId)) {
            return redirect()->to('no_access/sales/reports_sales');
        }
        $data['table_headers'] = get_sales_manage_table_headers();
        $data['filters']       = [
            'only_cash'          => lang('Sales.cash_filter'),
            'only_due'           => lang('Sales.due_filter'),
            'only_check'         => lang('Sales.check_filter'),
            'only_creditcard'    => lang('Sales.credit_filter'),
            'only_debit'         => lang('Sales.debit'),
            'only_bank_transfer' => lang('Sales.bank_transfer'),
            'only_wallet'        => lang('Sales.wallet'),
            'only_invoices'      => lang('Sales.invoice_filter'),
            'selected_customer'  => lang('Sales.selected_customer'),
        ];
        if ($this->sale_lib->get_customer() !== -1) {
            $selectedFilters           = ['selected_customer'];
            $data['customer_selected'] = true;
        } else {
            $data['customer_selected'] = false;
            $selectedFilters           = [];
        }
        // Restore filters from URL query string
        $filters = restoreTableFilters($this->request);
        if (!empty($filters['selected_filters'])) {
            $selectedFilters = array_merge($selectedFilters, $filters['selected_filters']);
        }
        if (isset($filters['start_date'])) {
            $data['start_date'] = $filters['start_date'];
        }
        if (isset($filters['end_date'])) {
            $data['end_date'] = $filters['end_date'];
        }
        $data['selected_filters'] = $selectedFilters;

        return view('sales/manage', $data);
    }

    public function getRow(int $rowId): ResponseInterface
    {
        $personId = $this->session->get('person_id');

        if (!$this->employee->has_grant('reports_sales', $personId)) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => lang('Sales.not_authorized')]);
        }

        $saleInfo = $this->sale->getInfo($rowId)->getRow();
        $dataRow  = getSaleDataRow($saleInfo);

        return $this->response->setJSON($dataRow);
    }

    public function getSearch(): ResponseInterface
    {
        $personId = $this->session->get('person_id');

        if (!$this->employee->has_grant('reports_sales', $personId)) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => lang('Sales.not_authorized')]);
        }

        $search = $this->request->getGet('search', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $limit  = $this->request->getGet('limit', FILTER_SANITIZE_NUMBER_INT);
        $offset = $this->request->getGet('offset', FILTER_SANITIZE_NUMBER_INT);
        $sort   = $this->sanitizeSortColumn(salesHeaders(), $this->request->getGet('sort', FILTER_SANITIZE_FULL_SPECIAL_CHARS), 'sale_id');
        $order  = $this->request->getGet('order', FILTER_SANITIZE_FULL_SPECIAL_CHARS);

        $filters = [
            'sale_type'          => 'all',
            'location_id'        => 'all',
            'start_date'         => $this->request->getGet('start_date', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
            'end_date'           => $this->request->getGet('end_date', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
            'only_cash'          => false,
            'only_due'           => false,
            'only_check'         => false,
            'selected_customer'  => false,
            'only_creditcard'    => false,
            'only_debit'         => false,
            'only_bank_transfer' => false,
            'only_wallet'        => false,
            'only_invoices'      => $this->config['invoice_enable'] && $this->request->getGet('only_invoices', FILTER_SANITIZE_NUMBER_INT),
            'is_valid_receipt'   => $this->sale->isValidReceipt($search),
        ];

        // Check if any filter is set in the multiselect dropdown
        $requestFilters = array_fill_keys($this->request->getGet('filters', FILTER_SANITIZE_FULL_SPECIAL_CHARS) ?? [], true);
        $filters        = array_merge($filters, $requestFilters);

        $sales          = $this->sale->search($search, $filters, $limit, $offset, $sort, $order);
        $totalRows      = $this->sale->get_found_rows($search, $filters);
        $payments       = $this->sale->getPaymentsSummary($search, $filters);
        $paymentSummary = getSalesManagePaymentsSummary($payments);

        $dataRows = [];

        foreach ($sales->getResult() as $sale) {
            $dataRows[] = getSaleDataRow($sale);
        }

        if ($totalRows > 0) {
            $dataRows[] = getSaleDataLastRow($sales);
        }

        return $this->response->setJSON(['total' => $totalRows, 'rows' => $dataRows, 'payment_summary' => $paymentSummary]);
    }

    /**
     * Gets search suggestions for an item or item kit. Used in app/Views/sales/register.php.
     *
     * @noinspection PhpUnused
     */
    public function getItemSearch(): ResponseInterface
    {
        $suggestions = [];
        $receipt     = $this->request->getGet('term') !== ''
            ? $this->request->getGet('term')
            : null;
        $search = $receipt;

        if ($this->sale_lib->get_mode() === 'return') {
            if (ctype_digit(trim($receipt))) {
                $receipt = 'POS ' . trim($receipt);
            }

            if ($this->sale->isValidReceipt($receipt)) {
                // If a valid receipt or invoice was found the search term will be replaced with a receipt number (POS #)
                $suggestions[] = $receipt;
            }
        }
        $suggestions = array_merge($suggestions, $this->item->get_search_suggestions($search, ['search_custom' => false, 'is_deleted' => false], true));
        $suggestions = array_merge($suggestions, $this->item_kit->get_search_suggestions($search));

        return $this->response->setJSON($suggestions);
    }

    public function suggest_search(): ResponseInterface
    {
        $search = $this->request->getPost('term') !== ''
            ? $this->request->getPost('term')
            : null;

        $suggestions = $this->sale->get_search_suggestions($search);

        return $this->response->setJSON($suggestions);
    }

    /**
     * Set a given customer. Used in app/Views/sales/register.php.
     *
     * @noinspection PhpUnused
     */
    public function postSelectCustomer(): ResponseInterface|string
    {
        $customer_id = (int) $this->request->getPost('customer', FILTER_SANITIZE_NUMBER_INT);
        if ($this->customer->exists($customer_id)) {
            $this->sale_lib->set_customer($customer_id);
            $discount      = $this->customer->getInfo($customer_id)->discount;
            $discount_type = $this->customer->getInfo($customer_id)->discount_type;

            // Apply customer default discount to items that have 0 discount
            if ($discount !== '') {
                $this->sale_lib->apply_customer_discount($discount, $discount_type);
            }
        }

        return $this->reload();
    }

    /**
     * Changes the sale mode in the register to carry out different types of sales
     *
     * @noinspection PhpUnused
     */
    public function postChangeMode(): ResponseInterface|string
    {
        $mode = $this->request->getPost('mode', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $this->sale_lib->set_mode($mode);

        if ($mode === 'sale') {
            $this->sale_lib->set_sale_type(SALE_TYPE_POS);
        } elseif ($mode === 'sale_quote') {
            $this->sale_lib->set_sale_type(SALE_TYPE_QUOTE);
        } elseif ($mode === 'sale_work_order') {
            $this->sale_lib->set_sale_type(SALE_TYPE_WORK_ORDER);
        } elseif ($mode === 'sale_invoice') {
            $this->sale_lib->set_sale_type(SALE_TYPE_INVOICE);
        } else {
            $this->sale_lib->set_sale_type(SALE_TYPE_RETURN);
        }

        if ($this->config['dinner_table_enable']) {
            $occupied_dinner_table = $this->request->getPost('dinner_table', FILTER_SANITIZE_NUMBER_INT);
            $released_dinner_table = $this->sale_lib->get_dinner_table();
            $occupied              = $this->dinner_table->is_occupied($released_dinner_table);

            if ($occupied && ($occupied_dinner_table !== $released_dinner_table)) {
                $this->dinner_table->swap_tables($released_dinner_table, $occupied_dinner_table);
            }

            $this->sale_lib->set_dinner_table($occupied_dinner_table);
        }

        $stock_location = $this->request->getPost('stock_location', FILTER_SANITIZE_NUMBER_INT);

        if (!$stock_location || $stock_location === $this->sale_lib->get_sale_location()) {
            //            $dinner_table = $this->request->getPost('dinner_table');
            //            $this->sale_lib->set_dinner_table($dinner_table);
        } elseif ($this->stock_location->is_allowed_location($stock_location, 'sales')) {
            $this->sale_lib->set_sale_location($stock_location);
        }

        $this->sale_lib->empty_payments();

        return $this->reload();
    }

    public function change_register_mode(int $sale_type): ResponseInterface|string
    {
        $mode = match ($sale_type) {
            SALE_TYPE_QUOTE      => 'sale_quote',
            SALE_TYPE_WORK_ORDER => 'sale_work_order',
            SALE_TYPE_INVOICE    => 'sale_invoice',
            SALE_TYPE_RETURN     => 'return',
            default              => 'sale', // SALE_TYPE_POS
        };

        $this->sale_lib->set_mode($mode);

        return $this->reload();
    }

    /**
     * Sets the sales comment. Used in app/Views/sales/register.php
     *
     * @noinspection PhpUnused
     */
    public function postSetComment(): ResponseInterface
    {
        $this->sale_lib->set_comment($this->request->getPost('comment', FILTER_SANITIZE_FULL_SPECIAL_CHARS));

        return $this->response->setJSON(['success' => true]);
    }

    /**
     * Sets the invoice number. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     *
     * @noinspection PhpUnused
     */
    public function postSetInvoiceNumber(): ResponseInterface|string
    {
        $this->sale_lib->set_invoice_number($this->request->getPost('sales_invoice_number', FILTER_SANITIZE_NUMBER_INT));

        return $this->response->setJSON(['success' => true]);
    }

    /**
     * @return ResponseInterface
     */
    public function postSetPaymentType(): ResponseInterface|string
    {
        $this->sale_lib->set_payment_type($this->request->getPost('selected_payment_type', FILTER_SANITIZE_FULL_SPECIAL_CHARS));

        return $this->reload();
    }

    /**
     * Sets PrintAfterSale flag. Used in app/Views/sales/register.php
     *
     * @noinspection PhpUnused
     */
    public function postSetPrintAfterSale(): ResponseInterface
    {
        $this->sale_lib->set_print_after_sale($this->request->getPost('sales_print_after_sale') !== 'false');

        return $this->response->setJSON(['success' => true]);
    }

    /**
     * Sets the flag to include prices in the work order. Used in app/Views/sales/register.php
     *
     * @noinspection PhpUnused
     */
    public function postSetPriceWorkOrders(): ResponseInterface
    {
        $price_work_orders = parse_decimals($this->request->getPost('price_work_orders'));
        $this->sale_lib->set_price_work_orders($price_work_orders);

        return $this->response->setJSON(['success' => true]);
    }

    /**
     * Sets the flag to email receipt to the customer. Used in app/Views/sales/register.php
     *
     * @noinspection PhpUnused
     */
    public function postSetEmailReceipt(): ResponseInterface
    {
        $this->sale_lib->set_email_receipt($this->request->getPost('email_receipt', FILTER_SANITIZE_FULL_SPECIAL_CHARS));

        return $this->response->setJSON(['success' => true]);
    }

    /**
     * Add a payment to the sale. Used in app/Views/sales/register.php
     *
     * @noinspection PhpUnused
     */
    public function postAddPayment(): ResponseInterface|string
    {
        $paymentSubmissionId  = $this->request->getPost('payment_submission_id');
        $paymentSubmissionIds = $this->session->get('payment_submission_ids') ?? [];
        if (is_string($paymentSubmissionId) && $paymentSubmissionId !== '' && in_array($paymentSubmissionId, $paymentSubmissionIds, true)) {
            return $this->reload();
        }

        $data        = [];
        $giftcard    = model(Giftcard::class);
        $paymentType = $this->request->getPost('payment_type', FILTER_SANITIZE_FULL_SPECIAL_CHARS);

        if (!is_string($paymentType) || $paymentType === '') {
            $data['error'] = lang('Sales.must_enter_numeric');

            return $this->reload($data);
        }

        if (
            $paymentType !== lang('Sales.giftcard')
            && $paymentType !== lang('Sales.rewards')
            && (str_contains($paymentType, lang('Sales.giftcard')) || str_contains($paymentType, lang('Sales.rewards')))
        ) {
            $data['error'] = lang('Sales.must_enter_numeric');

            return $this->reload($data);
        }

        $isReturnMode       = $this->sale_lib->get_mode() === 'return';
        $amountTenderedRule = $isReturnMode ? 'trim|required|decimal_locale' : 'trim|required|decimal_locale|nonNegativeDecimal';

        if ($paymentType === lang('Sales.giftcard')) {
            $rules    = ['amount_tendered' => 'trim|required|integer'];
            $messages = ['amount_tendered' => lang('Sales.must_enter_numeric_giftcard')];
        } elseif (in_array($paymentType, get_reference_code_payment_types(), true)) {
            $min   = (int) ($this->config['payment_reference_code_min'] ?? 3);
            $max   = (int) ($this->config['payment_reference_code_max'] ?? 20);
            $rules = [
                'amount_tendered' => $amountTenderedRule,
                'reference_code'  => "trim|required|alpha_numeric|min_length[{$min}]|max_length[{$max}]",
            ];
            $messages = [
                'amount_tendered' => [
                    'required'           => lang('Sales.must_enter_numeric'),
                    'decimal_locale'     => lang('Sales.must_enter_numeric'),
                    'nonNegativeDecimal' => lang('Sales.negative_amount_tendered'),
                ],
                'reference_code' => [
                    'required'      => lang('Sales.must_enter_reference_code'),
                    'alpha_numeric' => lang('Sales.reference_code_invalid_characters'),
                    'min_length'    => lang('Sales.reference_code_length_error'),
                    'max_length'    => lang('Sales.reference_code_length_error'),
                ],
            ];
        } else {
            $rules    = ['amount_tendered' => $amountTenderedRule];
            $messages = [
                'amount_tendered' => [
                    'required'           => lang('Sales.must_enter_numeric'),
                    'decimal_locale'     => lang('Sales.must_enter_numeric'),
                    'nonNegativeDecimal' => lang('Sales.negative_amount_tendered'),
                ],
            ];
        }

        $paymentsBefore = $this->sale_lib->getPayments();

        if (!$this->validate($rules, $messages)) {
            $errors        = $this->validator->getErrors();
            $data['error'] = $errors ? reset($errors) : lang('Sales.must_enter_numeric');
        } else {
            if ($paymentType === lang('Sales.giftcard')) {
                // For giftcard payments, the register input amount_tendered becomes the giftcard number
                $amountTendered = parse_decimals($this->request->getPost('amount_tendered'));
                $giftcardNumber = $amountTendered;

                $payments                    = $this->sale_lib->getPayments();
                $paymentType                 = $paymentType . ':' . $giftcardNumber;
                $currentPaymentsWithGiftcard = isset($payments[$paymentType]) ? $payments[$paymentType]['payment_amount'] : 0;
                $currentGiftcardValue        = $giftcard->get_giftcard_value($giftcardNumber);
                $currentGiftcardCustomer     = $giftcard->get_giftcard_customer($giftcardNumber);
                $customerId                  = $this->sale_lib->get_customer();

                if (isset($currentGiftcardCustomer) && $currentGiftcardCustomer !== $customerId && $currentGiftcardCustomer !== null) {
                    $data['error'] = lang('Giftcards.cannot_use', [$giftcardNumber]);
                } elseif (($currentGiftcardValue - $currentPaymentsWithGiftcard) <= 0 && $this->sale_lib->get_mode() === 'sale') {
                    $data['error'] = lang('Giftcards.remaining_balance', [$giftcardNumber, $currentGiftcardValue]);
                } else {
                    $newGiftcardValue = $giftcard->get_giftcard_value($giftcardNumber) - $this->sale_lib->get_amount_due();
                    $newGiftcardValue = max($newGiftcardValue, 0);
                    $this->sale_lib->set_giftcard_remainder($newGiftcardValue);
                    $newGiftcardValue = to_currency($newGiftcardValue);
                    $data['warning']  = lang('Giftcards.remaining_balance', [$giftcardNumber, $newGiftcardValue]);
                    $amountTendered   = min($this->sale_lib->get_amount_due(), $giftcard->get_giftcard_value($giftcardNumber));

                    $this->sale_lib->addPayment($paymentType, $amountTendered);
                }
            } elseif ($paymentType === lang('Sales.rewards')) {
                $customerId = $this->sale_lib->get_customer();
                $packageId  = $this->customer->getInfo($customerId)->package_id;
                if (!empty($packageId)) {
                    $points = $this->customer->getInfo($customerId)->points;
                    $points = ($points === null ? 0 : $points);

                    $payments                   = $this->sale_lib->getPayments();
                    $currentPaymentsWithRewards = isset($payments[$paymentType]) ? $payments[$paymentType]['payment_amount'] : 0;
                    $curRewardsValue            = $points;
                    $amountDue                  = $this->sale_lib->get_amount_due();

                    if (($curRewardsValue - $currentPaymentsWithRewards) <= 0) {
                        $data['error'] = lang('Sales.rewards_remaining_balance') . to_currency($curRewardsValue);
                    } elseif (!$isReturnMode && $amountDue <= 0) {
                        $data['error'] = lang('Sales.rewards_no_amount_due');
                    } else {
                        $newRewardValue = $points - $amountDue;
                        $newRewardValue = max($newRewardValue, 0);
                        $this->sale_lib->set_rewards_remainder($newRewardValue);
                        $newRewardValue  = str_replace('$', '\$', to_currency($newRewardValue));
                        $data['warning'] = lang('Sales.rewards_remaining_balance') . $newRewardValue;
                        $amountTendered  = $isReturnMode
                            ? min($amountDue, $points)
                            : max(0, min($amountDue, $points - $currentPaymentsWithRewards));

                        $this->sale_lib->addPayment($paymentType, $amountTendered);
                    }
                }
            } elseif ($paymentType === lang('Sales.cash')) {
                $amountDue      = $this->sale_lib->get_total();
                $salesTotal     = $this->sale_lib->get_total(false);
                $amountTendered = parse_decimals($this->request->getPost('amount_tendered'));
                $this->sale_lib->addPayment($paymentType, $amountTendered);
                $cashAdjustmentAmount = bcsub($amountDue, $salesTotal);
                if ($cashAdjustmentAmount !== 0) {
                    $this->session->set('cash_mode', CASH_MODE_TRUE);
                    $this->sale_lib->addPayment(lang('Sales.cash_adjustment'), $cashAdjustmentAmount, null, CASH_ADJUSTMENT_TRUE);
                }
            } else {
                $amountTendered = parse_decimals($this->request->getPost('amount_tendered'));
                $referenceCode  = $this->request->getPost('reference_code');
                $this->sale_lib->addPayment($paymentType, $amountTendered, $referenceCode);
            }
        }

        if (!isset($data['error']) && is_string($paymentSubmissionId) && $paymentSubmissionId !== '' && $this->sale_lib->getPayments() !== $paymentsBefore) {
            $paymentSubmissionIds[] = $paymentSubmissionId;
            $this->session->set('payment_submission_ids', array_slice($paymentSubmissionIds, -20));
        }

        return $this->reload($data);
    }

    /**
     * Multiple Payments. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     *
     * @noinspection PhpUnused
     */
    public function postDeletePayment(string $payment_id): ResponseInterface|string
    {
        helper('url');

        $this->sale_lib->delete_payment(base64url_decode($payment_id));

        return $this->reload();
    }

    /**
     * Add an item to the sale. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     *
     * @noinspection PhpUnused
     */
    public function postAdd(): ResponseInterface|string
    {
        $data = [];

        $discount      = $this->config['default_sales_discount'];
        $discount_type = $this->config['default_sales_discount_type'];

        // Check if any discount is assigned to the selected customer
        $customer_id = $this->sale_lib->get_customer();
        if ($customer_id !== NEW_ENTRY) {
            // Load the customer discount if any
            $customer_discount      = $this->customer->getInfo($customer_id)->discount;
            $customer_discount_type = $this->customer->getInfo($customer_id)->discount_type;
            if ($customer_discount !== '') {
                $discount      = $customer_discount;
                $discount_type = $customer_discount_type;
            }
        }

        $item_id_or_number_or_item_kit_or_receipt = $this->request->getPost('item', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $this->token_lib->parse_barcode($quantity, $price, $item_id_or_number_or_item_kit_or_receipt);
        $mode          = $this->sale_lib->get_mode();
        $quantity      = ($mode === 'return') ? -$quantity : $quantity;
        $item_location = $this->sale_lib->get_sale_location();

        $itemOrReceipt = trim($item_id_or_number_or_item_kit_or_receipt);
        $matchesItem   = false;

        if ($mode === 'return' && ctype_digit($itemOrReceipt)) {
            $matchesItem = $this->item->get_info_by_id_or_number($itemOrReceipt, false) !== ''
                || $this->item_kit->is_valid_item_kit($itemOrReceipt);
            $item_id_or_number_or_item_kit_or_receipt = $matchesItem ? $itemOrReceipt : 'POS ' . $itemOrReceipt;
        }

        if ($mode === 'return' && !$matchesItem && $this->sale->isValidReceipt($item_id_or_number_or_item_kit_or_receipt)) {
            $receipt        = trim($item_id_or_number_or_item_kit_or_receipt);
            $pieces         = explode(' ', $receipt);
            $originalSaleId = (int) $pieces[1];

            if ($this->sale->getSaleStatus($originalSaleId) !== COMPLETED) {
                $data['error'] = lang('Sales.unable_to_add_item');
            } else {
                $this->sale_lib->return_entire_sale($receipt);
            }
        } elseif ($this->item_kit->is_valid_item_kit($item_id_or_number_or_item_kit_or_receipt)) {
            // Add kit item to order if one is assigned
            $pieces = explode(' ', $item_id_or_number_or_item_kit_or_receipt);

            $item_kit_id      = (count($pieces) > 1) ? $pieces[1] : $item_id_or_number_or_item_kit_or_receipt;
            $item_kit_info    = $this->item_kit->get_info($item_kit_id);
            $kit_item_id      = $item_kit_info->kit_item_id;
            $kit_price_option = $item_kit_info->price_option;
            $kit_print_option = $item_kit_info->print_option; // 0-all, 1-priced, 2-kit-only

            if ($discount_type === $item_kit_info->kit_discount_type) {
                if ($item_kit_info->kit_discount > $discount) {
                    $discount = $item_kit_info->kit_discount;
                }
            } else {
                $discount      = $item_kit_info->kit_discount;
                $discount_type = $item_kit_info->kit_discount_type;
            }

            $print_option = PRINT_ALL; // Always include in list of items on invoice

            if (!empty($kit_item_id)) {
                if (!$this->sale_lib->add_item($kit_item_id, $item_location, $quantity, $discount, $discount_type, PRICE_MODE_KIT, $kit_price_option, $kit_print_option, $price)) {
                    $data['error'] = lang('Sales.unable_to_add_item');
                } else {
                    $data['warning'] = $this->sale_lib->out_of_stock($item_kit_id, $item_location);
                }
            }

            // Add item kit items to order
            $stock_warning = null;
            if (!$this->sale_lib->add_item_kit($item_id_or_number_or_item_kit_or_receipt, $item_location, $discount, $discount_type, $kit_price_option, $kit_print_option, $stock_warning)) {
                $data['error'] = lang('Sales.unable_to_add_item');
            } elseif ($stock_warning !== null) {
                $data['warning'] = $stock_warning;
            }
        } else {
            if ($item_id_or_number_or_item_kit_or_receipt === '' || !$this->sale_lib->add_item($item_id_or_number_or_item_kit_or_receipt, $item_location, $quantity, $discount, $discount_type, PRICE_MODE_STANDARD, null, null, $price)) {
                $data['error'] = lang('Sales.unable_to_add_item');
            } else {
                $data['warning'] = $this->sale_lib->out_of_stock($item_id_or_number_or_item_kit_or_receipt, $item_location);
            }
        }

        return $this->reload($data);
    }

    /**
     * Edit an item in the sale. Used in app/Views/sales/register.php
     *
     * @noinspection PhpUnused
     */
    public function postEditItem(string $line): ResponseInterface|string
    {
        $data = [];

        $rules = [
            'price'    => 'trim|required|decimal_locale|nonNegativeDecimal',
            'quantity' => 'trim|required|decimal_locale',
            'discount' => 'trim|permit_empty|decimal_locale|nonNegativeDecimal',
        ];

        $messages = [
            'price' => [
                'nonNegativeDecimal' => lang('Sales.negative_price_invalid'),
            ],
            'discount' => [
                'nonNegativeDecimal' => lang('Sales.negative_discount_invalid'),
            ],
        ];

        if ($this->validate($rules, $messages)) {
            $description   = $this->request->getPost('description', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
            $serialnumber  = $this->request->getPost('serialnumber', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
            $price         = parse_decimals($this->request->getPost('price'));
            $price         = $price !== false ? number_format((float) $price, totals_decimals(), '.', '') : $price;
            $quantity      = parse_decimals($this->request->getPost('quantity'));
            $discount_type = $this->request->getPost('discount_type', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
            $discount      = $discount_type
                ? parse_quantity($this->request->getPost('discount'))
                : parse_decimals($this->request->getPost('discount'));
            $discount = $discount ?: 0;

            // The register only posts discount_type when the toggle changes, so fall back to the cart line's type
            $effectiveDiscountType = $discount_type !== null && $discount_type !== ''
                ? (int) $discount_type
                : (int) ($this->sale_lib->get_cart()[$line]['discount_type'] ?? PERCENT);
            // Check the posted value itself, since (int) turns any non-numeric string into PERCENT
            $postedTypeIsValid = $discount_type === null || $discount_type === '' || in_array($discount_type, [(string) PERCENT, (string) FIXED], true);
            if (!$postedTypeIsValid || !in_array($effectiveDiscountType, [PERCENT, FIXED], true)) {
                $data['error'] = lang('Sales.error_editing_item');

                return $this->reload($data);
            }

            // Return mode legitimately uses negative quantities for refunds
            if ($this->sale_lib->get_mode() !== 'return' && $quantity < 0) {
                $data['error'] = lang('Sales.negative_quantity_invalid');

                return $this->reload($data);
            }

            // Business logic: discount bounds depend on discount_type and item values
            if ($effectiveDiscountType === PERCENT && $discount > 100) {
                $data['error'] = lang('Sales.discount_percent_exceeds_100');

                return $this->reload($data);
            }

            $precision = totals_decimals();
            // Compare at the discount's own scale (PHP_FLOAT_DIG significant digits) so digits beyond the currency decimals still count;
            // number_format() because a string cast can give exponent notation (1.0E+14), which bcmath rejects
            $discountScale  = max($precision, PHP_FLOAT_DIG - strlen((string) (int) $discount));
            $discountString = number_format((float) $discount, $discountScale, '.', '');
            if ($effectiveDiscountType === FIXED && bccomp($discountString, (string) $price, $discountScale) > 0) {
                $data['error'] = lang('Sales.discount_exceeds_item_total');

                return $this->reload($data);
            }

            // sales_change_price grant is enforced server-side here; the UI-only "change_price" flag must not be trusted
            $current_price = $this->sale_lib->get_cart()[$line]['price'] ?? null;
            $employeeId    = $this->employee->get_logged_in_employee_info()->person_id;
            if ($current_price !== null && bccomp((string) $price, (string) $current_price, $precision) !== 0 && !$this->employee->has_grant('sales_change_price', $employeeId)) {
                $data['error'] = lang('Sales.not_authorized');

                return $this->reload($data);
            }

            $item_location    = $this->request->getPost('location', FILTER_SANITIZE_NUMBER_INT);
            $discounted_total = $this->request->getPost('discounted_total') !== ''
                ? parse_decimals($this->request->getPost('discounted_total') ?? '')
                : null;

            $this->sale_lib->edit_item($line, $description, $serialnumber, $quantity, $discount, $discount_type, $price, $discounted_total);

            $this->sale_lib->empty_payments();

            $data['warning'] = $this->sale_lib->out_of_stock($this->sale_lib->get_item_id($line), $item_location);
        } else {
            $errors        = $this->validator->getErrors();
            $data['error'] = $errors ? reset($errors) : lang('Sales.error_editing_item');
        }

        return $this->reload($data);
    }

    /**
     * Deletes an item specified in the parameter from the shopping cart. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     *
     * @throws ReflectionException
     * @noinspection PhpUnused
     */
    public function postDeleteItem(int $itemId): ResponseInterface|string
    {
        $this->sale_lib->delete_item($itemId);

        $this->sale_lib->empty_payments();

        return $this->reload();
    }

    /**
     * Remove the current customer from the sale. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     *
     * @noinspection PhpUnused
     */
    public function postRemoveCustomer(): ResponseInterface|string
    {
        $this->sale_lib->clear_giftcard_remainder();
        $this->sale_lib->clear_rewards_remainder();
        $this->sale_lib->delete_payment(lang('Sales.rewards'));
        $this->sale_lib->clear_invoice_number();
        $this->sale_lib->clear_quote_number();
        $this->sale_lib->remove_customer();

        return $this->reload();
    }

    /**
     * Complete and finalize a sale. Used in app/Views/sales/register.php
     *
     * @throws ReflectionException
     * @noinspection PhpUnused
     */
    public function postComplete(): string
    {
        $saleId               = $this->sale_lib->get_sale_id();
        $data                 = [];
        $data['dinner_table'] = $this->sale_lib->get_dinner_table();

        $data['cart'] = $this->sale_lib->get_cart();

        $data['include_hsn']          = (bool) $this->config['include_hsn'];
        $time                         = time();
        $data['transaction_time']     = to_datetime($time);
        $data['transaction_date']     = to_date($time);
        $data['show_stock_locations'] = $this->stock_location->showLocations('sales');
        $data['comments']             = $this->sale_lib->get_comment();
        $employeeId                   = $this->employee->get_logged_in_employee_info()->person_id;
        $employeeInfo                 = $this->employee->getInfo($employeeId);
        $data['employee']             = $employeeInfo->first_name . ' ' . mb_substr($employeeInfo->last_name, 0, 1);

        $data['company_info'] = implode("\n", [$this->config['address'], $this->config['phone']]);

        if ($this->config['account_number']) {
            $data['company_info'] .= "\n" . lang('Sales.account_number') . ': ' . $this->config['account_number'];
        }

        if ($this->config['tax_id'] !== '') {
            $data['company_info'] .= "\n" . lang('Sales.tax_id') . ': ' . $this->config['tax_id'];
        }

        $data['invoice_number_enabled'] = $this->sale_lib->is_invoice_mode();
        $data['cur_giftcard_value']     = $this->sale_lib->get_giftcard_remainder();
        $data['cur_rewards_value']      = $this->sale_lib->get_rewards_remainder();
        $data['print_after_sale']       = $this->session->get('sales_print_after_sale');
        $data['price_work_orders']      = $this->sale_lib->is_price_work_orders();
        $data['email_receipt']          = $this->sale_lib->is_email_receipt();
        $customerId                     = $this->sale_lib->get_customer();
        $invoiceNumber                  = $this->sale_lib->get_invoice_number();
        $data['invoice_number']         = $invoiceNumber;
        $workOrderNumber                = $this->sale_lib->get_work_order_number();
        $data['work_order_number']      = $workOrderNumber;
        $quoteNumber                    = $this->sale_lib->get_quote_number();
        $data['quote_number']           = $quoteNumber;
        $customerInfo                   = $this->_load_customer_data($customerId, $data);

        if ($customerInfo !== null) {
            $data['customer_comments'] = $customerInfo->comments;
            $data['tax_id']            = $customerInfo->tax_id;
        }
        $taxDetails       = $this->tax_lib->get_taxes($data['cart']);
        $data['taxes']    = $taxDetails[0];
        $data['discount'] = $this->sale_lib->get_discount();
        $data['payments'] = $this->sale_lib->getPayments();

        // Returns 'subtotal', 'total', 'cash_total', 'payment_total', 'amount_due', 'cash_amount_due', 'payments_cover_total'
        $totals                       = $this->sale_lib->get_totals($taxDetails[0]);
        $data['subtotal']             = $totals['subtotal'];
        $data['total']                = $totals['total'];
        $data['payments_total']       = $totals['payment_total'];
        $data['payments_cover_total'] = $totals['payments_cover_total'];
        $data['cash_rounding']        = $this->session->get('cash_rounding');
        $data['cash_mode']            = $this->session->get('cash_mode');
        $data['prediscount_subtotal'] = $totals['prediscount_subtotal'];
        $data['cash_total']           = $totals['cash_total'];
        $data['non_cash_total']       = $totals['total'];
        $data['cash_amount_due']      = $totals['cash_amount_due'];
        $data['non_cash_amount_due']  = $totals['amount_due'];

        // Prevent negative total sales (fraud/theft vector) - returns can have negative totals for legitimate refunds
        if ($this->sale_lib->get_mode() !== 'return' && bccomp($totals['total'], '0') < 0) {
            $data['error'] = lang('Sales.negative_total_invalid');

            return $this->reload($data);
        }

        if (!$totals['payments_cover_total'] && !$this->sale_lib->is_invoice_mode() && !$this->sale_lib->is_quote_mode()) {
            $data['error'] = lang('Sales.amount_due_not_covered');

            return $this->reload($data);
        }

        if ($this->sale_lib->get_mode() === 'return') {
            $error = $this->validateGiftcardCreditForReturn($data['payments'], $totals['total']);
            if ($error !== null) {
                $data['error'] = $error;

                return $this->reload($data);
            }
        }

        if ($data['cash_mode']) {
            $data['amount_due'] = $totals['cash_amount_due'];
        } else {
            $data['amount_due'] = $totals['amount_due'];
        }

        $data['amount_change'] = $data['amount_due'] * -1;

        if ($data['amount_change'] > 0) {
            // Save cash refund to the cash payment transaction if found, if not then add as new Cash transaction

            if (array_key_exists(lang('Sales.cash'), $data['payments'])) {
                $data['payments'][lang('Sales.cash')]['cash_refund'] = $data['amount_change'];
            } else {
                $payment = [
                    lang('Sales.cash') => [
                        'payment_type'   => lang('Sales.cash'),
                        'payment_amount' => 0,
                        'cash_refund'    => $data['amount_change'],
                    ],
                ];

                $data['payments'] += $payment;
            }
        }

        $data['print_price_info'] = true;
        if ($this->sale_lib->is_invoice_mode()) {
            $invoiceFormat = $this->config['sales_invoice_format'];
            // Generate final invoice number (if using the invoice in sales by receipt mode then the invoice number can be manually entered or altered in some way
            if (!empty($invoiceFormat) && $invoiceNumber === null) {
                // The user can retain the default encoded format or can manually override it.  It still passes through the rendering step.
                $invoiceNumber = $this->token_lib->render($invoiceFormat);
            }
            if ($saleId === NEW_ENTRY && $this->sale->check_invoice_number_exists($invoiceNumber)) {
                $data['error'] = lang('Sales.invoice_number_duplicate', [$invoiceNumber]);

                return $this->reload($data);
            }
            $data['invoice_number'] = $invoiceNumber;
            $data['sale_status']    = COMPLETED;
            $saleType               = SALE_TYPE_INVOICE;
            $invoiceType            = $this->config['invoice_type'];
            if (!Sale_lib::isValidInvoiceType($invoiceType)) {
                $invoiceType = 'invoice';
            }
            $invoiceView = $invoiceType;
            // Save the data to the sales table
            $data['sale_id_num'] = $this->sale->save_value($saleId, $data['sale_status'], $data['cart'], $customerId, $employeeId, $data['comments'], $invoiceNumber, $workOrderNumber, $quoteNumber, $saleType, $data['payments'], $data['dinner_table'], $taxDetails);
            $data['sale_id']     = 'POS ' . $data['sale_id_num'];
            // Resort and filter cart lines for printing
            $data['cart'] = $this->sale_lib->sortAndFilterCart($data['cart']);
            if ($data['sale_id_num'] === INSUFFICIENT_GIFTCARD_BALANCE) {
                $data['error_message'] = lang('Sales.insufficient_giftcard_balance');

                return $this->reload($data);
            }
            if ($data['sale_id_num'] === INSUFFICIENT_REWARD_POINTS) {
                $data['error_message'] = lang('Sales.insufficient_reward_points');

                return $this->reload($data);
            }
            if ($data['sale_id_num'] === NEW_ENTRY) {
                $data['error_message'] = lang('Sales.transaction_failed');

                return $this->reload($data);
            }
            $data['barcode'] = $this->barcode_lib->generate_receipt_barcode($data['sale_id']);
            $pluginData      = decodePluginData($this->request->getPost('plugin_data'));
            triggerPluginEvent('sale_completed', $data['sale_id_num'], $saleType, $pluginData);
            $this->sale_lib->clear_all();

            return view('sales/' . $invoiceView, $data);
        }
        if ($this->sale_lib->is_work_order_mode()) {
            if ($data['price_work_orders'] !== 1) {
                $data['print_price_info'] = false;
            }
            $data['sales_work_order']        = lang('Sales.work_order');
            $data['work_order_number_label'] = lang('Sales.work_order_number');
            if ($workOrderNumber === null) {
                // Generate work order number
                $workOrderFormat = $this->config['work_order_format'];
                $workOrderNumber = $this->token_lib->render($workOrderFormat);
            }
            if ($saleId === NEW_ENTRY && $this->sale->check_work_order_number_exists($workOrderNumber)) {
                $data['error'] = lang('Sales.work_order_number_duplicate');

                return $this->reload($data);
            }
            $data['work_order_number'] = $workOrderNumber;
            $data['sale_status']       = SUSPENDED;
            $saleType                  = SALE_TYPE_WORK_ORDER;
            $data['sale_id_num']       = $this->sale->save_value($saleId, $data['sale_status'], $data['cart'], $customerId, $employeeId, $data['comments'], $invoiceNumber, $workOrderNumber, $quoteNumber, $saleType, $data['payments'], $data['dinner_table'], $taxDetails);
            if ($data['sale_id_num'] === INSUFFICIENT_GIFTCARD_BALANCE) {
                $data['error_message'] = lang('Sales.insufficient_giftcard_balance');

                return $this->reload($data);
            }
            if ($data['sale_id_num'] === INSUFFICIENT_REWARD_POINTS) {
                $data['error_message'] = lang('Sales.insufficient_reward_points');

                return $this->reload($data);
            }
            if ($data['sale_id_num'] === NEW_ENTRY) {
                $data['error_message'] = lang('Sales.transaction_failed');

                return $this->reload($data);
            }
            $this->sale_lib->set_suspended_id($data['sale_id_num']);
            $data['cart']    = $this->sale_lib->sortAndFilterCart($data['cart']);
            $data['barcode'] = null;
            $this->sale_lib->clear_all();

            return view('sales/work_order', $data);
        }

        if ($this->sale_lib->is_quote_mode()) {
            $data['sales_quote']        = lang('Sales.quote');
            $data['quote_number_label'] = lang('Sales.quote_number');
            if ($quoteNumber === null) {
                // Generate quote number
                $quoteFormat = $this->config['sales_quote_format'];
                $quoteNumber = $this->token_lib->render($quoteFormat);
            }
            if ($saleId === NEW_ENTRY && $this->sale->check_quote_number_exists($quoteNumber)) {
                $data['error'] = lang('Sales.quote_number_duplicate');

                return $this->reload($data);
            }
            $data['quote_number'] = $quoteNumber;
            $data['sale_status']  = SUSPENDED;
            $saleType             = SALE_TYPE_QUOTE;
            $data['sale_id_num']  = $this->sale->save_value($saleId, $data['sale_status'], $data['cart'], $customerId, $employeeId, $data['comments'], $invoiceNumber, $workOrderNumber, $quoteNumber, $saleType, $data['payments'], $data['dinner_table'], $taxDetails);
            if ($data['sale_id_num'] === INSUFFICIENT_GIFTCARD_BALANCE) {
                $data['error_message'] = lang('Sales.insufficient_giftcard_balance');

                return $this->reload($data);
            }
            if ($data['sale_id_num'] === INSUFFICIENT_REWARD_POINTS) {
                $data['error_message'] = lang('Sales.insufficient_reward_points');

                return $this->reload($data);
            }
            if ($data['sale_id_num'] === NEW_ENTRY) {
                $data['error_message'] = lang('Sales.transaction_failed');

                return $this->reload($data);
            }
            $this->sale_lib->set_suspended_id($data['sale_id_num']);
            $data['cart']    = $this->sale_lib->sortAndFilterCart($data['cart']);
            $data['barcode'] = null;
            $this->sale_lib->clear_all();

            return view('sales/quote', $data);
        }
        // Save the data to the sales table
        $data['sale_status'] = COMPLETED;
        if ($this->sale_lib->is_return_mode()) {
            $saleType = SALE_TYPE_RETURN;
        } else {
            $saleType = SALE_TYPE_POS;
        }
        $data['sale_id_num'] = $this->sale->save_value($saleId, $data['sale_status'], $data['cart'], $customerId, $employeeId, $data['comments'], $invoiceNumber, $workOrderNumber, $quoteNumber, $saleType, $data['payments'], $data['dinner_table'], $taxDetails);
        $data['sale_id']     = 'POS ' . $data['sale_id_num'];
        $data['cart']        = $this->sale_lib->sortAndFilterCart($data['cart']);
        if ($data['sale_id_num'] === INSUFFICIENT_GIFTCARD_BALANCE) {
            $data['error_message'] = lang('Sales.insufficient_giftcard_balance');

            return $this->reload($data);
        }
        if ($data['sale_id_num'] === INSUFFICIENT_REWARD_POINTS) {
            $data['error_message'] = lang('Sales.insufficient_reward_points');

            return $this->reload($data);
        }
        if ($data['sale_id_num'] === NEW_ENTRY) {
            $data['error_message'] = lang('Sales.transaction_failed');

            return $this->reload($data);
        }
        $data['barcode'] = $this->barcode_lib->generate_receipt_barcode($data['sale_id']);
        // Validate receipt template to prevent path traversal
        $receiptTemplate = $this->config['receipt_template'] ?? '';
        if (!Sale_lib::isValidReceiptTemplate($receiptTemplate)) {
            $receiptTemplate = 'receipt_default';
        }
        $data['receipt_template_view'] = $receiptTemplate;
        $pluginData                    = decodePluginData($this->request->getPost('plugin_data'));
        if ($this->sale_lib->is_return_mode()) {
            $originalSaleId = $this->sale_lib->getReturnOriginalSaleId();
            triggerPluginEvent('return_completed', $data['sale_id_num'], $originalSaleId, $pluginData);
        } else {
            triggerPluginEvent('sale_completed', $data['sale_id_num'], $saleType, $pluginData);
        }
        $this->sale_lib->clear_all();

        return view('sales/receipt', $data);
    }

    /**
     * Email PDF invoice to customer. Used in app/Views/sales/form.php, invoice.php, quote.php, tax_invoice.php and work_order.php
     *
     * @noinspection PhpUnused
     */
    public function getSendPdf(int $saleId, string $type = 'invoice'): ResponseInterface
    {
        $personId = $this->session->get('person_id');

        if (!$this->employee->has_grant('reports_sales', $personId)) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => lang('Sales.not_authorized')]);
        }

        if (!in_array($type, SALE_DOCUMENT_TYPES, true)) {
            return $this->response->setStatusCode(400)->setJSON(['success' => false, 'message' => lang('Sales.invoice_unsent'), 'id' => $saleId]);
        }

        try {
            $saleData = $this->_load_sale_data($saleId);
        } finally {
            $this->sale_lib->clear_all();
        }

        $result  = false;
        $message = lang('Sales.invoice_no_email');

        if (!empty($saleData['customer_email'])) {
            $to     = $saleData['customer_email'];
            $number = array_key_exists($type . '_number', $saleData) ? $saleData[$type . '_number'] : '';
            if ($type === 'receipt' && $number === '') {
                $subject = lang('Sales.receipt') . ' - ' . $saleData['sale_id'];
            } else {
                $subject = lang('Sales.' . $type) . ' ' . $number;
            }

            $text   = $this->config['invoice_email_message'];
            $tokens = [
                new Token_invoice_sequence($number),
                new Token_invoice_count('POS ' . $saleData['sale_id']),
                new Token_customer($saleData),
            ];
            $text                 = $this->token_lib->render($text, $tokens);
            $saleData['mimetype'] = $this->email_lib->getLogoMimeType();

            // Build img_tag for email views that need it (receipt_email.php)
            $saleData['img_tag'] = $this->email_lib->buildLogoImgTag();

            // Generate email attachment: invoice in PDF format
            $view = Services::renderer();
            $html = $view->setData($saleData)->render("sales/{$type}_email", $saleData);

            // Load PDF helper
            helper(['dompdf', 'file']);
            $filename = sys_get_temp_dir() . '/' . lang('Sales.' . $type) . '-' . str_replace('/', '-', $number) . '.pdf';
            if (file_put_contents($filename, create_pdf($html)) !== false) {
                $result = $this->email_lib->sendEmail($to, $subject, $text, $filename);
            }

            $message = lang($result ? 'Sales.' . $type . '_sent' : 'Sales.' . $type . '_unsent') . ' ' . $to;
        }

        return $this->response->setJSON(['success' => $result, 'message' => $message, 'id' => $saleId]);
    }

    /**
     * Emails sales receipt to customer. Used in app/Views/sales/receipt.php
     *
     * @noinspection PhpUnused
     */
    public function getSendReceipt(int $saleId): ResponseInterface
    {
        $personId = $this->session->get('person_id');

        if (!$this->employee->has_grant('reports_sales', $personId)) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => lang('Sales.not_authorized')]);
        }

        $saleData = $this->_load_sale_data($saleId);

        $result  = false;
        $message = lang('Sales.receipt_no_email');

        if (!empty($saleData['customer_email'])) {
            $saleData['barcode'] = $this->barcode_lib->generate_receipt_barcode($saleData['sale_id']);
            $saleData['img_tag'] = $this->email_lib->buildLogoImgTag();

            $to      = $saleData['customer_email'];
            $subject = lang('Sales.receipt') . ' - ' . $saleData['sale_id'];

            $view = Services::renderer();
            $text = $view->setData($saleData)->render('sales/receipt_email');

            $result = $this->email_lib->sendEmail($to, $subject, $text);

            $message = lang($result ? 'Sales.receipt_sent' : 'Sales.receipt_unsent') . ' ' . $to;
        }

        $this->sale_lib->clear_all();

        return $this->response->setJSON(['success' => $result, 'message' => $message, 'id' => $saleId]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function _load_customer_data(int $customer_id, array &$data, bool $stats = false): stdClass|string
    {
        $customer_info = '';

        if ($customer_id !== NEW_ENTRY) {
            $customer_info       = $this->customer->getInfo($customer_id);
            $data['customer_id'] = $customer_id;

            if (!empty($customer_info->company_name)) {
                $data['customer'] = $customer_info->company_name;
            } else {
                $data['customer'] = $customer_info->first_name . ' ' . $customer_info->last_name;
            }

            $data['first_name']       = $customer_info->first_name;
            $data['last_name']        = $customer_info->last_name;
            $data['customer_email']   = $customer_info->email;
            $data['customer_address'] = $customer_info->address_1;

            if (!empty($customer_info->zip) || !empty($customer_info->city)) {
                $data['customer_location'] = $customer_info->zip . ' ' . $customer_info->city . "\n" . $customer_info->state;
            } else {
                $data['customer_location'] = '';
            }

            $data['customer_account_number'] = $customer_info->account_number;
            $data['customer_discount']       = $customer_info->discount;
            $data['customer_discount_type']  = $customer_info->discount_type;
            $package_id                      = $this->customer->getInfo($customer_id)->package_id;

            if ($package_id !== null) {
                $package_name                             = $this->customer_rewards->get_name($package_id);
                $points                                   = $this->customer->getInfo($customer_id)->points;
                $data['customer_rewards']['package_id']   = $package_id;
                $data['customer_rewards']['points']       = empty($points) ? 0 : $points;
                $data['customer_rewards']['package_name'] = $package_name;
            }

            if ($stats) {
                $cust_stats             = $this->customer->get_stats($customer_id);
                $data['customer_total'] = $cust_stats instanceof stdClass ? $cust_stats->total : 0;
            }

            $data['customer_info'] = implode("\n", [
                $data['customer'],
                $data['customer_address'],
                $data['customer_location'],
            ]);

            if ($data['customer_account_number']) {
                $data['customer_info'] .= "\n" . lang('Sales.account_number') . ': ' . $data['customer_account_number'];
            }

            if ($customer_info->tax_id !== '') {
                $data['customer_info'] .= "\n" . lang('Sales.tax_id') . ': ' . $customer_info->tax_id;
            }
            $data['tax_id'] = $customer_info->tax_id;
        }

        return $customer_info;
    }

    private function _load_sale_data(int $saleId): array
    {
        $this->sale_lib->clear_all();
        $cash_rounding         = $this->sale_lib->reset_cash_rounding();
        $data['cash_rounding'] = $cash_rounding;

        $sale_info = $this->sale->getInfo($saleId)->getRowArray();
        $this->sale_lib->copy_entire_sale($saleId);
        $data                          = [];
        $data['cart']                  = $this->sale_lib->get_cart();
        $data['payments']              = $this->sale_lib->getPayments();
        $data['selected_payment_type'] = $this->sale_lib->get_payment_type();

        $tax_details                  = $this->tax_lib->get_taxes($data['cart'], $saleId);
        $data['taxes']                = $this->sale->get_sales_taxes($saleId);
        $data['discount']             = $this->sale_lib->get_discount();
        $data['transaction_time']     = to_datetime(strtotime($sale_info['sale_time']));
        $data['transaction_date']     = to_date(strtotime($sale_info['sale_time']));
        $data['show_stock_locations'] = $this->stock_location->showLocations('sales');

        $data['include_hsn'] = (bool) $this->config['include_hsn'];

        // Returns 'subtotal', 'total', 'cash_total', 'payment_total', 'amount_due', 'cash_amount_due', 'payments_cover_total'
        $totals = $this->sale_lib->get_totals($tax_details[0]);
        $this->session->set('cash_adjustment_amount', $totals['cash_adjustment_amount']);
        $data['subtotal']             = $totals['subtotal'];
        $data['payments_total']       = $totals['payment_total'];
        $data['payments_cover_total'] = $totals['payments_cover_total'];
        $data['cash_mode']            = $this->session->get('cash_mode');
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

        $employee_info    = $this->employee->getInfo($this->sale_lib->get_employee());
        $data['employee'] = $employee_info->first_name . ' ' . mb_substr($employee_info->last_name, 0, 1);
        $this->_load_customer_data($this->sale_lib->get_customer(), $data);

        $data['sale_id_num']    = $saleId;
        $data['sale_id']        = 'POS ' . $saleId;
        $data['comments']       = $sale_info['comment'];
        $data['invoice_number'] = $sale_info['invoice_number'];
        $data['quote_number']   = $sale_info['quote_number'];
        $data['sale_status']    = $sale_info['sale_status'];

        $data['company_info'] = implode("\n", [$this->config['address'], $this->config['phone']]);

        if ($this->config['account_number']) {
            $data['company_info'] .= "\n" . lang('Sales.account_number') . ': ' . $this->config['account_number'];
        }
        if ($this->config['tax_id'] !== '') {
            $data['company_info'] .= "\n" . lang('Sales.tax_id') . ': ' . $this->config['tax_id'];
        }

        $data['barcode']           = $this->barcode_lib->generate_receipt_barcode($data['sale_id']);
        $data['print_after_sale']  = false;
        $data['price_work_orders'] = false;

        if ($this->sale_lib->get_mode() === 'sale_invoice') {
            $data['mode_label']        = lang('Sales.invoice');
            $data['customer_required'] = lang('Sales.customer_required');
        } elseif ($this->sale_lib->get_mode() === 'sale_quote') {
            $data['mode_label']        = lang('Sales.quote');
            $data['customer_required'] = lang('Sales.customer_required');
        } elseif ($this->sale_lib->get_mode() === 'sale_work_order') {
            $data['mode_label']        = lang('Sales.work_order');
            $data['customer_required'] = lang('Sales.customer_required');
        } elseif ($this->sale_lib->get_mode() === 'return') {
            $data['mode_label']        = lang('Sales.return');
            $data['customer_required'] = lang('Sales.customer_optional');
        } else {
            $data['mode_label']        = lang('Sales.receipt');
            $data['customer_required'] = lang('Sales.customer_optional');
        }

        $invoice_type = $this->config['invoice_type'];
        if (!Sale_lib::isValidInvoiceType($invoice_type)) {
            $invoice_type = 'invoice';
        }
        $data['invoice_view'] = $invoice_type;

        // Validate receipt template to prevent path traversal
        $receipt_template = $this->config['receipt_template'] ?? '';
        if (!Sale_lib::isValidReceiptTemplate($receipt_template)) {
            $receipt_template = 'receipt_default';
        }
        $data['receipt_template_view'] = $receipt_template;

        return $data;
    }

    private function validateGiftcardCreditForReturn(array $payments, string $total): ?string
    {
        $precision = 0;

        foreach (array_merge([$total], array_column($payments, 'payment_amount')) as $amount) {
            $fraction  = explode('.', (string) $amount, 2)[1] ?? '';
            $precision = max($precision, strlen($fraction));
        }

        $giftcardCredit = '0';

        foreach ($payments as $payment) {
            $splitPayment = explode(':', $payment['payment_type'], 2);
            if ($splitPayment[0] === lang('Sales.giftcard') && bccomp((string) $payment['payment_amount'], '0', $precision) < 0) {
                $giftcardCredit = bcsub($giftcardCredit, (string) $payment['payment_amount'], $precision);
            }
        }

        $returnTotal = bccomp($total, '0', $precision) < 0 ? bcmul($total, '-1', $precision) : $total;

        return bccomp($giftcardCredit, $returnTotal, $precision) > 0
            ? lang('Sales.giftcard_credit_exceeds_return')
            : null;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function reload(array $data = []): ResponseInterface|string
    {
        $data['paymentSubmissionId'] = bin2hex(random_bytes(16));
        $saleId                      = $this->session->get('sale_id');

        if ($saleId === '') {
            $saleId = NEW_ENTRY;
            $this->session->set('sale_id', NEW_ENTRY);
        }
        $cash_rounding = $this->sale_lib->reset_cash_rounding();

        // cash_rounding indicates only that the site is configured for cash rounding
        $data['cash_rounding'] = $cash_rounding;

        $data['cart']  = $this->sale_lib->get_cart();
        $customer_info = $this->_load_customer_data($this->sale_lib->get_customer(), $data, true);

        $data['modes']                  = $this->sale_lib->get_register_mode_options();
        $data['mode']                   = $this->sale_lib->get_mode();
        $data['selected_table']         = $this->sale_lib->get_dinner_table();
        $data['empty_tables']           = $this->sale_lib->get_empty_tables($data['selected_table']);
        $data['stock_locations']        = $this->stock_location->get_allowed_locations('sales');
        $data['stock_location']         = $this->sale_lib->get_sale_location();
        $data['tax_exclusive_subtotal'] = $this->sale_lib->get_subtotal(true, true);
        $tax_details                    = $this->tax_lib->get_taxes($data['cart']);
        $data['taxes']                  = $tax_details[0];
        $data['discount']               = $this->sale_lib->get_discount();
        $data['payments']               = $this->sale_lib->getPayments();

        // Returns 'subtotal', 'total', 'cash_total', 'payment_total', 'amount_due', 'cash_amount_due', 'payments_cover_total'
        $totals = $this->sale_lib->get_totals($tax_details[0]);

        $data['item_count']           = $totals['item_count'];
        $data['total_units']          = $totals['total_units'];
        $data['subtotal']             = $totals['subtotal'];
        $data['total']                = $totals['total'];
        $data['payments_total']       = $totals['payment_total'];
        $data['payments_cover_total'] = $totals['payments_cover_total'];

        // cash_mode indicates whether this sale is going to be processed using cash_rounding
        $cash_mode                    = $this->session->get('cash_mode');
        $data['cash_mode']            = $cash_mode;
        $data['prediscount_subtotal'] = $totals['prediscount_subtotal'];
        $data['cash_total']           = $totals['cash_total'];
        $data['non_cash_total']       = $totals['total'];
        $data['cash_amount_due']      = $totals['cash_amount_due'];
        $data['non_cash_amount_due']  = $totals['amount_due'];

        $data['selected_payment_type'] = $this->sale_lib->get_payment_type();

        if ($data['cash_mode'] && ($data['selected_payment_type'] === lang('Sales.cash') || $data['payments_total'] > 0)) {
            $data['total']      = $totals['cash_total'];
            $data['amount_due'] = $totals['cash_amount_due'];
        } else {
            $data['total']      = $totals['total'];
            $data['amount_due'] = $totals['amount_due'];
        }

        $data['amount_change'] = $data['amount_due'] * -1;

        $data['comment']       = $this->sale_lib->get_comment();
        $data['email_receipt'] = $this->sale_lib->is_email_receipt();

        if ($customer_info && $this->config['customer_reward_enable']) {
            $data['payment_options'] = $this->sale->get_payment_options(true, true);
        } else {
            $data['payment_options'] = $this->sale->get_payment_options();
        }

        $data['reference_code_payment_types'] = get_reference_code_payment_types();

        $data['items_module_allowed'] = $this->employee->has_grant('items', $this->employee->get_logged_in_employee_info()->person_id);
        $data['change_price']         = $this->employee->has_grant('sales_change_price', $this->employee->get_logged_in_employee_info()->person_id);

        $temp_invoice_number = $this->sale_lib->get_invoice_number();
        $invoice_format      = $this->config['sales_invoice_format'];

        if ($temp_invoice_number === null || $temp_invoice_number === '') {
            $temp_invoice_number = $this->token_lib->render($invoice_format, [], false);
        }

        $data['invoice_number'] = $temp_invoice_number;

        $data['print_after_sale']  = $this->sale_lib->is_print_after_sale();
        $data['price_work_orders'] = $this->sale_lib->is_price_work_orders();

        $data['pos_mode'] = $data['mode'] === 'sale' || $data['mode'] === 'return';

        $data['quote_number']      = $this->sale_lib->get_quote_number();
        $data['work_order_number'] = $this->sale_lib->get_work_order_number();
        $data['keyboardShortcuts'] = $this->sale_lib->getKeyShortcuts();

        if ($this->sale_lib->get_mode() === 'sale_invoice') {
            $data['mode_label']        = lang('Sales.invoice');
            $data['customer_required'] = lang('Sales.customer_required');
        } elseif ($this->sale_lib->get_mode() === 'sale_quote') {
            $data['mode_label']        = lang('Sales.quote');
            $data['customer_required'] = lang('Sales.customer_required');
        } elseif ($this->sale_lib->get_mode() === 'sale_work_order') {
            $data['mode_label']        = lang('Sales.work_order');
            $data['customer_required'] = lang('Sales.customer_required');
        } elseif ($this->sale_lib->get_mode() === 'return') {
            $data['mode_label']        = lang('Sales.return');
            $data['customer_required'] = lang('Sales.customer_optional');
        } else {
            $data['mode_label']        = lang('Sales.receipt');
            $data['customer_required'] = lang('Sales.customer_optional');
        }

        return view('sales/register', $data);
    }

    /**
     * Load the sales receipt for a sale. Used in app/Views/sales/form.php
     *
     * @return string
     *
     * @noinspection PhpUnused
     */
    public function getReceipt(int $saleId): ResponseInterface|string
    {
        $personId = $this->session->get('person_id');

        if (!$this->employee->has_grant('reports_sales', $personId)) {
            return redirect()->to('no_access/sales/reports_sales');
        }

        $data = $this->_load_sale_data($saleId);
        $this->sale_lib->clear_all();

        return view('sales/receipt', $data);
    }

    /**
     * Loads the sales invoice for a sale. Used in app/Views/sales/form.php
     *
     * @return string
     *
     * @noinspection PhpUnused
     */
    public function getInvoice(int $saleId): ResponseInterface|string
    {
        $personId = $this->session->get('person_id');

        if (!$this->employee->has_grant('reports_sales', $personId)) {
            return redirect()->to('no_access/sales/reports_sales');
        }

        $data = $this->_load_sale_data($saleId);
        $this->sale_lib->clear_all();

        return view('sales/' . $data['invoice_view'], $data);
    }

    /**
     * Edits an existing sale or work order. Used in app/Views/sales/form.php
     *
     * @return string
     *
     * @throws ReflectionException
     */
    public function getEdit(int $saleId): ResponseInterface|string
    {
        $personId = $this->session->get('person_id');

        if (!$this->employee->has_grant('reports_sales', $personId)) {
            return redirect()->to('no_access/sales/reports_sales');
        }

        $data = [];

        $saleInfo                       = $this->sale->getInfo($saleId)->getRowArray();
        $data['selected_customer_id']   = $saleInfo['customer_id'];
        $data['selected_customer_name'] = $saleInfo['customer_name'];
        $employeeInfo                   = $this->employee->getInfo($saleInfo['employee_id']);
        $data['selected_employee_id']   = $saleInfo['employee_id'];
        $data['selected_employee_name'] = $employeeInfo->first_name . ' ' . $employeeInfo->last_name;
        $data['sale_info']              = $saleInfo;
        $balanceDue                     = round($saleInfo['amount_due'] - $saleInfo['amount_tendered'] + $saleInfo['cash_refund'], totals_decimals(), PHP_ROUND_HALF_UP);

        if (!$this->sale_lib->reset_cash_rounding() && $balanceDue < 0) {
            $balanceDue = 0;
        }

        $data['payments'] = [];

        foreach ($this->sale->getSalePayments($saleId)->getResult() as $payment) {
            foreach (get_object_vars($payment) as $property => $value) {
                $payment->{$property} = $value;
            }
            $data['payments'][] = $payment;
        }

        $data['payment_type_new']   = PAYMENT_TYPE_UNASSIGNED;
        $data['payment_amount_new'] = $balanceDue;

        $data['balance_due'] = $balanceDue !== 0;

        // Don't allow gift card to be a payment option in a sale transaction edit because it's a complex change
        $paymentOptions = $this->sale->get_payment_options(false);

        if ($this->sale_lib->reset_cash_rounding()) {
            $paymentOptions[lang('Sales.cash_adjustment')] = lang('Sales.cash_adjustment');
        }

        $data['payment_options']              = $paymentOptions;
        $data['reference_code_payment_types'] = get_reference_code_payment_types();

        // Set up a slightly modified list of payment types for new payment entry
        $paymentOptions['--'] = lang('Common.none_selected_text');

        $data['new_payment_options'] = $paymentOptions;

        return view('sales/form', $data);
    }

    /**
     * @throws ReflectionException
     */
    public function postDelete(int $saleId = NEW_ENTRY, bool $updateInventory = true): ResponseInterface
    {
        $employeeId = $this->employee->get_logged_in_employee_info()->person_id;
        $hasGrant   = $this->employee->has_grant('sales_delete', $employeeId);

        if (!$hasGrant) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => lang('Sales.not_authorized')]);
        }
        $saleIds = $saleId === NEW_ENTRY ? $this->request->getPost('ids', FILTER_SANITIZE_NUMBER_INT) : [$saleId];
        if ($this->sale->delete_list($saleIds, $employeeId, $updateInventory)) {
            return $this->response->setJSON([
                'success' => true,
                'message' => lang('Sales.successfully_deleted') . ' ' . count($saleIds) . ' ' . lang('Sales.one_or_multiple'),
                'ids'     => $saleIds,
            ]);
        }

        return $this->response->setJSON(['success' => false, 'message' => lang('Sales.unsuccessfully_deleted')]);
    }

    public function restore(int $saleId = NEW_ENTRY, bool $updateInventory = true): ResponseInterface
    {
        $employeeId = $this->employee->get_logged_in_employee_info()->person_id;
        $hasGrant   = $this->employee->has_grant('sales_delete', $employeeId);

        if (!$hasGrant) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => lang('Sales.not_authorized')]);
        }
        $saleIds = $saleId === NEW_ENTRY ? $this->request->getPost('ids', FILTER_SANITIZE_NUMBER_INT) : [$saleId];
        if ($this->sale->restore_list($saleIds, $employeeId, $updateInventory)) {
            return $this->response->setJSON([
                'success' => true,
                'message' => lang('Sales.successfully_restored') . ' ' . count($saleIds) . ' ' . lang('Sales.one_or_multiple'),
                'ids'     => $saleIds,
            ]);
        }

        return $this->response->setJSON(['success' => false, 'message' => lang('Sales.unsuccessfully_restored')]);
    }

    /**
     * This saves the sale from the update sale view (sales/form).
     * It only updates the sales table and payments.
     *
     * @throws ReflectionException
     */
    public function postSave(int $saleId = NEW_ENTRY): ResponseInterface
    {
        $personId = $this->session->get('person_id');

        if (!$this->employee->has_grant('reports_sales', $personId)) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => lang('Sales.not_authorized')]);
        }

        $newdate             = $this->request->getPost('date', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $employeeId          = $this->employee->get_logged_in_employee_info()->person_id;
        $submittedEmployeeId = $this->request->getPost('employee_id', FILTER_SANITIZE_NUMBER_INT);
        $inventory           = model(Inventory::class);
        $dateFormatter       = date_create_from_format($this->config['dateformat'] . ' ' . $this->config['timeformat'], $newdate);
        $saleTime            = $dateFormatter->format('Y-m-d H:i:s');

        $saleData = [
            'sale_time'      => $saleTime,
            'customer_id'    => $this->request->getPost('customer_id') !== '' ? $this->request->getPost('customer_id', FILTER_SANITIZE_NUMBER_INT) : null,
            'comment'        => $this->request->getPost('comment', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
            'invoice_number' => $this->request->getPost('invoice_number') !== '' ? $this->request->getPost('invoice_number', FILTER_SANITIZE_FULL_SPECIAL_CHARS) : null,
        ];

        if ($this->employee->has_grant('employees', $employeeId)) {
            $saleData['employee_id'] = !empty($submittedEmployeeId) ? $submittedEmployeeId : null;
        }

        // Validate reference_code for the new payment if applicable
        $paymentTypeNewCheck   = $this->request->getPost('payment_type_new', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $paymentAmountNewCheck = $this->request->getPost('payment_amount_new');
        if ($paymentTypeNewCheck !== PAYMENT_TYPE_UNASSIGNED && !empty($paymentAmountNewCheck)
            && in_array($paymentTypeNewCheck, get_reference_code_payment_types(), true)) {
            $min   = (int) ($this->config['payment_reference_code_min'] ?? 3);
            $max   = (int) ($this->config['payment_reference_code_max'] ?? 40);
            $rules = [
                'reference_code_new' => "trim|required|alpha_numeric|min_length[{$min}]|max_length[{$max}]",
            ];
            $messages = [
                'reference_code_new' => [
                    'required'      => lang('Sales.must_enter_reference_code'),
                    'alpha_numeric' => lang('Sales.reference_code_invalid_characters'),
                    'min_length'    => lang('Sales.reference_code_length_error'),
                    'max_length'    => lang('Sales.reference_code_length_error'),
                ],
            ];
            if (!$this->validate($rules, $messages)) {
                $errors = $this->validator->getErrors();

                return $this->response->setJSON(['success' => false, 'message' => reset($errors), 'id' => $saleId]);
            }
        }

        // In order to maintain tradition the only element that can change on prior payments is the payment type
        $amountTendered   = 0;
        $numberOfPayments = $this->request->getPost('number_of_payments', FILTER_SANITIZE_NUMBER_INT);

        for ($i = 0; $i < $numberOfPayments; $i++) {
            $isStoredPayment = false;
            $paymentId       = $this->request->getPost("payment_id_{$i}", FILTER_SANITIZE_NUMBER_INT);
            $paymentType     = $this->request->getPost("payment_type_{$i}", FILTER_SANITIZE_FULL_SPECIAL_CHARS);
            $paymentAmount   = parse_decimals($this->request->getPost("payment_amount_{$i}"));
            $refundType      = $this->request->getPost("refund_type_{$i}", FILTER_SANITIZE_FULL_SPECIAL_CHARS);
            $cashRefund      = parse_decimals($this->request->getPost("refund_amount_{$i}"));

            // Existing payments: amounts must come from the database, not the request.
            // The code comment above states only the payment type may change for past payments.
            if ($paymentId !== NEW_ENTRY) {
                $existingPayment = db_connect()->table('sales_payments')
                    ->where('payment_id', $paymentId)->get()->getRowArray();
                if ($existingPayment) {
                    $paymentAmount   = $existingPayment['payment_amount'];
                    $cashRefund      = $existingPayment['cash_refund'];
                    $isStoredPayment = true;
                }
            }

            $referenceCode = $this->request->getPost("reference_code_{$i}", FILTER_SANITIZE_FULL_SPECIAL_CHARS) ?: null;

            $cashAdjustment = $paymentType === lang('Sales.cash_adjustment') ? CASH_ADJUSTMENT_TRUE : CASH_ADJUSTMENT_FALSE;

            if (!$cashAdjustment) {
                $amountTendered += $paymentAmount - $cashRefund;
            }

            // Non-cash positive refund amounts
            if (empty(strstr($refundType, (string) lang('Sales.cash'))) && $cashRefund > 0 && !$isStoredPayment) {
                // Change it to be a new negative payment (a "non-cash refund")
                $paymentType = $refundType;
                $paymentAmount -= $cashRefund;
                $cashRefund = 0.00;
            }

            $saleData['payments'][] = [
                'payment_id'      => $paymentId,
                'payment_type'    => $paymentType,
                'payment_amount'  => $paymentAmount,
                'cash_refund'     => $cashRefund,
                'cash_adjustment' => $cashAdjustment,
                'employee_id'     => $employeeId,
                'reference_code'  => $referenceCode,
            ];
        }

        $paymentId        = NEW_ENTRY;
        $paymentAmountNew = $this->request->getPost('payment_amount_new');
        $paymentType      = $this->request->getPost('payment_type_new', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $referenceCodeNew = $this->request->getPost('reference_code_new', FILTER_SANITIZE_FULL_SPECIAL_CHARS) ?: null;

        if ($paymentType !== PAYMENT_TYPE_UNASSIGNED && !empty($paymentAmountNew)) {
            $paymentAmount = parse_decimals($paymentAmountNew);
            $cashRefund    = 0;
            if ($paymentType === lang('Sales.cash_adjustment')) {
                $cashAdjustment = CASH_ADJUSTMENT_TRUE;
            } else {
                $cashAdjustment = CASH_ADJUSTMENT_FALSE;
                $amountTendered += $paymentAmount;
                $saleInfo = $this->sale->getInfo($saleId)->getRowArray();

                if ($amountTendered > $saleInfo['amount_due']) {
                    $cashRefund = $amountTendered - $saleInfo['amount_due'];
                }
            }

            $saleData['payments'][] = [
                'payment_id'      => $paymentId,
                'payment_type'    => $paymentType,
                'payment_amount'  => $paymentAmount,
                'cash_refund'     => $cashRefund,
                'cash_adjustment' => $cashAdjustment,
                'employee_id'     => $employeeId,
                'reference_code'  => $referenceCodeNew,
            ];
        }

        $inventory->update('POS ' . $saleId, ['trans_date' => $saleTime]);
        if ($this->sale->update($saleId, $saleData)) {
            return $this->response->setJSON(['success' => true, 'message' => lang('Sales.successfully_updated'), 'id' => $saleId]);
        }

        return $this->response->setJSON(['success' => false, 'message' => lang('Sales.unsuccessfully_updated'), 'id' => $saleId]);
    }

    /**
     * This is used to cancel a suspended pos sale, quote.
     * Completed sales (POS Sales or Invoiced Sales) can not be removed from the system
     * Work orders can be canceled but are not physically removed from the sales history.
     * Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     *
     * @throws ReflectionException
     * @noinspection PhpUnused
     */
    public function postCancel(): ResponseInterface|string
    {
        $saleId = $this->sale_lib->get_sale_id();

        if ($saleId === NEW_ENTRY || $saleId === '') {
            $this->sale_lib->remove_temp_items();
        } elseif ($this->sale->cancelSuspendedSale($saleId)) {
            $sale_type = $this->sale_lib->getSaleType();

            if ($this->config['dinner_table_enable']) {
                $dinner_table = $this->sale_lib->get_dinner_table();
                $this->dinner_table->release($dinner_table);
            }

            if ($sale_type !== SALE_TYPE_WORK_ORDER) {
                $this->session->set('sale_id', NEW_ENTRY);
            }
        }

        $this->sale_lib->clear_all();

        return $this->reload();
    }

    /**
     * Discards the suspended sale. Used in app/Views/sales/quote.php
     *
     * @return ResponseInterface
     *
     * @noinspection PhpUnused
     */
    public function postDiscardSuspendedSale(): ResponseInterface|string
    {
        $suspended_id = $this->sale_lib->get_suspended_id();
        $this->sale_lib->clear_all();
        $this->sale->delete_suspended_sale($suspended_id);

        return $this->reload();
    }

    /**
     * Suspend the current sale.
     * If the current sale is already suspended then update the existing suspended sale otherwise create
     * it as a new suspended sale. Used in app/Views/sales/register.php
     *
     * @noinspection PhpUnused
     */
    public function postSuspend(): ResponseInterface|string
    {
        $saleId            = $this->sale_lib->get_sale_id();
        $dinner_table      = $this->sale_lib->get_dinner_table();
        $cart              = $this->sale_lib->get_cart();
        $payments          = $this->sale_lib->getPayments();
        $employeeId        = $this->employee->get_logged_in_employee_info()->person_id;
        $customer_id       = $this->sale_lib->get_customer();
        $invoice_number    = $this->sale_lib->get_invoice_number();
        $work_order_number = $this->sale_lib->get_work_order_number();
        $quote_number      = $this->sale_lib->get_quote_number();
        $sale_type         = $this->sale_lib->getSaleType();

        if ($sale_type === '') {
            $sale_type = SALE_TYPE_POS;
        }

        $comment     = $this->sale_lib->get_comment();
        $sale_status = SUSPENDED;

        $data        = [];
        $sales_taxes = [[], []];

        $saleIdNum = $this->sale->save_value($saleId, $sale_status, $cart, $customer_id, $employeeId, $comment, $invoice_number, $work_order_number, $quote_number, $sale_type, $payments, $dinner_table, $sales_taxes);

        if ($saleIdNum === INSUFFICIENT_GIFTCARD_BALANCE) {
            $data['error'] = lang('Sales.insufficient_giftcard_balance');
        } elseif ($saleIdNum === INSUFFICIENT_REWARD_POINTS) {
            $data['error'] = lang('Sales.insufficient_reward_points');
        } elseif ($saleIdNum === NEW_ENTRY) {
            $data['error'] = lang('Sales.unsuccessfully_suspended_sale');
            $this->sale_lib->clear_all();
        } else {
            $data['success'] = lang('Sales.successfully_suspended_sale');
            $this->sale_lib->clear_all();
        }

        return $this->reload($data);
    }

    /**
     * List suspended sales
     */
    public function getSuspended(): string
    {
        $data                    = [];
        $customer_id             = $this->sale_lib->get_customer();
        $data['suspended_sales'] = $this->sale->get_all_suspended($customer_id);

        return view('sales/suspended', $data);
    }

    /**
     * Unsuspended sales are now left in the tables and are only removed
     * when they are intentionally cancelled. Used in app/Views/sales/suspended.php.
     *
     * @return ResponseInterface
     *
     * @noinspection PhpUnused
     */
    public function postUnsuspend(): ResponseInterface|string
    {
        $personId = $this->session->get('person_id');

        if (!$this->employee->has_grant('reports_sales', $personId)) {
            return $this->response->setStatusCode(403)
                ->setJSON(['success' => false, 'message' => lang('Sales.not_authorized')]);
        }

        $saleId = $this->request->getPost('suspended_sale_id', FILTER_SANITIZE_NUMBER_INT);

        if ($saleId > 0 && $this->sale->getSaleStatus($saleId) === SUSPENDED) {
            $this->sale_lib->clear_all();
            $this->sale_lib->copy_entire_sale($saleId);
        }

        // Set current register mode to reflect that of unsuspended order type
        $this->change_register_mode($this->sale_lib->getSaleType());

        return $this->reload();
    }

    /**
     * Show Keyboard shortcut modal. Used in app/Views/sales/register.php
     *
     * @noinspection PhpUnused
     */
    public function getSalesKeyboardHelp(): string
    {
        return view('sales/help', [
            'keyboardShortcuts' => $this->sale_lib->getKeyShortcuts(),
        ]);
    }

    /**
     * Check the validity of an invoice number. Used in app/Views/sales/form.php.
     *
     * @noinspection PhpUnused
     */
    public function postCheckInvoiceNumber(): ResponseInterface
    {
        $saleId         = $this->request->getPost('sale_id', FILTER_SANITIZE_NUMBER_INT);
        $invoice_number = $this->request->getPost('invoice_number', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $exists         = !empty($invoice_number) && $this->sale->check_invoice_number_exists($invoice_number, $saleId);

        return $this->response->setJSON(!$exists ? 'true' : 'false');
    }

    public function get_filtered(array $cart): array
    {
        $filtered_cart = [];

        foreach ($cart as $id => $item) {
            if ($item['print_option'] === PRINT_ALL) { // Always include
                $filtered_cart[$id] = $item;
            } elseif ($item['print_option'] === PRINT_PRICED && $item['price'] !== 0) {  // Include only if the price is not zero
                $filtered_cart[$id] = $item;
            }
            // print_option 2 is never included
        }

        return $filtered_cart;
    }

    /**
     * Update the item number in the register. Used in app/Views/sales/register.php
     *
     * @noinspection PhpUnused
     */
    public function postChangeItemNumber(): ResponseInterface
    {
        return $this->postChangeItemField('item_number', 'item_id', 'item_number');
    }

    /**
     * Change a given item name. Used in app/Views/sales/register.php.
     *
     * @noinspection PhpUnused
     */
    public function postChangeItemName(): ResponseInterface
    {
        return $this->postChangeItemField('item_name', 'item_id', 'name');
    }

    /**
     * Update the given item description.  Used in app/Views/sales/register.php
     *
     * @noinspection PhpUnused
     */
    public function postChangeItemDescription(): ResponseInterface
    {
        return $this->postChangeItemField('item_description', 'item_id', 'description');
    }

    /**
     * Change an item field (name, description, or item_number).
     * Allowed when the item's current type is ITEM_TEMP, or the user holds the items grant.
     */
    private function postChangeItemField(string $requestKey, string $idKey, string $cartField): ResponseInterface
    {
        $itemId     = $this->request->getPost($idKey, FILTER_SANITIZE_NUMBER_INT);
        $fieldValue = $this->request->getPost($requestKey, FILTER_SANITIZE_FULL_SPECIAL_CHARS);

        $cart       = $this->sale_lib->get_cart();
        $line       = $this->search_cart_for_item_id($itemId, $cart);
        $itemInfo   = $this->item->getInfo($itemId);
        $isTempItem = isset($itemInfo->item_type) && (int) $itemInfo->item_type === ITEM_TEMP;

        if ((!$isTempItem || $line === null) && !$this->employee->has_grant('items', $this->employee->get_logged_in_employee_info()->person_id)) {
            return $this->response->setJSON(['success' => false, 'message' => lang('Sales.not_authorized')]);
        }

        switch ($cartField) {
            case 'item_number':
                $this->item->update_item_number($itemId, $fieldValue);
                break;

            case 'name':
                $this->item->update_item_name($itemId, $fieldValue);
                break;

            case 'description':
                $this->item->update_item_description($itemId, $fieldValue);
                break;
        }

        if ($line !== null) {
            $cart[$line][$cartField] = $fieldValue;
        }
        $this->sale_lib->set_cart($cart);

        return $this->response->setJSON(['success' => true]);
    }

    public function search_cart_for_item_id(int $search_item_id, array $shopping_cart): int|string|null
    {
        foreach ($shopping_cart as $key => $val) {
            if ((string) $val['item_id'] === (string) $search_item_id) {
                return $key;
            }
        }

        return null;
    }
}
