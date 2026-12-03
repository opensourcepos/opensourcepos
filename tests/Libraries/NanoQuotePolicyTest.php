<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\Nano\Amount;
use App\Libraries\Nano\Binding;
use App\Libraries\Nano\PaymentGateway;
use App\Libraries\Nano\QuotePolicy;
use PHPUnit\Framework\TestCase;

/**
 * A stored Nano quote keeps what the payer was shown: re-showing Nano for an
 * unchanged sale returns that quote rather than a re-priced one, the block is
 * checked against the account stored with the quote, and a sale takes one
 * Nano payment so no block is claimed without its hash being kept. Pure: no
 * database, container or network.
 */
final class NanoQuotePolicyTest extends TestCase
{
    private const BURN = 'nano_1111111111111111111111111111111111111111111111111111hifc8npp';
    private const OTHER = 'nano_3t6k35gi95xu6tergt6p69ck76ogmitsa8mnijtpxm9fkcm736xtoncuohr3';
    private const PRICE_RAW = '50000000000000000000000000000'; // 0.05 XNO
    private const ORDER = 'order-0001';

    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $path) {
            @unlink($path);
        }
        $this->tempFiles = [];
    }

    /**
     * @param array<string, string> $overrides
     *
     * @return array<string, mixed>
     */
    private function settings(array $overrides = []): array
    {
        $path = sys_get_temp_dir() . '/nano-quote-test-' . bin2hex(random_bytes(8)) . '.log';
        $this->tempFiles[] = $path;

        return array_merge([
            'nano_enabled'               => '1',
            'nano_account'               => self::BURN,
            'nano_node_url'              => 'http://127.0.0.1:7076',
            'nano_xno_price'             => '0.05',
            'nano_replay_window_seconds' => '86400',
            'nano_claims_path'           => $path,
        ], $overrides);
    }

    /**
     * A confirmed send of PRICE_RAW to $payTo carrying ORDER's commitment.
     *
     * @return array<string, mixed>
     */
    private function sendTo(string $payTo): array
    {
        return [
            'block_account'   => self::OTHER,
            'amount'          => self::PRICE_RAW,
            'confirmed'       => 'true',
            'subtype'         => 'send',
            'local_timestamp' => '1763200000',
            'contents'        => [
                'link_as_account' => $payTo,
                'representative'  => Binding::representativeAccount(self::ORDER, $payTo, self::PRICE_RAW),
            ],
        ];
    }

    public function testRawToXnoIsTheExactInverseOfXnoToRaw(): void
    {
        $this->assertSame('0.05', Amount::rawToXno(self::PRICE_RAW));
        $this->assertSame('1', Amount::rawToXno('1000000000000000000000000000000'));
        $this->assertSame('0.000000000000000000000000000001', Amount::rawToXno('1'));
        $this->assertSame('0', Amount::rawToXno('0'));
        foreach (['12.5', '0.000123', '340282366.920938463463374607431768211455'] as $xno) {
            $this->assertSame($xno, Amount::rawToXno(Amount::xnoToRaw($xno)));
        }
    }

    public function testAStoredQuoteIsReusedOnlyForTheSameAmountDue(): void
    {
        $quote = ['order_ref' => self::ORDER, 'price_raw' => self::PRICE_RAW, 'amount_due' => '1.00'];

        $this->assertTrue(QuotePolicy::reusable($quote, '1.00'));
        $this->assertTrue(QuotePolicy::reusable($quote, '1'));
        $this->assertTrue(QuotePolicy::reusable($quote, '01.000'));
        $this->assertFalse(QuotePolicy::reusable($quote, '1.01'));
        $this->assertFalse(QuotePolicy::reusable($quote, '0.99'));
        $this->assertFalse(QuotePolicy::reusable($quote, '-1.00'));
        $this->assertFalse(QuotePolicy::reusable($quote, '1e0'));
        $this->assertFalse(QuotePolicy::reusable(null, '1.00'));
        $this->assertFalse(QuotePolicy::reusable(['order_ref' => self::ORDER, 'amount_due' => '1.00'], '1.00'));
        $this->assertFalse(QuotePolicy::reusable(['order_ref' => '', 'price_raw' => self::PRICE_RAW, 'amount_due' => '1.00'], '1.00'));
        $this->assertFalse(QuotePolicy::reusable(['order_ref' => self::ORDER, 'price_raw' => '0.05', 'amount_due' => '1.00'], '1.00'));
    }

    public function testReshowingAQuoteAfterAPriceChangeGivesTheStoredRequest(): void
    {
        // Quoted at 0.05 XNO per unit; the operator then changes the price.
        $before = (new PaymentGateway($this->settings()))->quote(self::ORDER, '1.00');
        $after = new PaymentGateway($this->settings(['nano_xno_price' => '0.07']));

        // A fresh quote would now ask for a different amount ...
        $this->assertSame('70000000000000000000000000000', $after->quote(self::ORDER, '1.00')['amount_raw']);

        // ... but the stored quote, shown again, is exactly what the payer saw.
        $this->assertSame($before, $after->requestFor(self::ORDER, $before['amount_raw'], $before['account']));
    }

    public function testTheBlockIsCheckedAgainstTheAccountStoredWithTheQuote(): void
    {
        // Quoted while the operator's account was OTHER; then changed to BURN.
        $quoted = (new PaymentGateway($this->settings(['nano_account' => self::OTHER])))->quote(self::ORDER, '1.00');
        $this->assertSame(self::OTHER, $quoted['account']);

        $gateway = new PaymentGateway(
            $this->settings(),
            fn (string $h): array => $this->sendTo(self::OTHER),
            static fn (): int => 1763200100
        );

        // Without the stored account the block to OTHER cannot verify ...
        $this->assertFalse($gateway->verify(str_repeat('5', 64), self::ORDER, self::PRICE_RAW)['ok']);
        // ... with it, the block the payer sent from the quote does.
        $this->assertTrue($gateway->verify(str_repeat('5', 64), self::ORDER, self::PRICE_RAW, self::OTHER)['ok']);
    }

    public function testAStoredAccountDoesNotWidenWhatIsAccepted(): void
    {
        $gateway = new PaymentGateway(
            $this->settings(),
            fn (string $h): array => $this->sendTo(self::BURN),
            static fn (): int => 1763200100
        );

        // A block to BURN does not pay a quote stored for OTHER.
        $this->assertFalse($gateway->verify(str_repeat('6', 64), self::ORDER, self::PRICE_RAW, self::OTHER)['ok']);

        // A stored account with a bad checksum is refused, not ignored.
        $bad = substr(self::OTHER, 0, -1) . (substr(self::OTHER, -1) === '3' ? '4' : '3');
        $result = $gateway->verify(str_repeat('6', 64), self::ORDER, self::PRICE_RAW, $bad);
        $this->assertFalse($result['ok']);
        $this->assertSame('The Nano account stored with this quote is not a valid nano_ address.', $result['error']);

        // An empty stored account means the configured one (older saved quotes).
        $this->assertTrue($gateway->verify(str_repeat('6', 64), self::ORDER, self::PRICE_RAW, '')['ok']);
    }

    public function testRequestForRefusesAZeroOrNonRawAmount(): void
    {
        $gateway = new PaymentGateway($this->settings());
        foreach (['0', '0.05', '-5', ''] as $raw) {
            $threw = false;
            try {
                $gateway->requestFor(self::ORDER, $raw);
            } catch (\InvalidArgumentException) {
                $threw = true;
            }
            $this->assertTrue($threw, "raw '$raw' must be refused");
        }
    }

    public function testASaleTakesOneNanoPayment(): void
    {
        $this->assertFalse(QuotePolicy::hasNanoPayment([], 'Nano'));
        $this->assertFalse(QuotePolicy::hasNanoPayment(['Cash' => ['payment_type' => 'Cash', 'payment_amount' => '1']], 'Nano'));
        $this->assertTrue(QuotePolicy::hasNanoPayment(['Nano' => ['payment_type' => 'Nano', 'payment_amount' => '1']], 'Nano'));
        $this->assertTrue(QuotePolicy::hasNanoPayment(['x' => ['payment_type' => 'Nano']], 'Nano'));
    }

    /**
     * What the register does with a block hash: try each quote the payer was
     * shown, current first, and return the one the block pays (or null).
     *
     * @param array<string, mixed> $quote
     * @return array<string, string>|null
     */
    private function creditedQuote(PaymentGateway $gateway, array $quote, string $hash): ?array
    {
        foreach (QuotePolicy::candidates($quote) as $candidate) {
            if ($gateway->verify($hash, (string) $quote['order_ref'], $candidate['price_raw'], $candidate['account'] ?? null)['ok']) {
                return $candidate;
            }
        }

        return null;
    }

    public function testARepricedQuoteKeepsTheEarlierOneCreditable(): void
    {
        // Shown 0.05 XNO for 1.00; then a price-only change makes it 1.40 and
        // Nano is selected again, at 0.07 XNO. The payer had already sent 0.05.
        $first = ['order_ref' => self::ORDER, 'price_raw' => self::PRICE_RAW, 'amount_due' => '1.00', 'account' => self::BURN];
        $second = QuotePolicy::supersede($first, ['order_ref' => self::ORDER, 'price_raw' => '70000000000000000000000000000', 'amount_due' => '1.40', 'account' => self::BURN]);

        $this->assertSame([['price_raw' => self::PRICE_RAW, 'amount_due' => '1.00', 'account' => self::BURN]], $second['earlier']);

        $gateway = new PaymentGateway(
            $this->settings(),
            fn (string $h): array => $this->sendTo(self::BURN),
            static fn (): int => 1763200100
        );

        // The 0.05 block pays the earlier quote and is credited at its 1.00,
        // not at the 1.40 now due.
        $paid = $this->creditedQuote($gateway, $second, str_repeat('7', 64));
        $this->assertNotNull($paid);
        $this->assertSame('1.00', $paid['amount_due']);

        // A retry of the same block for the same sale settles the same quote
        // (the claim is idempotent; the register takes one Nano payment).
        $this->assertSame($paid, $this->creditedQuote($gateway, $second, str_repeat('7', 64)));
    }

    public function testABlockForNoShownQuoteIsStillRefused(): void
    {
        // The block sends 0.05 XNO, but the payer was only ever shown 0.07.
        $quote = QuotePolicy::supersede(null, ['order_ref' => self::ORDER, 'price_raw' => '70000000000000000000000000000', 'amount_due' => '1.40', 'account' => self::BURN]);
        $this->assertFalse(array_key_exists('earlier', $quote));

        $gateway = new PaymentGateway(
            $this->settings(),
            fn (string $h): array => $this->sendTo(self::BURN),
            static fn (): int => 1763200100
        );
        $this->assertNull($this->creditedQuote($gateway, $quote, str_repeat('8', 64)));
    }

    public function testEarlierQuotesAreCappedDedupedAndKeptToOneOrder(): void
    {
        $q = null;
        foreach (['1', '2', '3', '4', '5'] as $i) {
            $q = QuotePolicy::supersede($q, ['order_ref' => self::ORDER, 'price_raw' => $i . '0000000000000000000000000000', 'amount_due' => $i . '.00']);
        }
        // Newest first, at most KEEP_EARLIER.
        $this->assertSame(['4.00', '3.00', '2.00'], array_column($q['earlier'], 'amount_due'));

        // Re-showing an earlier price does not list it twice or beside itself.
        $again = QuotePolicy::supersede($q, ['order_ref' => self::ORDER, 'price_raw' => '40000000000000000000000000000', 'amount_due' => '4.00']);
        $this->assertSame(['5.00', '3.00', '2.00'], array_column($again['earlier'], 'amount_due'));

        // Another order reference starts with no earlier quotes.
        $other = QuotePolicy::supersede($q, ['order_ref' => 'order-0002', 'price_raw' => '60000000000000000000000000000', 'amount_due' => '6.00']);
        $this->assertFalse(array_key_exists('earlier', $other));

        // Malformed stored entries (restored from a file) are dropped.
        $restored = ['order_ref' => self::ORDER, 'price_raw' => self::PRICE_RAW, 'amount_due' => '1.00', 'earlier' => [
            ['price_raw' => '0.05', 'amount_due' => '1.00'],
            ['price_raw' => '0', 'amount_due' => '1.00'],
            ['price_raw' => self::PRICE_RAW, 'amount_due' => '-1'],
            'junk',
            ['price_raw' => '20000000000000000000000000000', 'amount_due' => '0.40'],
        ]];
        $this->assertSame([['price_raw' => '20000000000000000000000000000', 'amount_due' => '0.40']], QuotePolicy::earlierOf($restored));
        $this->assertSame(2, count(QuotePolicy::candidates($restored)));
    }

    public function testASavedQuoteIsDiscardedOnlyOnceTheSaleLeftSuspended(): void
    {
        $suspended = 1;
        $this->assertTrue(QuotePolicy::mayDiscardSavedQuote(2, $suspended));  // cancelled
        $this->assertTrue(QuotePolicy::mayDiscardSavedQuote(0, $suspended));  // completed
        $this->assertFalse(QuotePolicy::mayDiscardSavedQuote($suspended, $suspended)); // the status change did not land
        $this->assertFalse(QuotePolicy::mayDiscardSavedQuote(null, $suspended)); // the row could not be read
    }
}
