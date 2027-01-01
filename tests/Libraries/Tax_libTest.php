<?php

declare(strict_types=1);

namespace Tests\Libraries;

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

    protected function setUp(): void
    {
        parent::setUp();

        $this->injectOsposSettings([
            'currency_decimals' => 2,
            'tax_decimals'      => 4,
            'tax_included'      => false,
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
}
