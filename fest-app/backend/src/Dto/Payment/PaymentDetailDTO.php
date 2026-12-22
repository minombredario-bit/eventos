<?php

declare(strict_types=1);

namespace App\Dto\Payment;

use App\Entity\Payment;
use App\Enum\PaymentStatus;

final class PaymentDetailDTO
{
    public function __construct(
        public readonly string  $id,
        public readonly string  $status,
        public readonly string  $statusLabel,
        public readonly string  $type,
        public readonly string  $typeLabel,
        public readonly string  $method,
        public readonly int     $amountCents,
        public readonly string  $amountFormatted,
        public readonly string  $currency,
        public readonly string  $redsysOrder,
        public readonly int     $attempts,
        public readonly ?string $lastErrorMessage,
        public readonly ?string $authorizationCode,
        public readonly ?string $cardMaskDisplay,   // ENMASCARADO
        public readonly ?string $cardExpiry,
        public readonly string  $createdAt,
        public readonly ?string $paidAt,
        public readonly ?string $failedAt,
        // Reembolso
        public readonly ?int    $refundedAmountCents,
        public readonly ?string $refundedAt,
        public readonly ?string $refundAuthCode,
        public readonly ?string $refundRedsysOrder,
        public readonly bool    $canRetry,
        public readonly bool    $isRefundable,
        public readonly int     $refundableAmountCents,
        // Usuario
        public readonly string  $userId,
        public readonly string  $userName,
        public readonly string  $userEmail,
        // Suscripción (si aplica)
        public readonly ?string $subscriptionId,
        public readonly ?string $subscriptionStatus,
        // Inscripción (si aplica)
        public readonly ?string $inscripcionId,
        // redsysResponse solo para ROLE_ADMIN, nunca para ROLE_CONTABLE
        public readonly ?array  $redsysResponse,
    ) {}

    public static function fromEntity(Payment $p, bool $includeRawResponse = false): self
    {
        $u   = $p->getUsuario();
        $sub = $p->getSubscription();
        $ins = $p->getInscripcion();

        return new self(
            id:                    (string) $p->getId(),
            status:                $p->getStatus()->apiValue(),
            statusLabel:           $p->getStatus()->label(),
            type:                  $p->getType()->value,
            typeLabel:             $p->getType()->label(),
            method:                $p->getMethod()->value,
            amountCents:           $p->getAmountCents(),
            amountFormatted:       number_format($p->getAmountCents() / 100, 2, ',', '.') . ' €',
            currency:              $p->getCurrency(),
            redsysOrder:           $p->getRedsysOrder(),
            attempts:              $p->getAttempts(),
            lastErrorMessage:      $p->getLastErrorMessage(),
            authorizationCode:     $p->getAuthorizationCode(),
            cardMaskDisplay:       $p->getCardMaskDisplay(),
            cardExpiry:            $p->getCardExpiry(),
            createdAt:             $p->getCreatedAt()->format(\DateTimeInterface::ATOM),
            paidAt:                $p->getPaidAt()?->format(\DateTimeInterface::ATOM),
            failedAt:              $p->getFailedAt()?->format(\DateTimeInterface::ATOM),
            refundedAmountCents:   $p->getRefundedAmountCents(),
            refundedAt:            $p->getRefundedAt()?->format(\DateTimeInterface::ATOM),
            refundAuthCode:        $p->getRefundAuthCode(),
            refundRedsysOrder:     $p->getRefundRedsysOrder(),
            canRetry:              $p->isFailed() && $p->getType() === \App\Enum\PaymentType::Subscription
                                    && $sub?->isRetryDue() && $sub->hasValidToken() && $sub->hasRetriesLeft(),
            isRefundable:          $p->isRefundable(),
            refundableAmountCents: $p->getRefundableAmountCents(),
            userId:                (string) $u->getId(),
            userName:              trim($u->getNombre() . ' ' . $u->getApellidos()),
            userEmail:             $u->getEmail(),
            subscriptionId:        $sub ? (string) $sub->getId() : null,
            subscriptionStatus:    $sub?->getStatus()->value,
            inscripcionId:         $ins ? (string) $ins->getId() : null,
            // Solo incluir respuesta raw si el caller tiene ROLE_ADMIN
            redsysResponse:        $includeRawResponse ? $p->getRedsysResponse() : null,
        );
    }
}

// ─── Estado de un pago (polling frontend) ────────────────────────────────────
