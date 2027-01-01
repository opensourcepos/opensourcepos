<?php

declare(strict_types=1);

namespace Tests\Models;

use App\Models\Item;
use CodeIgniter\Test\CIUnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @internal
 */
final class ItemAverageCostTest extends CIUnitTestCase
{
    private int $scale;

    protected function setUp(): void
    {
        parent::setUp();

        $this->scale = bcscale();
        bcscale(2);
    }

    protected function tearDown(): void
    {
        bcscale($this->scale);

        parent::tearDown();
    }

    #[DataProvider('provideAverageCostPrice')]
    public function testAverageCostPrice(float $stock, float $stockPrice, float $received, float $receivedPrice, string $expected): void
    {
        $average = Item::averageCostPrice($stock, $stockPrice, $received, $receivedPrice);

        $this->assertSame(0, bccomp($expected, $average, 6), "Expected {$expected}, got {$average}");
    }

    /**
     * @return array<string, array{float, float, float, float, string}>
     */
    public static function provideAverageCostPrice(): iterable
    {
        return [
            'whole quantities'              => [10.0, 5.00, 10.0, 7.00, '6.000000'],
            'weight into empty stock'       => [0.0, 5.00, 0.234, 9.99, '9.990000'],
            'one gram into empty stock'     => [0.0, 5.00, 0.001, 1.00, '1.000000'],
            'weight added to weight'        => [0.5, 4.00, 0.25, 7.00, '5.000000'],
            'quantity in exponent notation' => [1.0, 2.00, 0.001 * 0.001, 3.00, '2.000000'],
            'average between two cents'     => [1.0, 10.00, 2.0, 10.01, '10.006666'],
            'negative stock'                => [-3.0, 5.00, 2.0, 7.00, '7.000000'],
            'returned items'                => [3.0, 5.00, -2.0, 7.00, '7.000000'],
        ];
    }
}
