<?php

namespace App\Tests\Unit;

use App\Entity\Entidad;
use App\Entity\ReservaCasal;
use App\Entity\Usuario;
use App\Enum\EstadoReservaCasal;
use PHPUnit\Framework\TestCase;

final class ReservaCasalTest extends TestCase
{
    public function testHorario(): void
    {
        $ahora = new \DateTimeImmutable('2027-02-01 10:00', new \DateTimeZone('Europe/Madrid'));
        self::assertTrue(ReservaCasal::horarioValido('2027-02-01', '10:01', '11:00', $ahora));
        self::assertFalse(ReservaCasal::horarioValido('2027-02-01', '09:59', '11:00', $ahora));
        self::assertFalse(ReservaCasal::horarioValido('2027-02-29', '12:00', '13:00', $ahora));
        self::assertFalse(ReservaCasal::horarioValido('2027-02-02', '12:00', '12:00', $ahora));
        self::assertFalse(ReservaCasal::horarioValido('2027-02-02', '12:00', '10:00', $ahora));
        self::assertFalse(ReservaCasal::horarioValido('2027-02-02', '24:00', '25:00', $ahora));
        self::assertFalse(ReservaCasal::horarioValido('2027-03-28', '02:30', '04:00', $ahora));
        self::assertTrue(ReservaCasal::horarioValido('2028-02-29', '12:00', '14:00', $ahora));
    }

    public function testSolapamientos(): void
    {
        $entidad = new Entidad();
        $a = (new Usuario())->setEntidad($entidad);
        $b = (new Usuario())->setEntidad($entidad);
        $r = new ReservaCasal($a, new \DateTimeImmutable(), '12:00', '14:00');
        self::assertTrue($r->bloquea('13:00', '15:00', $a));
        self::assertFalse($r->bloquea('13:00', '15:00', $b));
        $r->estado = EstadoReservaCasal::Aprobada;
        self::assertTrue($r->bloquea('11:00', '15:00', $b));
        self::assertFalse($r->bloquea('11:00', '12:00', $b));
        self::assertFalse($r->bloquea('14:00', '15:00', $b));
        $r->estado = EstadoReservaCasal::Cancelada;
        self::assertFalse($r->bloquea('12:00', '14:00', $a));
        $r->estado = EstadoReservaCasal::Rechazada;
        self::assertFalse($r->bloquea('12:00', '14:00', $b));
    }
}
