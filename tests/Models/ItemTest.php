<?php

declare(strict_types=1);

namespace Tests\Models;

use App\Models\Item;
use Config\Database;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\ItemFixtureTrait;

final class ItemTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use ItemFixtureTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = 'App';

    private const LOCATION_ID = 1;

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();

        parent::setUp();
    }

    public function testSuggestionsColumnValidationRejectsSQLInjection(): void
    {
        // These malicious values should not be in the allowed columns list
        $malicious_columns = [
            'name, SLEEP(5)',
            'name; DROP TABLE items',
            "name' OR '1'='1",
            'name UNION SELECT * FROM users',
            'name--comment',
        ];

        foreach ($malicious_columns as $malicious) {
            $this->assertNotContains($malicious, Item::ALLOWED_SUGGESTIONS_COLUMNS,
                "Malicious input should not be in allowed columns: {$malicious}");
        }
    }

    public function testSuggestionsColumnValidationAcceptsValidColumns(): void
    {
        // Valid columns should be preserved
        $valid_columns = ['name', 'item_number', 'description', 'cost_price', 'unit_price'];

        foreach ($valid_columns as $column) {
            $this->assertContains($column, Item::ALLOWED_SUGGESTIONS_COLUMNS,
                "Valid column should be in allowed list: {$column}");
        }
    }

    public function testSuggestionsColumnValidationHandlesEmptyString(): void
    {
        // Empty string should only be allowed for second and third columns
        $this->assertContains('', Item::ALLOWED_SUGGESTIONS_COLUMNS_WITH_EMPTY,
            'Empty string should be allowed for optional columns');
    }

    public function testSuggestionsColumnValidationConstantsAreConsistent(): void
    {
        // Ensure the constants are properly defined
        $this->assertCount(5, Item::ALLOWED_SUGGESTIONS_COLUMNS,
            'Should have exactly 5 allowed columns');
        $this->assertCount(6, Item::ALLOWED_SUGGESTIONS_COLUMNS_WITH_EMPTY,
            'Should have exactly 6 allowed columns including empty');

        // Ensure empty string is only in WITH_EMPTY variant
        $this->assertNotContains('', Item::ALLOWED_SUGGESTIONS_COLUMNS,
            'Empty string should not be in required columns list');
    }

    public function testGetMultipleInfo_ReturnsEmptyResultWhenLocationIdIsNull(): void
    {
        $itemId = $this->createTestItem();
        $itemModel = model(Item::class);

        $result = $itemModel->getMultipleInfo([$itemId], null);

        $this->assertSame(0, $result->getNumRows());
    }

    public function testGetMultipleInfo_ReturnsRowForMatchingLocation(): void
    {
        $itemId = $this->createTestItem();
        \Config\Database::connect()->table('item_quantities')->insert([
            'item_id'     => $itemId,
            'location_id' => self::LOCATION_ID,
            'quantity'    => 5,
        ]);
        $itemModel = model(Item::class);

        $result = $itemModel->getMultipleInfo([$itemId], self::LOCATION_ID);

        $this->assertSame(1, $result->getNumRows());
    }

    protected function createItemQuantityRow(int $itemId, float $quantity): void
    {
        Database::connect()->table('item_quantities')->insert([
            'item_id'     => $itemId,
            'location_id' => self::LOCATION_ID,
            'quantity'    => $quantity,
        ]);
    }

    public function testChangeCostPrice_CalculatesWeightedAverageForPositiveStock(): void
    {
        $itemId = $this->createTestItem();
        $this->createItemQuantityRow($itemId, 10);

        $itemModel = model(Item::class);

        $this->assertTrue($itemModel->change_cost_price($itemId, 10, 20.00, 10.00));
        $this->assertEqualsWithDelta(15.00, (float) $itemModel->getInfo($itemId)->cost_price, 0.001);
    }

    public function testChangeCostPrice_UsesReceivedPriceWhenStockIsZero(): void
    {
        $itemId = $this->createTestItem();

        $itemModel = model(Item::class);

        $this->assertTrue($itemModel->change_cost_price($itemId, 10, 20.00, 10.00));
        $this->assertEqualsWithDelta(20.00, (float) $itemModel->getInfo($itemId)->cost_price, 0.001);
    }

    public function testChangeCostPrice_DoesNotDivideByZeroWhenStockAndReceivedQuantityAreZero(): void
    {
        $itemId = $this->createTestItem();
        $this->createItemQuantityRow($itemId, 0);

        $itemModel = model(Item::class);

        $this->assertTrue($itemModel->change_cost_price($itemId, 0, 20.00, 10.00));
        $this->assertEqualsWithDelta(20.00, (float) $itemModel->getInfo($itemId)->cost_price, 0.001);
    }

    public function testChangeCostPrice_UsesReceivedPriceWhenStockIsNegative(): void
    {
        $itemId = $this->createTestItem();
        $this->createItemQuantityRow($itemId, -5);

        $itemModel = model(Item::class);

        $this->assertTrue($itemModel->change_cost_price($itemId, 10, 20.00, 10.00));

        $costPrice = (float) $itemModel->getInfo($itemId)->cost_price;

        $this->assertEqualsWithDelta(20.00, $costPrice, 0.001);
        $this->assertGreaterThanOrEqual(10.00, $costPrice);
        $this->assertLessThanOrEqual(20.00, $costPrice);
    }

    /**
     * @return array<string, array{float, float, float, float, string}>
     */
    public static function averageCostCases(): array
    {
        return [
            // stock, old price, received, new price, expected cost price
            'weight into empty stock'       => [0.0, 5.00, 0.234, 9.99, '9.99'],
            'one gram into empty stock'     => [0.0, 5.00, 0.001, 1.00, '1.00'],
            'weight added to weight'        => [0.5, 4.00, 0.25, 7.00, '5.00'],
            'quantity in exponent notation' => [1.0, 2.00, 0.001 * 0.001, 3.00, '2.00'],
            'average between two cents'     => [1.0, 10.00, 2.0, 10.01, '10.01'],
            'price just below half a cent'  => [0.0, 5.00, 2.0, 1.2349999, '1.23'],
            'large price at half a cent'    => [1.0, 12345678.00, 1.0, 12345678.01, '12345678.01'],
            'large price near power of ten' => [0.0, 5.00, 1.0, 9999999999999.91, '9999999999999.91'],
        ];
    }

    #[DataProvider('averageCostCases')]
    public function testChangeCostPrice_KeepsFullPrecisionInTheAverage(float $stock, float $oldPrice, float $received, float $newPrice, string $expected): void
    {
        $this->assertCostPrice($expected, $stock, $oldPrice, $received, $newPrice);
    }

    public function testChangeCostPrice_KeepsTheReceivedPriceUnrounded(): void
    {
        // Rounded to 6 decimals first, 1.2349999 would be saved as 1.24
        $this->assertCostPrice('1.23', -3.0, 5.00, 2.0, 1.2349999);
        $this->assertCostPrice('1.23', 3.0, 5.00, -2.0, 1.2349999);
    }

    private function assertCostPrice(string $expected, float $stock, float $oldPrice, float $received, float $newPrice): void
    {
        $itemId = $this->createTestItem();
        $this->createItemQuantityRow($itemId, $stock);
        $itemModel = model(Item::class);

        $priorScale = bcscale(2);
        try {
            $this->assertTrue($itemModel->change_cost_price($itemId, $received, $newPrice, $oldPrice));
        } finally {
            bcscale($priorScale);
        }

        $this->assertSame($expected, number_format((float) $itemModel->getInfo($itemId)->cost_price, 2, '.', ''));
    }
}
