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

    public function testACashRowCarryingAnotherSalesPaymentIdIsRefused(): void
    {
        // Sale::update writes by payment id; a foreign id could reach another
        // sale's row (a Nano one included) even when posted as Cash.
        $this->assertNotNull($this->refusal([$this->row(99, 'Cash', 0.0)]));
        $this->assertNotNull($this->refusal([$this->row(99, 'Cash', 5.0)]));
    }

    public function testASaleWithNoNanoRowRefusesAForeignId(): void
    {
        $stored = [['payment_id' => '3', 'payment_type' => 'Cash', 'payment_amount' => '4.00', 'cash_refund' => '0.00']];
        $this->assertNotNull(SaleEditGuard::refusal($stored, [$this->row(4, 'Cash', 1.0)], self::NANO, self::NEW));
    }

    public function testASaleWithNoNanoRowIsUntouched(): void
    {
        $stored = [['payment_id' => '3', 'payment_type' => 'Cash', 'payment_amount' => '4.00', 'cash_refund' => '0.00']];
        $posted = [$this->row(3, 'Debit Card', 4.0, 1.0), $this->row(self::NEW, 'Cash', 2.0)];
        $this->assertNull(SaleEditGuard::refusal($stored, $posted, self::NANO, self::NEW));
    }

    public function testChangingTheCashAdjustmentFlagOfANanoRowIsRefused(): void
    {
        $row = $this->row(7, self::NANO, 12.5);
        $row['cash_adjustment'] = 1;
        $this->assertNotNull($this->refusal([$row]));
    }

    public function testANanoRowPostedWithItsStoredFlagsIsAllowed(): void
    {
        $row = $this->row(7, self::NANO, 12.5);
        $row['cash_adjustment'] = 0;
        $this->assertNull($this->refusal([$row]));
    }

    /** A Nano row stored under another language's label, known only by its claimed block hash. */
    private function storedUnderOtherLabel(): array
    {
        return [
            ['payment_id' => '7', 'payment_type' => 'Nano (XNO) DE', 'payment_amount' => '12.50', 'cash_refund' => '0.00', 'cash_adjustment' => '0', 'reference_code' => strtolower(self::HASH)],
            ['payment_id' => '8', 'payment_type' => 'Cash', 'payment_amount' => '3.00', 'cash_refund' => '0.00', 'cash_adjustment' => '0', 'reference_code' => null],
        ];
    }

    private const HASH = '991CF190094C00F0B68E2E5F75F6BEE95A2E0BD93CEAA4A6734DB9F19B728948';

    private function claimed(): callable
    {
        return static fn (string $hash): bool => $hash === self::HASH;
    }

    public function testARowKnownOnlyByItsClaimedBlockIsGuarded(): void
    {
        $edited = $this->row(7, 'Cash', 12.5);
        $edited['reference_code'] = self::HASH;
        $this->assertNotNull(SaleEditGuard::refusal($this->storedUnderOtherLabel(), [$edited], self::NANO, self::NEW, $this->claimed()));
    }

    public function testARowKnownOnlyByItsClaimedBlockPostedBackUnchangedIsAllowed(): void
    {
        $same = $this->row(7, 'Nano (XNO) DE', 12.5);
        $same['reference_code'] = self::HASH;
        $this->assertNull(SaleEditGuard::refusal($this->storedUnderOtherLabel(), [$same, $this->row(8, 'Debit Card', 3.0)], self::NANO, self::NEW, $this->claimed()));
    }

    public function testWithoutTheLookupTheOtherLabelIsNotRecognised(): void
    {
        // The old behaviour, kept when no ledger lookup is passed.
        $edited = $this->row(7, 'Cash', 12.5);
        $this->assertNull(SaleEditGuard::refusal($this->storedUnderOtherLabel(), [$edited], self::NANO, self::NEW));
    }

    public function testANewRowCarryingAClaimedBlockIsRefused(): void
    {
        $new = $this->row(self::NEW, 'Cash', 5.0);
        $new['reference_code'] = self::HASH;
        $this->assertNotNull(SaleEditGuard::refusal($this->stored(), [$new], self::NANO, self::NEW, $this->claimed()));
    }

    public function testAnUnclaimedHashIsNotNano(): void
    {
        $row = ['payment_type' => 'Check', 'reference_code' => str_repeat('A', 64)];
        $this->assertFalse(SaleEditGuard::isNanoRow($row, self::NANO, $this->claimed()));
        $this->assertTrue(SaleEditGuard::isNanoRow(['payment_type' => 'Check', 'reference_code' => self::HASH], self::NANO, $this->claimed()));
        $this->assertTrue(SaleEditGuard::isNanoRow(['payment_type' => self::NANO], self::NANO));
    }
}
