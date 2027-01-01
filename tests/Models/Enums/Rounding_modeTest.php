<?php

declare(strict_types=1);

namespace Tests\Models\Enums;

use App\Models\Enums\Rounding_mode;
use CodeIgniter\Test\CIUnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class Rounding_modeTest extends CIUnitTestCase
{
    /**
     * @return array<string, array{int, float, int, string}>
     */
    public static function amounts(): array
    {
        return [
            'up, already rounded'            => [Rounding_mode::ROUND_UP, 1.10, 2, '1.1'],
            'up, third decimal'              => [Rounding_mode::ROUND_UP, 1.101, 2, '1.11'],
            'up, negative'                   => [Rounding_mode::ROUND_UP, -1.109, 2, '-1.1'],
            'down, already rounded'          => [Rounding_mode::ROUND_DOWN, 1.15, 2, '1.15'],
            'down, third decimal'            => [Rounding_mode::ROUND_DOWN, 1.159, 2, '1.15'],
            'down, negative already rounded' => [Rounding_mode::ROUND_DOWN, -1.10, 2, '-1.1'],
            'up to tens, small fraction'     => [Rounding_mode::ROUND_UP, 10.000001, -1, '20'],
            'down to tens, small fraction'   => [Rounding_mode::ROUND_DOWN, 19.999999, -1, '10'],
        ];
    }

    #[DataProvider('amounts')]
    public function testRoundNumber_RoundsOnlyWhenNeeded(int $mode, float $amount, int $decimals, string $expected): void
    {
        $this->assertSame($expected, Rounding_mode::round_number($mode, $amount, $decimals));
    }
}
