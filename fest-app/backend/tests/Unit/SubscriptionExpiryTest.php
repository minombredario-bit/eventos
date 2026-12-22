<?php

namespace App\Tests\Unit;

use App\Entity\Subscription;
use App\Entity\Usuario;
use PHPUnit\Framework\TestCase;

final class SubscriptionExpiryTest extends TestCase
{
    public function testExpiryMonthAndMalformedDates(): void
    {
        $subscription = new Subscription(new Usuario(), 1500);
        $subscription->setCardToken(bin2hex(random_bytes(16)));
        $month = new \DateTimeImmutable('first day of this month');
        $subscription->setCardExpiry($month->format('my'));
        self::assertTrue($subscription->hasValidToken());
        foreach ([$month->modify('-1 month')->format('my'), '1399', 'invalid', ''] as $expiry) {
            $subscription->setCardExpiry($expiry);
            self::assertFalse($subscription->hasValidToken());
        }
    }
}
