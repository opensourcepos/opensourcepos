<?php

namespace App\Plugins\NanoPlugin\Controllers;

use App\Controllers\Secure_Controller;
use App\Libraries\Sale_lib;
use App\Plugins\NanoPlugin\NanoPlugin;
use CodeIgniter\HTTP\ResponseInterface;
use Config\OSPOS;

/**
 * Register endpoints of the Nano plugin: show the exact amount to send, and
 * credit a payment once its send block verifies.
 */
class NanoController extends Secure_Controller
{
    private readonly Sale_lib $saleLib;

    public function __construct()
    {
        parent::__construct('sales');
        $this->saleLib = new Sale_lib();
    }

    private function provider(): ?NanoPlugin
    {
        helper('payment');
        $plugin = get_payment_provider('nano');

        return ($plugin instanceof NanoPlugin && $plugin->isAvailable()) ? $plugin : null;
    }

    /**
     * The amount a Nano payment must cover. Cash rounding is left out: adding a
     * Nano payment turns cash mode off (Sale_lib::addPayment), so a quote of the
     * cash-rounded balance would leave the rounding difference due afterwards.
     * The tiny-residue rule of Sale_lib::get_amount_due() is kept.
     */
    public static function amountDue(Sale_lib $saleLib): string
    {
        $amountDue = bcsub($saleLib->get_total(false), $saleLib->get_payments_total());
        $precision = totals_decimals();

        return bccomp((string) round((float) $amountDue, $precision, PHP_ROUND_HALF_UP), '0', $precision) === 0 ? '0' : $amountDue;
    }

    /**
     * The exact amount (XNO and raw), account and representative for the
     * in-progress sale. The quote is stored server side with the sale, so this
     * is POST only (CSRF-checked, like every state-changing action).
     *
     * @noinspection PhpUnused
     */
    public function postPaymentRequest(): ResponseInterface
    {
        $provider = $this->provider();
        if ($provider === null) {
            return $this->response->setStatusCode(404)->setJSON(['error' => lang('NanoPlugin.not_enabled')]);
        }

        $amountDue = self::amountDue($this->saleLib);
        $store = NanoPlugin::quoteStore();
        $quote = $store->get();

        // Keep the order reference only while the quote still describes this
        // sale: the payer may already have sent a block bound to it.
        $orderRef = ($quote !== null && bccomp((string) $quote['amount_due'], $amountDue, totals_decimals()) === 0)
            ? (string) $quote['order_ref']
            : bin2hex(random_bytes(16));

        $result = $provider->provider()->quote($orderRef, $amountDue);
        if (!$result['success']) {
            return $this->response->setStatusCode(422)->setJSON(['error' => $result['error']]);
        }

        $store->set([
            'order_ref'  => $orderRef,
            'price_raw'  => (string) $result['request']['amount_raw'],
            'amount_due' => $amountDue,
        ] + ($quote !== null && $quote['order_ref'] === $orderRef && isset($quote['suspended_sale_id'])
            ? ['suspended_sale_id' => (int) $quote['suspended_sale_id']] : []));

        if (!$store->resaveSuspended()) {
            log_message('error', sprintf(
                'Could not update the saved Nano quote of suspended sale %d (order_ref=%s, price_raw=%s).',
                $store->get()['suspended_sale_id'] ?? 0,
                $orderRef,
                (string) $result['request']['amount_raw']
            ));
        }

        return $this->response->setJSON($result['request']);
    }

    /**
     * Verify the entered block and credit the quoted sale-currency amount.
     * The posted amount is never used: the block pays exactly the quote.
     *
     * @noinspection PhpUnused
     */
    public function postAddPayment(): ResponseInterface
    {
        $provider = $this->provider();
        if ($provider === null) {
            return $this->response->setStatusCode(404)->setJSON(['success' => false, 'message' => lang('NanoPlugin.not_enabled')]);
        }

        $blockHash = trim((string) $this->request->getPost('block_hash'));
        $store = NanoPlugin::quoteStore();
        $quote = $store->get();

        if ($blockHash === '') {
            return $this->response->setJSON(['success' => false, 'message' => lang('NanoPlugin.enter_block_hash')]);
        }
        if ($quote === null) {
            return $this->response->setJSON(['success' => false, 'message' => lang('NanoPlugin.not_initiated')]);
        }
        if (bccomp((string) $quote['amount_due'], self::amountDue($this->saleLib), totals_decimals()) !== 0) {
            return $this->response->setJSON(['success' => false, 'message' => lang('NanoPlugin.quote_changed')]);
        }

        $result = $provider->processCallback([
            'block_hash' => $blockHash,
            'order_ref'  => $quote['order_ref'],
            'price_raw'  => $quote['price_raw'],
            'amount'     => (string) $quote['amount_due'],
            'currency'   => (string) (config(OSPOS::class)->settings['currency_code'] ?? ''),
        ]);

        if (!$result['success']) {
            return $this->response->setJSON(['success' => false, 'message' => lang('NanoPlugin.payment_refused', [$result['error']])]);
        }

        $label = NanoPlugin::paymentTypeLabel();
        $this->saleLib->addPayment($label, (string) $quote['amount_due'], strtoupper($blockHash));
        session()->set('nano_plugin_verified', $this->saleLib->getPayments()[$label] ?? null);
        $store->forgetSuspended($quote);
        $store->clear();

        return $this->response->setJSON(['success' => true]);
    }
}
