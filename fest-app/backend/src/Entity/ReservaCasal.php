<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\EstadoReservaCasal as Estado;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'reserva_casal')]
#[ORM\Index(name: 'idx_casal_fecha', columns: ['entidad_id', 'fecha'])]
class ReservaCasal
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public Entidad $entidad;

    #[ORM\Column(length: 12, enumType: Estado::class)]
    public Estado $estado = Estado::Pendiente;

    public function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Usuario $solicitante,
        #[ORM\Column(type: 'date_immutable')]
        public \DateTimeImmutable $fecha,
        #[ORM\Column(length: 5)]
        public string $inicio,
        #[ORM\Column(length: 5)]
        public string $fin,
    ) {
        $this->entidad = $solicitante->getEntidad();
    }

    public static function horarioValido(string $fecha, string $inicio, string $fin, \DateTimeImmutable $ahora): bool
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2} \d{2}:\d{2}$/D', "$fecha $inicio $fin")) {
            return false;
        }
        $desde = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', "$fecha $inicio", $ahora->getTimezone());
        $hasta = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', "$fecha $fin", $ahora->getTimezone());

        return $desde && $hasta && $desde > $ahora && $hasta > $desde
            && $desde->format('Y-m-d H:i') === "$fecha $inicio"
            && $hasta->format('Y-m-d H:i') === "$fecha $fin";
    }

    public static function fechaValida(string $fecha): bool
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $fecha)) {
            return false;
        }
        $dia = \DateTimeImmutable::createFromFormat('!Y-m-d', $fecha);

        return $dia && $dia->format('Y-m-d') === $fecha;
    }

    public function bloquea(string $inicio, string $fin, Usuario $usuario): bool
    {
        return $this->inicio < $fin && $inicio < $this->fin
            && ($this->estado === Estado::Aprobada
                || ($this->estado === Estado::Pendiente && $this->solicitante === $usuario));
    }
}
