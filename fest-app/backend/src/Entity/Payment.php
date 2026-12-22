<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\PaymentMethod;
use App\Enum\PaymentStatus;
use App\Enum\PaymentType;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * Entidad Payment extendida con soporte de reembolso.
 *
 * Cambios respecto a la versión base:
 *   - Campo refundedAmountCents   → importe reembolsado (reembolsos parciales)
 *   - Campo refundedAt            → fecha del reembolso
 *   - Campo refundAuthCode        → código de autorización de Redsys para el reembolso
 *   - Campo refundRedsysOrder     → nuevo Ds_Order generado para la operación tipo 3
 *   - Campo refundRedsysResponse  → respuesta completa de Redsys del reembolso
 *   - Campo notificationSentAt    → cuándo se envió el email de notificación
 *   - Método markAsRefunded()
 *   - Método isRefundable()
 *   - Método getRefundableAmountCents()
 */
#[ORM\Entity]
#[ORM\Table(name: 'payment')]
#[ORM\Index(name: 'idx_payment_redsys_order', columns: ['redsys_order'])]
#[ORM\Index(name: 'idx_payment_status', columns: ['status'])]
#[ORM\Index(name: 'idx_payment_usuario_status', columns: ['usuario_id', 'status'])]
#[ORM\Index(name: 'idx_payment_created_at', columns: ['created_at'])]
class Payment
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private string $id;

    #[ORM\Column(type: 'string', length: 12, unique: true)]
    private string $redsysOrder;

    #[ORM\ManyToOne(targetEntity: Usuario::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Usuario $usuario;

    #[ORM\Column(type: 'string', enumType: PaymentType::class)]
    private PaymentType $type;

    #[ORM\Column(type: 'string', enumType: PaymentMethod::class)]
    private PaymentMethod $method;

    #[ORM\Column(type: 'string', enumType: PaymentStatus::class)]
    private PaymentStatus $status;

    #[ORM\Column(type: 'integer')]
    private int $amountCents;

    #[ORM\Column(type: 'string', length: 3)]
    private string $currency = '978';

    #[ORM\ManyToOne(targetEntity: Subscription::class, inversedBy: 'payments')]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Subscription $subscription = null;

    #[ORM\ManyToOne(targetEntity: Inscripcion::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Inscripcion $inscripcion = null;

    #[ORM\Column(type: 'string', length: 100, nullable: true)]
    private ?string $redsysToken = null;

    #[ORM\Column(type: 'string', length: 30, nullable: true)]
    private ?string $cardMaskDisplay = null;

    #[ORM\Column(type: 'string', length: 4, nullable: true)]
    private ?string $cardExpiry = null;

    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $redsysResponse = null;

    #[ORM\Column(type: 'string', length: 20, nullable: true)]
    private ?string $authorizationCode = null;

    #[ORM\Column(type: 'integer')]
    private int $attempts = 0;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $lastErrorMessage = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $paidAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $failedAt = null;

    #[ORM\Column(type: 'string', length: 45, nullable: true)]
    private ?string $clientIp = null;

    #[ORM\Column(type: 'string', length: 100, nullable: true)]
    private ?string $cofTransactionId = null;

    // ─── Campos de reembolso (NUEVOS) ─────────────────────────────────────────

    /**
     * Importe reembolsado en céntimos.
     * Puede ser menor que amountCents (reembolso parcial).
     * null = no hay reembolso.
     */
    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $refundedAmountCents = null;

    #[ORM\Column(nullable: true)]
    private ?int $refundPendingCents = null;

    /**
     * Fecha en que se ejecutó el reembolso en Redsys.
     */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $refundedAt = null;

    /**
     * Código de autorización devuelto por Redsys para el reembolso.
     */
    #[ORM\Column(type: 'string', length: 20, nullable: true)]
    private ?string $refundAuthCode = null;

    /**
     * Ds_Order generado para la operación de reembolso (tipo 3).
     * Es distinto al redsysOrder del pago original.
     */
    #[ORM\Column(type: 'string', length: 12, nullable: true)]
    private ?string $refundRedsysOrder = null;

    /**
     * Respuesta completa de Redsys para la operación de reembolso.
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $refundRedsysResponse = null;

    /**
     * UUID del admin/contable que ejecutó el reembolso (para auditoría).
     */
    #[ORM\Column(type: 'string', length: 36, nullable: true)]
    private ?string $refundedByUserId = null;

    /**
     * Cuándo se envió la última notificación por email al usuario.
     * Evita envíos duplicados si Redsys repite la notificación.
     */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $notificationSentAt = null;

    // ─── Constructor ──────────────────────────────────────────────────────────

    public function __construct(
        Usuario $usuario,
        PaymentType $type,
        PaymentMethod $method,
        int $amountCents,
        string $currency = '978',
    ) {
        $this->id = Uuid::v7()->toRfc4122();
        $this->redsysOrder = $this->generateRedsysOrder();
        $this->usuario = $usuario;
        $this->type = $type;
        $this->method = $method;
        $this->status = PaymentStatus::Pending;
        if ($amountCents <= 0 || $amountCents > 999999999999 || !preg_match('/^\d{3}$/D', $currency)) {
            throw new \InvalidArgumentException('Invalid payment amount or currency');
        }
        $this->amountCents = $amountCents;
        $this->currency = $currency;
        $this->createdAt = new \DateTimeImmutable();
    }

    private function generateRedsysOrder(): string
    {
        return sprintf('%04d', random_int(0, 9999)).strtoupper(bin2hex(random_bytes(4)));
    }

    // ─── Getters base ─────────────────────────────────────────────────────────

    public function getId(): Uuid
    {
        return Uuid::fromString($this->id);
    }

    public function getRedsysOrder(): string
    {
        return $this->redsysOrder;
    }

    public function getUsuario(): Usuario
    {
        return $this->usuario;
    }

    public function getType(): PaymentType
    {
        return $this->type;
    }

    public function getMethod(): PaymentMethod
    {
        return $this->method;
    }

    public function getStatus(): PaymentStatus
    {
        return $this->status;
    }

    public function getAmountCents(): int
    {
        return $this->amountCents;
    }

    public function getAmountDecimal(): string
    {
        return number_format($this->amountCents / 100, 2, '.', '');
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function getSubscription(): ?Subscription
    {
        return $this->subscription;
    }

    public function setSubscription(?Subscription $s): void
    {
        $this->subscription = $s;
    }

    public function getInscripcion(): ?Inscripcion
    {
        return $this->inscripcion;
    }

    public function setInscripcion(?Inscripcion $i): void
    {
        $this->inscripcion = $i;
    }

    public function getRedsysToken(): ?string
    {
        return $this->redsysToken;
    }

    public function setRedsysToken(?string $t): void
    {
        $this->redsysToken = $t;
    }

    public function getCardMaskDisplay(): ?string
    {
        return $this->cardMaskDisplay;
    }

    public function setCardMaskDisplay(?string $m): void
    {
        $this->cardMaskDisplay = $m;
    }

    public function getCardExpiry(): ?string
    {
        return $this->cardExpiry;
    }

    public function setCardExpiry(?string $e): void
    {
        $this->cardExpiry = $e;
    }

    public function getRedsysResponse(): ?array
    {
        return $this->redsysResponse;
    }

    public function setRedsysResponse(?array $r): void
    {
        $this->redsysResponse = $r;
    }

    public function getAuthorizationCode(): ?string
    {
        return $this->authorizationCode;
    }

    public function getAttempts(): int
    {
        return $this->attempts;
    }

    public function getLastErrorMessage(): ?string
    {
        return $this->lastErrorMessage;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getPaidAt(): ?\DateTimeImmutable
    {
        return $this->paidAt;
    }

    public function getFailedAt(): ?\DateTimeImmutable
    {
        return $this->failedAt;
    }

    public function getClientIp(): ?string
    {
        return $this->clientIp;
    }

    public function setClientIp(?string $ip): void
    {
        $this->clientIp = $ip;
    }

    public function getCofTransactionId(): ?string
    {
        return $this->cofTransactionId;
    }

    public function setCofTransactionId(?string $id): void
    {
        $this->cofTransactionId = $id;
    }

    // ─── Predicados de estado ─────────────────────────────────────────────────

    public function isPending(): bool
    {
        return $this->status === PaymentStatus::Pending;
    }

    public function isPaid(): bool
    {
        return $this->status === PaymentStatus::Paid;
    }

    public function isFailed(): bool
    {
        return $this->status === PaymentStatus::Failed;
    }

    public function isRefunded(): bool
    {
        return $this->status === PaymentStatus::Refunded;
    }

    // ─── Transiciones de estado ───────────────────────────────────────────────

    public function markAsPaid(string $authorizationCode): void
    {
        $this->requirePending();
        $this->status = PaymentStatus::Paid;
        $this->authorizationCode = $authorizationCode;
        $this->paidAt = new \DateTimeImmutable();
    }

    public function markAsFailed(string $errorMessage): void
    {
        $this->requirePending();
        $this->status = PaymentStatus::Failed;
        $this->lastErrorMessage = $errorMessage;
        $this->failedAt = new \DateTimeImmutable();
    }

    public function markAsCancelled(): void
    {
        $this->requirePending();
        $this->status = PaymentStatus::Cancelled;
    }

    private function requirePending(): void
    {
        if (!$this->isPending()) {
            throw new \LogicException('Only pending payments may be completed');
        }
    }

    public function incrementAttempts(): void
    {
        $this->requirePending();
        $this->attempts++;
    }

    public function resetForRetry(): void
    {
        if (!$this->isFailed()) {
            throw new \LogicException('Only declined payments may be retried');
        }
        $this->redsysOrder = $this->generateRedsysOrder();
        $this->attempts = 0;
        $this->redsysResponse = null;
        $this->status = PaymentStatus::Pending;
        $this->failedAt = null;
        $this->lastErrorMessage = null;
    }

    // ─── Reembolso (NUEVO) ────────────────────────────────────────────────────

    /**
     * Marca el pago como reembolsado.
     * Solo llamar tras confirmar éxito en Redsys.
     *
     * @param int $amountCents Importe reembolsado (puede ser parcial)
     * @param string $authCode Código de autorización de Redsys
     * @param string $refundOrder Ds_Order de la operación de reembolso
     * @param array $rawResponse Respuesta completa de Redsys
     * @param string $refundedBy UUID del usuario admin que ejecutó el reembolso
     */
    public function markAsRefunded(
        int $amountCents,
        string $authCode,
        string $refundOrder,
        array $rawResponse,
        string $refundedBy,
    ): void {
        // Solo se puede reembolsar si está pagado o ya tiene un reembolso parcial
        if (!$this->isRefundable() || $amountCents <= 0) {
            throw new \LogicException(
                sprintf('Cannot refund payment %s in status %s', $this->id, $this->status->value)
            );
        }

        // Evitar reembolsar más de lo cobrado
        $alreadyRefunded = $this->refundedAmountCents ?? 0;
        if ($alreadyRefunded + $amountCents > $this->amountCents) {
            throw new \LogicException(
                sprintf(
                    'Refund amount %d exceeds remaining refundable amount %d for payment %s',
                    $amountCents,
                    $this->amountCents - $alreadyRefunded,
                    $this->id,
                )
            );
        }

        $this->status = PaymentStatus::Refunded;
        $this->refundedAmountCents = $alreadyRefunded + $amountCents;
        $this->refundedAt = new \DateTimeImmutable();
        $this->refundAuthCode = $authCode;
        $this->refundRedsysOrder = $refundOrder;
        $this->refundRedsysResponse = $rawResponse;
        $this->refundedByUserId = $refundedBy;
    }

    /**
     * ¿Se puede reembolsar este pago?
     * Solo pagos en estado Paid con importe reembolsable > 0.
     */
    public function getRefundPendingCents(): ?int
    {
        return $this->refundPendingCents;
    }

    public function setRefundPendingCents(?int $amount): void
    {
        if ($amount !== null && (!$this->isRefundable() || $amount <= 0 || $amount > $this->getRefundableAmountCents())) {
            throw new \LogicException('Invalid refund reservation');
        }
        $this->refundPendingCents = $amount;
    }

    public function isRefundable(): bool
    {
        return
            (
                $this->status === PaymentStatus::Paid
                || $this->status === PaymentStatus::Refunded
            )
            && $this->refundPendingCents === null
            && $this->getRefundableAmountCents() > 0;
    }

    /**
     * Importe que queda por reembolsar (0 si ya está totalmente devuelto).
     */
    public function getRefundableAmountCents(): int
    {
        return $this->amountCents - ($this->refundedAmountCents ?? 0);
    }

    // ─── Getters de reembolso ─────────────────────────────────────────────────

    public function getRefundedAmountCents(): ?int
    {
        return $this->refundedAmountCents;
    }

    public function getRefundedAt(): ?\DateTimeImmutable
    {
        return $this->refundedAt;
    }

    public function getRefundAuthCode(): ?string
    {
        return $this->refundAuthCode;
    }

    public function getRefundRedsysOrder(): ?string
    {
        return $this->refundRedsysOrder;
    }

    public function getRefundRedsysResponse(): ?array
    {
        return $this->refundRedsysResponse;
    }

    public function getRefundedByUserId(): ?string
    {
        return $this->refundedByUserId;
    }

    // ─── Notificaciones ───────────────────────────────────────────────────────

    public function getNotificationSentAt(): ?\DateTimeImmutable
    {
        return $this->notificationSentAt;
    }

    /**
     * Marca que la notificación al usuario ha sido enviada.
     * Idempotencia: si ya se envió, no volver a enviar.
     */
    public function markNotificationSent(): void
    {
        if ($this->notificationSentAt !== null) {
            return;
        }

        $this->notificationSentAt = new \DateTimeImmutable();
    }

    public function wasNotificationSent(): bool
    {
        return $this->notificationSentAt !== null;
    }
}
