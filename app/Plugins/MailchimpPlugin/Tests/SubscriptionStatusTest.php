<?php

declare(strict_types=1);

namespace App\Plugins\MailchimpPlugin\Tests;

use App\Plugins\MailchimpPlugin\Enums\SubscriptionStatus;
use CodeIgniter\Test\CIUnitTestCase;

final class SubscriptionStatusTest extends CIUnitTestCase
{
    public function testFromApiString_MatchesCaseInsensitively(): void
    {
        $this->assertSame(SubscriptionStatus::SUBSCRIBED, SubscriptionStatus::fromApiString('subscribed'));
        $this->assertSame(SubscriptionStatus::UNSUBSCRIBED, SubscriptionStatus::fromApiString('UNSUBSCRIBED'));
        $this->assertSame(SubscriptionStatus::PENDING, SubscriptionStatus::fromApiString('Pending'));
        $this->assertSame(SubscriptionStatus::CLEANED, SubscriptionStatus::fromApiString('cLeAnEd'));
    }

    public function testFromApiString_ReturnsNullForUnknownStatus(): void
    {
        $this->assertNull(SubscriptionStatus::fromApiString('archived'));
    }

    public function testFromApiString_ReturnsNullForEmptyString(): void
    {
        $this->assertNull(SubscriptionStatus::fromApiString(''));
    }

    public function testTryFrom_MapsStoredIntegersToCases(): void
    {
        $this->assertSame(SubscriptionStatus::SUBSCRIBED, SubscriptionStatus::tryFrom(1));
        $this->assertSame(SubscriptionStatus::UNSUBSCRIBED, SubscriptionStatus::tryFrom(2));
        $this->assertSame(SubscriptionStatus::PENDING, SubscriptionStatus::tryFrom(3));
        $this->assertSame(SubscriptionStatus::CLEANED, SubscriptionStatus::tryFrom(4));
    }

    public function testTryFrom_ReturnsNullForUnmappedInteger(): void
    {
        $this->assertNull(SubscriptionStatus::tryFrom(0));
        $this->assertNull(SubscriptionStatus::tryFrom(5));
    }

    public function testSelectable_ExcludesCleaned(): void
    {
        $this->assertSame(
            [SubscriptionStatus::SUBSCRIBED, SubscriptionStatus::UNSUBSCRIBED, SubscriptionStatus::PENDING],
            SubscriptionStatus::selectable()
        );
    }
}
