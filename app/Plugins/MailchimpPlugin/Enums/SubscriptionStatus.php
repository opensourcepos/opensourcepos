<?php

namespace App\Plugins\MailchimpPlugin\Enums;

enum SubscriptionStatus: int
{
    case SUBSCRIBED = 1;
    case UNSUBSCRIBED = 2;
    case PENDING = 3;
    case CLEANED = 4;

    /**
     * @return \App\Plugins\MailchimpPlugin\Enums\SubscriptionStatus[]
     */
    public static function selectable(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $case): bool => $case !== self::CLEANED));
    }

    public static function fromApiString(string $status): ?self
    {
        foreach (self::cases() as $case) {
            if (strtolower($case->name) === strtolower($status)) {
                return $case;
            }
        }

        return null;
    }
}

