<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Event\PaymentConfirmedEvent;
use App\Event\PaymentFailedEvent;
use App\Event\PaymentRefundedEvent;
use App\Event\SubscriptionCancelledEvent;
use App\Event\SubscriptionDefinitivelyFailedEvent;
use App\Event\SubscriptionMarkedUnpaidEvent;
use App\Service\EmailQueueService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final class PaymentNotificationEventSubscriber implements EventSubscriberInterface
{
    private const SUBJECTS = [
        PaymentConfirmedEvent::class => 'Pago confirmado',
        PaymentFailedEvent::class => 'Pago rechazado',
        PaymentRefundedEvent::class => 'Reembolso confirmado',
        SubscriptionMarkedUnpaidEvent::class => 'Cuota pendiente de pago',
        SubscriptionCancelledEvent::class => 'Suscripción cancelada',
        SubscriptionDefinitivelyFailedEvent::class => 'Se han agotado los reintentos de cobro',
    ];

    public function __construct(private readonly EmailQueueService $queue) {}

    public static function getSubscribedEvents(): array
    {
        return array_fill_keys(array_keys(self::SUBJECTS), 'enqueue');
    }

    public function enqueue(object $event): void
    {
        $operation = $event->payment ?? $event->subscription;
        $user = $operation->getUsuario();
        $subject = self::SUBJECTS[$event::class];
        $this->queue->enqueue(
            $user->getEmail(),
            $subject,
            'email/payment.html.twig',
            ['titulo' => $subject, 'referencia' => (string) $operation->getId()],
            $user->getEntidad(),
            $user,
        );
    }
}
