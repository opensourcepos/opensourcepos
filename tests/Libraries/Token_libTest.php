<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\Token_lib;
use CodeIgniter\Config\Factories;
use CodeIgniter\Test\CIUnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\OsposConfigFixtureTrait;

final class Token_libTest extends CIUnitTestCase
{
    use OsposConfigFixtureTrait;

    private Token_lib $tokenLib;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tokenLib = new Token_lib();
    }

    protected function tearDown(): void
    {
        Factories::reset('config');
        parent::tearDown();
    }

    public function testRenderReturnsInputStringWhenNoTokens(): void
    {
        $input = 'Hello World';
        $result = $this->tokenLib->render($input, [], false);
        $this->assertSame('Hello World', $result);
    }

    public function testRenderHandlesStringWithPercentNotInDateFormat(): void
    {
        $input = 'Discount: 50%';
        $result = $this->tokenLib->render($input, [], false);
        $this->assertStringContainsString('50%', $result);
        $this->assertNotEmpty($result);
    }

    public function testRenderHandlesInvalidDateFormatPercentDashPercent(): void
    {
        $input = '%-%-%';
        $result = $this->tokenLib->render($input, [], false);
        $this->assertSame('%-%-%', $result);
    }

    public function testRenderHandlesInvalidDateFormatPercentYPercentQPercentBad(): void
    {
        $input = '%Y-%q-%bad';
        $result = $this->tokenLib->render($input, [], false);
        $this->assertMatchesRegularExpression('/\d{4}-%q-[A-Za-z]{3}ad/', $result);
    }

    public function testRenderHandlesStringWithPercentAPercent(): void
    {
        $input = '%a%';
        $result = $this->tokenLib->render($input, [], false);
        $this->assertMatchesRegularExpression('/^[A-Za-z]{3}%$/', $result);
    }

    public function testRenderHandlesExtremelyLongString(): void
    {
        $input = str_repeat('a', 10000);
        $result = $this->tokenLib->render($input, [], false);
        $this->assertSame(str_repeat('a', 10000), $result);
    }

    public function testRenderHandlesStringWithMultiplePercentSymbols(): void
    {
        $input = 'Sale: 25% off, then another 10%';
        $result = $this->tokenLib->render($input, [], false);
        $this->assertStringContainsString('25%', $result);
        $this->assertStringContainsString('10%', $result);
    }

    public function testRenderHandlesStringWithOnlyPercentSymbol(): void
    {
        $input = '%';
        $result = $this->tokenLib->render($input, [], false);
        $this->assertSame('%', $result);
    }

    public function testRenderPreservesTextWithValidDateTokensAndNoOtherTokens(): void
    {
        $input = 'Date: %Y-%m-%d';
        $result = $this->tokenLib->render($input, [], false);
        $this->assertStringContainsString('Date:', $result);
    }

    public function testRenderHandlesEmptyString(): void
    {
        $input = '';
        $result = $this->tokenLib->render($input, [], false);
        $this->assertSame('', $result);
    }

    public function testScanExtractsTokens(): void
    {
        $result = $this->tokenLib->scan('Hello {customer} and {invoice}');
        $this->assertArrayHasKey('customer', $result);
        $this->assertArrayHasKey('invoice', $result);
    }

    public function testScanExtractsTokensWithLength(): void
    {
        $result = $this->tokenLib->scan('Invoice: {invoice:10}');
        $this->assertArrayHasKey('invoice', $result);
        $this->assertArrayHasKey('10', $result['invoice']);
    }

    public function testScanReturnsEmptyArrayForNoTokens(): void
    {
        $result = $this->tokenLib->scan('Hello World');
        $this->assertEmpty($result);
    }

    public function testRenderHandlesConsecutivePercentSigns(): void
    {
        $input = 'Progress: 100%% complete';
        $result = $this->tokenLib->render($input, [], false);
        $this->assertSame('Progress: 100% complete', $result);
    }

    public function testRenderHandlesEscapedPercentSigns(): void
    {
        $input = 'Value: %%';
        $result = $this->tokenLib->render($input, [], false);
        $this->assertSame('Value: %', $result);
    }

    public function testRenderHandlesUnclosedBraces(): void
    {
        $input = 'Invoice {CO Date: %Y-%m-%d';
        $result = $this->tokenLib->render($input, [], false);
        $this->assertMatchesRegularExpression('/Invoice \{CO Date: \d{4}-\d{2}-\d{2}/', $result);
    }

    public function testRenderHandlesUnopenedBraces(): void
    {
        $input = 'Invoice CO} Date: %Y-%m-%d';
        $result = $this->tokenLib->render($input, [], false);
        $this->assertMatchesRegularExpression('/Invoice CO\} Date: \d{4}-\d{2}-\d{2}/', $result);
    }

    public function testRenderHandlesVeryLongStringWithDate(): void
    {
        $input = str_repeat('buffer ', 500) . '%Y-%m-%d Invoice' . str_repeat('buffer ', 500);
        $result = $this->tokenLib->render($input, [], false);
        $this->assertMatchesRegularExpression('/buffer.*\d{4}-\d{2}-\d{2} Invoice.*buffer/', $result);
    }

    public function testRenderHandlesMultipleDates(): void
    {
        $input = '%Y-%m-%d Invoice - %Y-%m-%d';
        $result = $this->tokenLib->render($input, [], false);
        $this->assertMatchesRegularExpression('/\d{4}-\d{2}-\d{2} Invoice - \d{4}-\d{2}-\d{2}/', $result);
    }

    public function testRenderHandlesValidYearFormat(): void
    {
        $input = 'Year: %Y';
        $result = $this->tokenLib->render($input, [], false);
        $this->assertMatchesRegularExpression('/Year: \d{4}/', $result);
    }

    public function testRenderHandlesValidMonthFormat(): void
    {
        $input = 'Month: %m';
        $result = $this->tokenLib->render($input, [], false);
        $this->assertMatchesRegularExpression('/Month: \d{2}/', $result);
    }

    public function testRenderHandlesValidDayFormat(): void
    {
        $input = 'Day: %d';
        $result = $this->tokenLib->render($input, [], false);
        $this->assertMatchesRegularExpression('/Day: \d{2}/', $result);
    }

    public function testRenderHandlesFullDateFormat(): void
    {
        $input = 'Date: %Y-%m-%d';
        $result = $this->tokenLib->render($input, [], false);
        $this->assertMatchesRegularExpression('/Date: \d{4}-\d{2}-\d{2}/', $result);
    }

    public function testRenderHandlesPercentB(): void
    {
        $input = 'Month: %B';
        $result = $this->tokenLib->render($input, [], false);
        $this->assertNotEmpty($result);
        $this->assertStringContainsString('Month:', $result);
        $this->assertNotSame('Month: %B', $result);
    }

    public function testRenderHandlesPercentA(): void
    {
        $input = 'Day: %A';
        $result = $this->tokenLib->render($input, [], false);
        $this->assertNotEmpty($result);
        $this->assertStringContainsString('Day:', $result);
        $this->assertNotSame('Day: %A', $result);
    }

    public function testRenderHandlesComplexPercentFormat(): void
    {
        $input = 'Report: %Y-%m-%d at %H:%M:%S';
        $result = $this->tokenLib->render($input, [], false);
        $this->assertNotEmpty($result);
        $this->assertStringContainsString('Report:', $result);
    }

    public function testRenderDoesNotReplaceInvalidFormatSpecifiers(): void
    {
        $input = 'Test: %q invalid %j valid';
        $result = $this->tokenLib->render($input, [], false);
        $this->assertStringContainsString('%q', $result);
        $this->assertStringContainsString('invalid', $result);
    }

    public function testRenderReplacesTimezoneFormat(): void
    {
        $input = 'Timezone: %z';
        $result = $this->tokenLib->render($input, [], false);
        $this->assertNotEmpty($result);
        $this->assertStringContainsString('Timezone:', $result);
    }

    public function testScanWorksWithMixedContent(): void
    {
        $result = $this->tokenLib->scan('Text {token1} more %Y-%m-%d text {token2:5} end');
        $this->assertArrayHasKey('token1', $result);
        $this->assertArrayHasKey('token2', $result);
    }

    public function testRenderReplacesCompositeDirectivePercentF(): void
    {
        $input = 'Date: %F';
        $result = $this->tokenLib->render($input, [], false);
        $this->assertNotEmpty($result);
        $this->assertStringNotContainsString('%F', $result);
        $this->assertMatchesRegularExpression('/Date: \d{4}-\d{2}-\d{2}/', $result);
    }

    public function testRenderReplacesCompositeDirectivePercentD(): void
    {
        $input = 'Date: %D';
        $result = $this->tokenLib->render($input, [], false);
        $this->assertNotEmpty($result);
        $this->assertStringNotContainsString('%D', $result);
        $this->assertMatchesRegularExpression('/Date: \d{2}\/\d{2}\/\d{2}/', $result);
    }

    public function testRenderHandlesPercentT(): void
    {
        $input = 'Time: %T';
        $result = $this->tokenLib->render($input, [], false);
        $this->assertNotEmpty($result);
        $this->assertStringNotContainsString('%T', $result);
        $this->assertMatchesRegularExpression('/Time: \d{2}:\d{2}:\d{2}/', $result);
    }

    public function testRenderHandlesPercentR(): void
    {
        $input = 'Time: %R';
        $result = $this->tokenLib->render($input, [], false);
        $this->assertNotEmpty($result);
        $this->assertStringNotContainsString('%R', $result);
        $this->assertMatchesRegularExpression('/Time: \d{2}:\d{2}/', $result);
    }

    public function testRenderHandlesPercentC(): void
    {
        $input = 'Century: %C';
        $result = $this->tokenLib->render($input, [], false);
        $this->assertNotEmpty($result);
        $this->assertStringNotContainsString('%C', $result);
        $this->assertMatchesRegularExpression('/Century: \d{2}/', $result);
    }

    public function testRenderHandlesLowercasePercentC(): void
    {
        $input = 'DateTime: %c';
        $result = $this->tokenLib->render($input, [], false);
        $this->assertNotEmpty($result);
        $this->assertStringNotContainsString('%c', $result);
        $this->assertMatchesRegularExpression('/DateTime: \d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}/', $result);
    }

    public function testRenderHandlesPercentN(): void
    {
        $input = 'Line1%nLine2';
        $result = $this->tokenLib->render($input, [], false);
        $this->assertSame("Line1\nLine2", $result);
    }

    public function testRenderHandlesLowercasePercentT(): void
    {
        $input = 'Col1%tCol2';
        $result = $this->tokenLib->render($input, [], false);
        $this->assertSame("Col1\tCol2", $result);
    }

    public function testRenderHandlesPercentX(): void
    {
        $input = 'Date: %x';
        $result = $this->tokenLib->render($input, [], false);
        $this->assertNotEmpty($result);
        $this->assertStringNotContainsString('%x', $result);
        $this->assertMatchesRegularExpression('/Date: \d{4}-\d{2}-\d{2}/', $result);
    }

    public function testRenderHandlesPercentH(): void
    {
        $input = 'Month: %h';
        $result = $this->tokenLib->render($input, [], false);
        $this->assertNotEmpty($result);
        $this->assertStringNotContainsString('%h', $result);
        $this->assertMatchesRegularExpression('/Month: [A-Za-z]{3}/', $result);
    }

    /**
     * @return array<string, array{string, float|int, float|null, string}>
     */
    public static function barcodesForTwoFormats(): array
    {
        return [
            'first format, with weight' => ['0212345012347', 1.234, null, '12345'],
            'second format, with price' => ['0312345005007', 1, 500.0, '12345'],
            'no format'                 => ['4006381333931', 1, null, '4006381333931'],
        ];
    }

    #[DataProvider('barcodesForTwoFormats')]
    public function testParseBarcode_KeepsQuantityAndPriceOfMatchingFormat(string $barcode, float|int $expectedQuantity, ?float $expectedPrice, string $expectedItem): void
    {
        $this->injectOsposSettings(['barcode_formats' => json_encode(['^02{I:5}{W:5}', '^03{I:5}{P:5}'])]);
        $quantity = null;
        $price = null;

        $this->tokenLib->parse_barcode($quantity, $price, $barcode);

        $this->assertSame($expectedQuantity, $quantity);
        $this->assertSame($expectedPrice, $price);
        $this->assertSame($expectedItem, $barcode);
    }

    public function testParseBarcode_SkipsPrefixInsideLabel(): void
    {
        $this->injectOsposSettings(['barcode_formats' => json_encode(['^02{I:5}{W:5}', '^20{I:5}{W:5}'])]);
        $item = '2023456002341';
        $quantity = null;
        $price = null;

        $this->tokenLib->parse_barcode($quantity, $price, $item);

        $this->assertSame('23456', $item);
        $this->assertSame(0.234, $quantity);
        $this->assertNull($price);
    }
}
