<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\PaymentMethod;
use App\Enum\PaymentStatus;
use App\Enum\PaymentType;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: 'payment')]
#[ORM\Index(name: 'idx_payment_redsys_order', columns: ['redsys_order'])]
#[ORM\Index(name: 'idx_payment_status', columns: ['status'])]
#[ORM\Index(name: 'idx_payment_usuario_status', columns: ['usuario_id', 'status'])]
class Payment
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private string $id;

    /**
     * Número de pedido enviado a Redsys. Formato: 4 dígitos mínimo, máximo 12 alfanumérico.
     * Se genera como YYMM + random 6 chars para garantizar unicidad.
     */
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

    /**
     * Importe en céntimos (ej: 1250 = 12,50 EUR).
     */
    #[ORM\Column(type: 'integer')]
    private int $amountCents;

    #[ORM\Column(type: 'string', length: 3)]
    private string $currency = '978'; // EUR

    // Referencias para suscripción
    #[ORM\ManyToOne(targetEntity: Subscription::class, inversedBy: 'payments')]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Subscription $subscription = null;

    // Referencia para pago de actividad
    #[ORM\ManyToOne(targetEntity: Inscripcion::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Inscripcion $inscripcion = null;

    /**
     * Referencia / token devuelto por Redsys al tokenizar la tarjeta.
     * Solo se guarda si el pago incluyó solicitud de tokenización.
     */
    #[ORM\Column(type: 'string', length: 100, nullable: true)]
    private ?string $redsysToken = null;

    /**
     * Número de tarjeta parcial (últimos 4 + primeros 6) almacenado solo para
     * mostrar al usuario, nunca datos sensibles completos.
     */
    #[ORM\Column(type: 'string', length: 30, nullable: true)]
    private ?string $cardMaskDisplay = null;

    /**
     * Fecha de expiración de la tarjeta tokenizada (MMYY).
     */
    #[ORM\Column(type: 'string', length: 4, nullable: true)]
    private ?string $cardExpiry = null;

    /**
     * Respuesta completa de Redsys (notificación de pago) almacenada para auditoría.
     * Solo se guarda en pagos confirmados/fallidos, nunca en pending.
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $redsysResponse = null;

    /**
     * Código de autorización devuelto por Redsys en pagos aprobados.
     */
    #[ORM\Column(type: 'string', length: 20, nullable: true)]
    private ?string $authorizationCode = null;

    /**
     * Número de intentos de cobro (para suscripciones y reintentos).
     */
    #[ORM\Column(type: 'integer')]
    private int $attempts = 0;

    /**
     * Mensaje de error del último intento fallido.
     */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $lastErrorMessage = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $paidAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $failedAt = null;

    /**
     * IP del cliente en el momento del inicio del pago (requerido por Redsys para MIT/COF).
     */
    #[ORM\Column(type: 'string', length: 45, nullable: true)]
    private ?string $clientIp = null;

    /**
     * Identificador único del acuerdo de pago recurrente (MIT-COF).
     * Redsys exige enviarlo en todos los pagos MIT para trazar la serie.
     */
    #[ORM\Column(type: 'string', length: 100, nullable: true)]
    private ?string $cofTransactionId = null;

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
        $this->amountCents = $amountCents;
        $this->currency = $currency;
        $this->createdAt = new \DateTimeImmutable();
    }

    private function generateRedsysOrder(): string
    {
        // Redsys: mín. 4 chars, máx. 12 alfanumérico, debe empezar por dígito.
        // Formato: YYMM + 4 random hex para unicidad sin colisiones.
        return date('ymd').strtoupper(bin2hex(random_bytes(2)));
    }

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

    public function setSubscription(?Subscription $subscription): void
    {
        $this->subscription = $subscription;
    }

    public function getInscripcion(): ?Inscripcion
    {
        return $this->inscripcion;
    }

    public function setInscripcion(?Inscripcion $inscripcion): void
    {
        $this->inscripcion = $inscripcion;
    }

    public function getRedsysToken(): ?string
    {
        return $this->redsysToken;
    }

    public function setRedsysToken(?string $token): void
    {
        $this->redsysToken = $token;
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

    public function getRedsysResponse(): ?array
    {
        return $this->redsysResponse;
    }

    public function setRedsysResponse(?array $response): void
    {
        $this->redsysResponse = $response;
    }

    public function getAuthorizationCode(): ?string
    {
        return $this->authorizationCode;
    }

    public function markAsPaid(string $authorizationCode): void
    {
        $this->status = PaymentStatus::Paid;
        $this->authorizationCode = $authorizationCode;
        $this->paidAt = new \DateTimeImmutable();
    }

    public function markAsFailed(string $errorMessage): void
    {
        $this->status = PaymentStatus::Failed;
        $this->lastErrorMessage = $errorMessage;
        $this->failedAt = new \DateTimeImmutable();
        $this->attempts++;
    }

    public function markAsCancelled(): void
    {
        $this->status = PaymentStatus::Cancelled;
    }

    public function incrementAttempts(): void
    {
        $this->attempts++;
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
}
