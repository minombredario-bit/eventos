<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\SubscriptionStatus;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * Entidad Subscription extendida con soporte de reintentos programados.
 *
 * Cambios respecto a la versión base:
 *   - Campo retryCount          → intentos de reintento en estado unpaid
 *   - Campo nextRetryDate       → próxima fecha de reintento (backoff)
 *   - Campo definitivelyFailed  → bloqueo permanente tras agotar reintentos
 *   - Método scheduleRetry()
 *   - Método markDefinitivelyFailed()
 *   - Método reactivate()
 */
#[ORM\Entity]
#[ORM\Table(name: 'subscription')]
#[ORM\Index(columns: ['usuario_id', 'status'], name: 'idx_subscription_usuario_status')]
#[ORM\Index(columns: ['next_billing_date', 'status'], name: 'idx_subscription_next_billing')]
#[ORM\Index(columns: ['next_retry_date', 'status'], name: 'idx_subscription_next_retry')]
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

    #[ORM\Column(type: 'integer')]
    private int $monthlyAmountCents;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $nextBillingDate = null;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $expiresAt = null;

    /** Token Redsys para MIT. NUNCA exponer al frontend. */
    #[ORM\Column(type: 'string', length: 100, nullable: true)]
    private ?string $cardToken = null;

    #[ORM\Column(type: 'string', length: 30, nullable: true)]
    private ?string $cardMaskDisplay = null;

    #[ORM\Column(type: 'string', length: 4, nullable: true)]
    private ?string $cardExpiry = null;

    #[ORM\Column(type: 'string', length: 100, nullable: true)]
    private ?string $cofTransactionId = null;

    #[ORM\Column(type: 'integer')]
    private int $failedAttempts = 0;

    #[ORM\Column(type: 'integer')]
    private int $maxFailedAttempts = 3;

    // ─── Campos de reintento (NUEVOS) ─────────────────────────────────────────

    /**
     * Número de reintentos ejecutados desde que está en estado unpaid.
     * Se resetea a 0 cuando la suscripción vuelve a Active.
     */
    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $retryCount = 0;

    /**
     * Máximo de reintentos antes de marcar como definitivamente fallida.
     * Backoff: +1d, +3d, +7d → 3 reintentos → bloqueo.
     */
    #[ORM\Column(type: 'integer', options: ['default' => 3])]
    private int $maxRetries = 3;

    /**
     * Próxima fecha programada para reintento.
     * null = no hay reintento programado (no es unpaid o ya se agotaron).
     */
    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $nextRetryDate = null;

    /**
     * La suscripción ha fallado definitivamente (reintentos agotados).
     * El admin debe actuar manualmente o el usuario añade nueva tarjeta.
     */
    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $definitivelyFailed = false;

    // ─── Campos de timestamp ──────────────────────────────────────────────────

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $activatedAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $cancelledAt = null;

    #[ORM\OneToMany(mappedBy: 'subscription', targetEntity: Payment::class)]
    #[ORM\OrderBy(['createdAt' => 'DESC'])]
    private Collection $payments;

    // ─── Constructor ──────────────────────────────────────────────────────────

    public function __construct(Usuario $usuario, int $monthlyAmountCents)
    {
        $this->id                  = Uuid::v7()->toRfc4122();
        $this->usuario             = $usuario;
        $this->monthlyAmountCents  = $monthlyAmountCents;
        $this->status              = SubscriptionStatus::PendingFirstPayment;
        $this->createdAt           = new \DateTimeImmutable();
        $this->payments            = new ArrayCollection();
    }

    // ─── Getters base ─────────────────────────────────────────────────────────

    public function getId(): Uuid { return Uuid::fromString($this->id); }
    public function getUsuario(): Usuario { return $this->usuario; }
    public function getStatus(): SubscriptionStatus { return $this->status; }
    public function getMonthlyAmountCents(): int { return $this->monthlyAmountCents; }
    public function getNextBillingDate(): ?\DateTimeImmutable { return $this->nextBillingDate; }
    public function setNextBillingDate(?\DateTimeImmutable $d): void { $this->nextBillingDate = $d; }
    public function getExpiresAt(): ?\DateTimeImmutable { return $this->expiresAt; }
    public function setExpiresAt(?\DateTimeImmutable $d): void { $this->expiresAt = $d; }
    public function getCardToken(): ?string { return $this->cardToken; }
    public function setCardToken(?string $t): void { $this->cardToken = $t; }
    public function getCardMaskDisplay(): ?string { return $this->cardMaskDisplay; }
    public function setCardMaskDisplay(?string $m): void { $this->cardMaskDisplay = $m; }
    public function getCardExpiry(): ?string { return $this->cardExpiry; }
    public function setCardExpiry(?string $e): void { $this->cardExpiry = $e; }
    public function getCofTransactionId(): ?string { return $this->cofTransactionId; }
    public function setCofTransactionId(?string $id): void { $this->cofTransactionId = $id; }
    public function getFailedAttempts(): int { return $this->failedAttempts; }
    public function getMaxFailedAttempts(): int { return $this->maxFailedAttempts; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getActivatedAt(): ?\DateTimeImmutable { return $this->activatedAt; }
    public function getCancelledAt(): ?\DateTimeImmutable { return $this->cancelledAt; }
    public function getPayments(): Collection { return $this->payments; }

    // ─── Predicados ───────────────────────────────────────────────────────────

    public function isActive(): bool
    {
        return $this->status === SubscriptionStatus::Active;
    }

    public function isUnpaid(): bool
    {
        return $this->status === SubscriptionStatus::Unpaid;
    }

    public function hasValidToken(): bool
    {
        if (trim((string) $this->cardToken) === '') {
            return false;
        }

        if ($this->cardExpiry !== null) {
            if (!preg_match('/^(0[1-9]|1[0-2])[0-9]{2}$/D', $this->cardExpiry)) {
                return false;
            }
            $expiry = \DateTimeImmutable::createFromFormat('!my', $this->cardExpiry);
            return $expiry !== false && $expiry->modify('+1 month') > new \DateTimeImmutable();
        }

        return true;
    }

    public function isBillingDue(): bool
    {
        if (!$this->isActive() || $this->nextBillingDate === null) {
            return false;
        }

        return $this->nextBillingDate <= new \DateTimeImmutable('today');
    }

    /**
     * ¿Hay un reintento programado para hoy o antes?
     */
    public function isRetryDue(): bool
    {
        if (!$this->isUnpaid() || $this->nextRetryDate === null || $this->definitivelyFailed) {
            return false;
        }

        return $this->nextRetryDate <= new \DateTimeImmutable('today');
    }

    // ─── Transiciones de estado ───────────────────────────────────────────────

    public function activate(\DateTimeImmutable $nextBillingDate): void
    {
        $this->status       = SubscriptionStatus::Active;
        $this->nextBillingDate = $nextBillingDate;
        $this->failedAttempts  = 0;
        $this->activatedAt     = new \DateTimeImmutable();
    }

    public function recordSuccessfulPayment(\DateTimeImmutable $nextBillingDate): void
    {
        $this->status          = SubscriptionStatus::Active;
        $this->nextBillingDate = $nextBillingDate;
        $this->failedAttempts  = 0;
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
        $this->status          = SubscriptionStatus::Cancelled;
        $this->cancelledAt     = new \DateTimeImmutable();
        $this->nextBillingDate = null;
        $this->nextRetryDate   = null;
    }

    public function suspend(): void
    {
        $this->status = SubscriptionStatus::Unpaid;
    }

    // ─── Reintentos (NUEVOS) ──────────────────────────────────────────────────

    public function getRetryCount(): int { return $this->retryCount; }
    public function getMaxRetries(): int { return $this->maxRetries; }
    public function getNextRetryDate(): ?\DateTimeImmutable { return $this->nextRetryDate; }
    public function isDefinitivelyFailed(): bool { return $this->definitivelyFailed; }

    /**
     * Programa el próximo reintento con backoff exponencial.
     *
     * Días de espera por intento:
     *   Reintento 0 → +1 día
     *   Reintento 1 → +3 días
     *   Reintento 2 → +7 días
     *   Reintento 3+ → marcar como definitivamente fallida
     */
    public function scheduleRetry(): void
    {
        if ($this->definitivelyFailed) {
            throw new \LogicException('Cannot schedule retry on definitively failed subscription');
        }

        $backoffDays = match ($this->retryCount) {
            0 => 1,
            1 => 3,
            2 => 7,
            default => null,
        };

        if ($backoffDays === null || $this->retryCount >= $this->maxRetries) {
            $this->markDefinitivelyFailed();
            return;
        }

        $this->nextRetryDate = (new \DateTimeImmutable('today'))->modify("+{$backoffDays} days");
    }

    /**
     * Registra que se ejecutó un reintento (independientemente del resultado).
     * Llamar ANTES de lanzar el cobro.
     */
    public function incrementRetryCount(): void
    {
        $this->retryCount++;
        $this->nextRetryDate = null; // Limpiar hasta que se programe el siguiente
    }

    /**
     * Reintento exitoso: volver a Active y resetear contadores.
     */
    public function reactivate(\DateTimeImmutable $nextBillingDate): void
    {
        $this->status            = SubscriptionStatus::Active;
        $this->nextBillingDate   = $nextBillingDate;
        $this->failedAttempts    = 0;
        $this->retryCount        = 0;
        $this->nextRetryDate     = null;
        $this->definitivelyFailed = false;
    }

    /**
     * Marcar como permanentemente fallida (reintentos agotados).
     */
    public function markDefinitivelyFailed(): void
    {
        $this->definitivelyFailed = true;
        $this->nextRetryDate      = null;
        $this->status             = SubscriptionStatus::Unpaid;
    }

    /**
     * ¿Quedan reintentos disponibles?
     */
    public function hasRetriesLeft(): bool
    {
        return !$this->definitivelyFailed && $this->retryCount < $this->maxRetries;
    }
}
