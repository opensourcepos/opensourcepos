<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\Sale_lib;
use App\Libraries\Tax_lib;
use App\Models\Attribute;
use App\Models\Customer;
use App\Models\Dinner_table;
use App\Models\Enums\Rounding_mode;
use App\Models\Item;
use App\Models\Item_kit_items;
use App\Models\Item_quantity;
use App\Models\Item_taxes;
use App\Models\Sale;
use App\Models\Stock_location;
use App\Models\Tax;
use App\Models\Tax_category;
use App\Models\Tax_code;
use App\Models\Tax_jurisdiction;
use CodeIgniter\Config\Factories;
use CodeIgniter\Test\CIUnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\OsposConfigFixtureTrait;

final class Tax_libTest extends CIUnitTestCase
{
    use OsposConfigFixtureTrait;

    private Tax_lib $taxLib;
    private int $priorBcscale;

    protected function setUp(): void
    {
        parent::setUp();

        $this->injectOsposSettings([
            'currency_decimals' => 2,
            'tax_decimals'      => 4,
            'tax_included'      => false,
        $this->priorBcscale = bcscale();
    }

    protected function tearDown(): void
    {
        bcscale($this->priorBcscale);
        Factories::reset();
        parent::tearDown();
    }

    /**
     * @return array<string, array{int, int, string, string, string}>
     */
    public static function excludedTaxCases(): array
    {
        return [
            // currency decimals, tax decimals, price, rate, expected tax
            '8.25% without tax decimals'      => [2, 0, '1000.00', '8.2500', '83'],
            '8.25% without currency decimals' => [0, 2, '1000', '8.2500', '83'],
            '8.875% with default decimals'    => [2, 2, '1000.00', '8.8750', '88.75'],
            '9.975% with default decimals'    => [2, 2, '1000.00', '9.9750', '99.75'],
            '20% with default decimals'       => [2, 2, '1000.00', '20.0000', '200'],
        ];
    }

    #[DataProvider('excludedTaxCases')]
    public function testGetTaxes_KeepsTheFullRateOfExcludedTax(int $currencyDecimals, int $taxDecimals, string $price, string $rate, string $tax): void
    {
        $taxLib = $this->createTaxLib($currencyDecimals, $taxDecimals, false, $rate);
        $cart   = [1 => $this->cartLine('1', $price)];

        $this->assertEquals($tax, array_values($taxLib->get_taxes($cart)[0])[0]['sale_tax_amount']);
    }

    /**
     * @return array<string, array{int, int, string, string, string}>
     */
    public static function includedTaxCases(): array
    {
        return [
            // currency decimals, tax decimals, price, rate, expected tax
            '8.25% without tax decimals'      => [2, 0, '1082.50', '8.2500', '83'],
            '8.25% without currency decimals' => [0, 2, '2165', '8.2500', '165'],
            '8.875% with default decimals'    => [2, 2, '1088.75', '8.8750', '88.75'],
            '20% with default decimals'       => [2, 2, '1200.00', '20.0000', '200'],
        ];
    }

    #[DataProvider('includedTaxCases')]
    public function testGetTaxes_KeepsTheFullRateOfIncludedTax(int $currencyDecimals, int $taxDecimals, string $price, string $rate, string $tax): void
    {
        $taxLib = $this->createTaxLib($currencyDecimals, $taxDecimals, true, $rate);
        $cart   = [1 => $this->cartLine('1', $price)];

        $this->assertEquals($tax, array_values($taxLib->get_taxes($cart)[0])[0]['sale_tax_amount']);
    }

    public function testGetTaxes_StoresTheLineTaxWithFourDecimals(): void
    {
        $taxLib = $this->createTaxLib(2, 2, true, '19.0000');
        $cart   = [1 => $this->cartLine('1', '10.00')];

        // 10.00 - 10.00 / 1.19 = 1.59663...
        $this->assertSame('1.5966', $taxLib->get_taxes($cart)[1][0]['item_tax_amount']);
    }

    public function testGetTaxes_RoundsIncludedTaxOnce(): void
    {
        $taxLib = $this->createTaxLib(2, 3, true, '19.0000');

        // 1.03 - 1.03 / 1.19 = 0.164453..., rounded to 0.1645 first it would be 0.165
        $cart = [1 => $this->cartLine('1', '1.03')];
        $this->assertEquals('0.164', array_values($taxLib->get_taxes($cart)[0])[0]['sale_tax_amount']);

        // two lines, 0.328907...
        $cart = [1 => $this->cartLine('1', '1.03'), 2 => ['line' => 2] + $this->cartLine('1', '1.03')];
        $this->assertEquals('0.329', array_values($taxLib->get_taxes($cart)[0])[0]['sale_tax_amount']);
    }

    public function testGetSubtotal_TakesTheFullIncludedTaxOff(): void
    {
        $this->createTaxLib(2, 0, true, '8.2500');
        $saleLib = new Sale_lib();
        $saleLib->set_cart([1 => $this->cartLine('1', '1082.50')]);

        $this->assertEquals(1000, $saleLib->get_subtotal(true, true));
    }

    private function createTaxLib(int $currencyDecimals, int $taxDecimals, bool $taxIncluded, string $rate): Tax_lib
    {
        // Same as in app/Events/Load_config.php
        bcscale(max(2, $currencyDecimals + $taxDecimals));

        $this->injectOsposSettings([
            'currency_decimals'         => $currencyDecimals,
            'tax_decimals'              => $taxDecimals,
            'tax_included'              => $taxIncluded,
            'use_destination_based_tax' => false,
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
            Tax::class,
            Tax_category::class,
            Tax_code::class,
            Tax_jurisdiction::class,
        ] as $modelClass) {
            Factories::injectMock('models', $modelClass, $this->createStub($modelClass));
        }

        session()->destroy();
        $this->taxLib = new Tax_lib();
    }

    protected function tearDown(): void
    {
        Factories::reset();
        parent::tearDown();
    }

    /**
     * @return array<string, array{int, string, string}>
     */
    public static function roundingCases(): array
    {
        return [
            // rounding code, tax amount, expected tax
            'half up'                      => [Rounding_mode::HALF_UP, '12.3450', '12.35'],
            'half down'                    => [Rounding_mode::HALF_DOWN, '12.3450', '12.34'],
            'half even'                    => [Rounding_mode::HALF_EVEN, '12.3450', '12.34'],
            'half odd'                     => [Rounding_mode::HALF_ODD, '12.3650', '12.37'],
            'half odd keeps the odd digit' => [Rounding_mode::HALF_ODD, '12.3550', '12.35'],
            'round up'                     => [Rounding_mode::ROUND_UP, '12.3401', '12.35'],
            'round up, exact cents'        => [Rounding_mode::ROUND_UP, '12.3400', '12.34'],
            'round down'                   => [Rounding_mode::ROUND_DOWN, '12.3499', '12.34'],
            'half five'                    => [Rounding_mode::HALF_FIVE, '12.3400', '12.35'],
            'no rounding chosen'           => [0, '12.3456', '12.3456'],
        ];
    }

    #[DataProvider('roundingCases')]
    public function testRoundTaxes_RoundsToTheCurrencyDecimals(int $roundingCode, string $amount, string $expected): void
    {
        $taxes = ['X' => ['print_sequence' => 1, 'sale_tax_amount' => $amount, 'rounding_code' => (string) $roundingCode]];

        $this->taxLib->round_taxes($taxes);

        $this->assertEquals($expected, $taxes['X']['sale_tax_amount']);
    }
        $itemTaxes = $this->createStub(Item_taxes::class);
        $itemTaxes->method('get_info')->willReturn([['name' => 'Tax', 'percent' => $rate]]);
        Factories::injectMock('models', Item_taxes::class, $itemTaxes);

        session()->destroy();

        return new Tax_lib();
    }

    /**
     * @return array<string, int|string>
     */
    private function cartLine(string $quantity, string $price): array
    {
        return [
            'item_id'       => 7,
            'line'          => 1,
            'quantity'      => $quantity,
            'price'         => $price,
            'discount'      => '0',
            'discount_type' => PERCENT,
        ];
    }
}
