<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\Nano\SaleEditGuard;
use PHPUnit\Framework\TestCase;

/**
 * The sale edit form must not change a stored Nano payment, nor create one,
 * since it has no node check. SaleEditGuard is pure, so this needs no database.
 */
final class NanoSaleEditGuardTest extends TestCase
{
    private const NANO = 'Nano (XNO)';
    private const NEW = -1;

    /** @return list<array<string, mixed>> */
    private function stored(): array
    {
        return [
            ['payment_id' => '7', 'payment_type' => self::NANO, 'payment_amount' => '12.50', 'cash_refund' => '0.00'],
            ['payment_id' => '8', 'payment_type' => 'Cash', 'payment_amount' => '3.00', 'cash_refund' => '0.00'],
        ];
    }

    /** @return array<string, mixed> */
    private function row(int $id, string $type, float $amount, float $refund = 0.0): array
    {
        return ['payment_id' => $id, 'payment_type' => $type, 'payment_amount' => $amount, 'cash_refund' => $refund];
    }

    private function refusal(array $posted): ?string
    {
        return SaleEditGuard::refusal($this->stored(), $posted, self::NANO, self::NEW);
    }

    public function testANanoRowPostedBackUnchangedIsAllowed(): void
    {
        $this->assertNull($this->refusal([$this->row(7, self::NANO, 12.5), $this->row(8, 'Cash', 3.0)]));
    }

    public function testOtherRowsStayEditableAsBefore(): void
    {
        $this->assertNull($this->refusal([$this->row(7, self::NANO, 12.5), $this->row(8, 'Debit Card', 3.0)]));
    }

    public function testChangingTheTypeOfANanoRowIsRefused(): void
    {
        $this->assertNotNull($this->refusal([$this->row(7, 'Cash', 12.5)]));
    }

    public function testChangingTheAmountOfANanoRowIsRefused(): void
    {
        $this->assertNotNull($this->refusal([$this->row(7, self::NANO, 20.0)]));
    }

    public function testZeroingANanoRowWhichWouldDeleteItIsRefused(): void
    {
        $this->assertNotNull($this->refusal([$this->row(7, self::NANO, 0.0)]));
    }

    public function testANonCashRefundOnANanoRowIsRefused(): void
    {
        // postSave turns a non-cash refund into a row of the refund type with a reduced amount.
        $this->assertNotNull($this->refusal([$this->row(7, 'Check', 10.0)]));
    }

    public function testACashRefundOnANanoRowIsRefused(): void
    {
        $this->assertNotNull($this->refusal([$this->row(7, self::NANO, 12.5, 2.5)]));
    }

    public function testTurningACashRowIntoNanoIsRefused(): void
    {
        $this->assertNotNull($this->refusal([$this->row(8, self::NANO, 3.0)]));
    }

    public function testANewNanoRowIsRefused(): void
    {
        $this->assertNotNull($this->refusal([$this->row(self::NEW, self::NANO, 5.0)]));
    }

    public function testAnEmptyNewLineIsIgnored(): void
    {
        $this->assertNull($this->refusal([$this->row(self::NEW, self::NANO, 0.0)]));
    }

    public function testANanoRowOfAnotherSaleIsRefused(): void
    {
        $this->assertNotNull($this->refusal([$this->row(99, self::NANO, 12.5)]));
    }

    public function testASaleWithNoNanoRowIsUntouched(): void
    {
        $stored = [['payment_id' => '3', 'payment_type' => 'Cash', 'payment_amount' => '4.00', 'cash_refund' => '0.00']];
        $posted = [$this->row(3, 'Debit Card', 4.0, 1.0), $this->row(self::NEW, 'Cash', 2.0)];
        $this->assertNull(SaleEditGuard::refusal($stored, $posted, self::NANO, self::NEW));
    }
}
