<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\SubscriptionStatus;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: 'subscription')]
#[ORM\Index(columns: ['usuario_id', 'status'], name: 'idx_subscription_usuario_status')]
#[ORM\Index(columns: ['next_billing_date', 'status'], name: 'idx_subscription_next_billing')]
class Subscription
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private string $id;

    #[ORM\ManyToOne(targetEntity: Usuario::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Usuario $usuario;

    #[ORM\Column(type: 'string', enumType: SubscriptionStatus::class)]
    private SubscriptionStatus $status;

    /**
     * Importe mensual en céntimos.
     */
    #[ORM\Column(type: 'integer')]
    private int $monthlyAmountCents;

    /**
     * Fecha del próximo cobro programado.
     */
    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $nextBillingDate = null;

    /**
     * Fecha en que vence o venció la suscripción.
     */
    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $expiresAt = null;

    /**
     * Token/referencia de tarjeta guardado tras el primer pago exitoso.
     * Este es el token Redsys que permite cobros MIT.
     */
    #[ORM\Column(type: 'string', length: 100, nullable: true)]
    private ?string $cardToken = null;

    /**
     * Últimos 4 dígitos de la tarjeta (solo para mostrar al usuario).
     */
    #[ORM\Column(type: 'string', length: 30, nullable: true)]
    private ?string $cardMaskDisplay = null;

    /**
     * Expiración de la tarjeta tokenizada (MMYY).
     */
    #[ORM\Column(type: 'string', length: 4, nullable: true)]
    private ?string $cardExpiry = null;

    /**
     * Identificador de la serie MIT-COF. Redsys exige incluirlo
     * en todos los pagos de la serie para trazabilidad.
     * Se establece al confirmar el primer pago y no cambia.
     */
    #[ORM\Column(type: 'string', length: 100, nullable: true)]
    private ?string $cofTransactionId = null;

    /**
     * Número de intentos fallidos consecutivos desde el último pago exitoso.
     * Si supera el umbral configurado, la suscripción se marca como impagada.
     */
    #[ORM\Column(type: 'integer')]
    private int $failedAttempts = 0;

    /**
     * Máximo de intentos fallidos antes de marcar como unpaid (configurable).
     */
    #[ORM\Column(type: 'integer')]
    private int $maxFailedAttempts = 3;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $activatedAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $cancelledAt = null;

    #[ORM\OneToMany(mappedBy: 'subscription', targetEntity: Payment::class)]
    #[ORM\OrderBy(['createdAt' => 'DESC'])]
    private Collection $payments;

    public function __construct(
        Usuario $usuario,
        int $monthlyAmountCents,
    ) {
        $this->id = Uuid::v7()->toRfc4122();
        $this->usuario = $usuario;
        $this->monthlyAmountCents = $monthlyAmountCents;
        $this->status = SubscriptionStatus::PendingFirstPayment;
        $this->createdAt = new \DateTimeImmutable();
        $this->payments = new ArrayCollection();
    }

    public function getId(): Uuid
    {
        return Uuid::fromString($this->id);
    }

    public function getUsuario(): Usuario
    {
        return $this->usuario;
    }

    public function getStatus(): SubscriptionStatus
    {
        return $this->status;
    }

    public function isActive(): bool
    {
        return $this->status === SubscriptionStatus::Active;
    }

    public function hasValidToken(): bool
    {
        if ($this->cardToken === null) {
            return false;
        }

        // Comprueba que la tarjeta no esté caducada
        if ($this->cardExpiry !== null) {
            $expiry = \DateTimeImmutable::createFromFormat('my', $this->cardExpiry);
            if ($expiry !== false) {
                // Añadir un mes para que caduque a final del mes indicado
                $expiry = $expiry->modify('+1 month');
                if ($expiry < new \DateTimeImmutable()) {
                    return false;
                }
            }
        }

        return true;
    }

    public function getMonthlyAmountCents(): int
    {
        return $this->monthlyAmountCents;
    }

    public function getNextBillingDate(): ?\DateTimeImmutable
    {
        return $this->nextBillingDate;
    }

    public function setNextBillingDate(?\DateTimeImmutable $date): void
    {
        $this->nextBillingDate = $date;
    }

    public function getExpiresAt(): ?\DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function setExpiresAt(?\DateTimeImmutable $date): void
    {
        $this->expiresAt = $date;
    }

    public function getCardToken(): ?string
    {
        return $this->cardToken;
    }

    public function setCardToken(?string $token): void
    {
        $this->cardToken = $token;
    }

    public function getCardMaskDisplay(): ?string
    {
        return $this->cardMaskDisplay;
    }

    public function setCardMaskDisplay(?string $mask): void
    {
        $this->cardMaskDisplay = $mask;
    }

    public function getCardExpiry(): ?string
    {
        return $this->cardExpiry;
    }

    public function setCardExpiry(?string $expiry): void
    {
        $this->cardExpiry = $expiry;
    }

    public function getCofTransactionId(): ?string
    {
        return $this->cofTransactionId;
    }

    public function setCofTransactionId(?string $id): void
    {
        $this->cofTransactionId = $id;
    }

    public function getFailedAttempts(): int
    {
        return $this->failedAttempts;
    }

    public function getMaxFailedAttempts(): int
    {
        return $this->maxFailedAttempts;
    }

    public function activate(\DateTimeImmutable $nextBillingDate): void
    {
        $this->status = SubscriptionStatus::Active;
        $this->nextBillingDate = $nextBillingDate;
        $this->failedAttempts = 0;
        $this->activatedAt = new \DateTimeImmutable();
    }

    public function recordSuccessfulPayment(\DateTimeImmutable $nextBillingDate): void
    {
        $this->status = SubscriptionStatus::Active;
        $this->nextBillingDate = $nextBillingDate;
        $this->failedAttempts = 0;
    }

    public function recordFailedAttempt(): void
    {
        $this->failedAttempts++;

        if ($this->failedAttempts >= $this->maxFailedAttempts) {
            $this->status = SubscriptionStatus::Unpaid;
        }
    }

    public function cancel(): void
    {
        $this->status = SubscriptionStatus::Cancelled;
        $this->cancelledAt = new \DateTimeImmutable();
        $this->nextBillingDate = null;
    }

    public function suspend(): void
    {
        $this->status = SubscriptionStatus::Unpaid;
    }

    public function isBillingDue(): bool
    {
        if (!$this->isActive() || $this->nextBillingDate === null) {
            return false;
        }

        return $this->nextBillingDate <= new \DateTimeImmutable('today');
    }

    public function getPayments(): Collection
    {
        return $this->payments;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getActivatedAt(): ?\DateTimeImmutable
    {
        return $this->activatedAt;
    }

    public function getCancelledAt(): ?\DateTimeImmutable
    {
        return $this->cancelledAt;
    }
}
