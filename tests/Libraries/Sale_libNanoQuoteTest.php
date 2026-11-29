<?php

namespace Tests\Libraries;

use App\Libraries\Sale_lib;
use App\Models\Attribute;
use App\Models\Customer;
use App\Models\Dinner_table;
use App\Models\Item;
use App\Models\Item_kit_items;
use App\Models\Item_quantity;
use App\Models\Item_taxes;
use App\Models\Sale;
use App\Models\Stock_location;
use CodeIgniter\Config\Factories;
use CodeIgniter\Test\CIUnitTestCase;
use Tests\Support\OsposConfigFixtureTrait;

/**
 * The Nano quote kept with a suspended sale: it is saved on suspend, survives
 * every unsuspend, and goes away only when the sale is completed or
 * cancelled or the quote is paid or replaced. A suspension whose quote could
 * not be saved is not reported as done and keeps the quote in the register.
 * Session and file-system only; no database.
 */
class Sale_libNanoQuoteTest extends CIUnitTestCase
{
    use OsposConfigFixtureTrait;

    private Sale_lib $saleLib;

    private int $saleId;

    private const QUOTE = [
        'order_ref'  => '0123456789abcdef0123456789abcdef',
        'price_raw'  => '50000000000000000000000000000',
        'amount_due' => '1.00',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->injectOsposSettings([
            'cash_rounding_code' => '',
            'cash_decimals'      => 2,
            'currency_decimals'  => 2,
            'tax_decimals'       => 2,
            'quantity_decimals'  => 2,
        ]);

        foreach ([
            Attribute::class,
            Customer::class,
            Dinner_table::class,
            Item::class,
            Item_kit_items::class,
            Item_quantity::class,
            Item_taxes::class,
            Sale::class,
            Stock_location::class,
        ] as $modelClass) {
            $mock = $this->getMockBuilder($modelClass)
                ->disableOriginalConstructor()
                ->getMock();
            Factories::injectMock('models', $modelClass, $mock);
        }

        session()->destroy();
        $this->saleLib = new Sale_lib();
        // A sale id no real fixture uses, so the saved-quote file is our own.
        $this->saleId = random_int(900000000, 999999999);
    }

    protected function tearDown(): void
    {
        $path = $this->savedPath();
        if (is_dir($path)) {
            rmdir($path);
        } elseif (is_file($path)) {
            unlink($path);
        }
        Factories::reset();
        parent::tearDown();
    }

    private function savedPath(): string
    {
        return WRITEPATH . 'nano/suspended/' . $this->saleId . '.json';
    }

    public function testSuspendSavesTheQuoteAndResetsTheRegister(): void
    {
        $this->saleLib->set_nano_quote(self::QUOTE);

        $this->assertTrue($this->saleLib->finish_suspend($this->saleId));
        $this->assertFileExists($this->savedPath());
        $this->assertNull($this->saleLib->get_nano_quote());
    }

    public function testAFailedQuoteSaveIsNotASuccessAndKeepsTheQuote(): void
    {
        $this->saleLib->set_nano_quote(self::QUOTE);
        // A directory where the quote file must go makes the save fail.
        mkdir($this->savedPath(), 0700, true);

        $this->assertFalse($this->saleLib->finish_suspend($this->saleId));
        $this->assertSame(self::QUOTE, $this->saleLib->get_nano_quote());
        // The register now points at the saved row, so a retry updates it.
        $this->assertSame($this->saleId, $this->saleLib->get_sale_id());
    }

    public function testTheSavedQuoteSurvivesRepeatedUnsuspends(): void
    {
        $this->saleLib->set_nano_quote(self::QUOTE);
        $this->assertTrue($this->saleLib->finish_suspend($this->saleId));

        for ($i = 0; $i < 2; $i++) {
            $this->saleLib->clear_all();
            $this->saleLib->restore_nano_quote($this->saleId);
            $this->assertSame(self::QUOTE, $this->saleLib->get_nano_quote());
            $this->assertFileExists($this->savedPath());
        }
    }

    public function testReshowingTheSameQuoteKeepsTheSavedCopy(): void
    {
        $this->saleLib->set_nano_quote(self::QUOTE);
        $this->assertTrue($this->saleLib->finish_suspend($this->saleId));
        $this->saleLib->restore_nano_quote($this->saleId);
        session()->set('sale_id', $this->saleId);

        $this->saleLib->set_nano_quote(self::QUOTE);
        $this->assertFileExists($this->savedPath());
    }

    public function testAReplacedQuoteDiscardsTheSavedCopy(): void
    {
        $this->saleLib->set_nano_quote(self::QUOTE);
        $this->assertTrue($this->saleLib->finish_suspend($this->saleId));
        $this->saleLib->restore_nano_quote($this->saleId);
        session()->set('sale_id', $this->saleId);

        $this->saleLib->set_nano_quote(['amount_due' => '2.00'] + self::QUOTE);
        $this->assertFileDoesNotExist($this->savedPath());
    }

    public function testCompletingOrCancellingDiscardsTheSavedCopy(): void
    {
        $this->saleLib->set_nano_quote(self::QUOTE);
        $this->assertTrue($this->saleLib->finish_suspend($this->saleId));

        $this->assertTrue($this->saleLib->discard_suspended_nano_quote($this->saleId));
        $this->assertFileDoesNotExist($this->savedPath());
        $this->saleLib->restore_nano_quote($this->saleId);
        $this->assertNull($this->saleLib->get_nano_quote());
    }

    public function testResuspendingWithNoOutstandingQuoteDropsAStaleCopy(): void
    {
        $this->saleLib->set_nano_quote(self::QUOTE);
        $this->assertTrue($this->saleLib->finish_suspend($this->saleId));
        $this->saleLib->restore_nano_quote($this->saleId);
        // The quote was paid, so it is no longer outstanding.
        $this->saleLib->clear_nano_quote();

        $this->assertTrue($this->saleLib->finish_suspend($this->saleId));
        $this->assertFileDoesNotExist($this->savedPath());
    }
}
