<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\PushSubscription;

interface PushNotificationSenderInterface
{
    /**
     * @param PushSubscription[] $subscriptions
     */
    public function sendToMany(array $subscriptions, string $title, string $body, string $url = '/'): void;
}
