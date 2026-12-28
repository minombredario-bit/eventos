<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\Api\ReservaCasalController;
use App\Entity\Entidad;
use App\Entity\ReservaCasal;
use App\Entity\Usuario;
use App\Enum\EstadoReservaCasal as Estado;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class ReservaCasalControllerTest extends TestCase
{
    private function usuario(?Entidad $entidad = null, bool $acceso = true): Usuario
    {
        return $this->createConfiguredMock(Usuario::class, [
            'getEntidad' => $entidad ?? new Entidad(),
            'puedeAcceder' => $acceso,
            'getNombreCompleto' => 'Persona de prueba',
        ]);
    }

    private function entorno(array $rows = [], array $roles = []): array
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $query = $this->createMock(Query::class);
        $query->method('getResult')->willReturn($rows);
        $query->method('setLockMode')->willReturnSelf();
        $query->method('setHint')->willReturnSelf();
        $builder = $this->getMockBuilder(QueryBuilder::class)
            ->setConstructorArgs([$em])->onlyMethods(['getQuery'])->getMock();
        $builder->method('getQuery')->willReturn($query);
        $em->method('createQueryBuilder')->willReturn($builder);
        $em->method('wrapInTransaction')->willReturnCallback(static fn (callable $work) => $work());
        $auth = $this->createMock(AuthorizationCheckerInterface::class);
        $auth->method('isGranted')->willReturnCallback(static fn (string $role) => in_array($role, $roles, true));
        $container = new Container();
        $container->set('security.authorization_checker', $auth);
        $controller = new ReservaCasalController($em);
        $controller->setContainer($container);

        return [$controller, $em, $builder, $query];
    }

    public function testDisponibilidadNoExponeIdentidadesYSiempreUsaLaEntidadPropia(): void
    {
        $usuario = $this->usuario();
        $aprobada = new ReservaCasal($this->usuario($usuario->getEntidad()), new \DateTimeImmutable('2099-03-19'), '12:00', '14:00');
        $aprobada->estado = Estado::Aprobada;
        $pendiente = new ReservaCasal($usuario, new \DateTimeImmutable('2099-03-19'), '17:00', '18:00');
        [$controller, , $builder] = $this->entorno([$aprobada, $pendiente], ['ROLE_ADMIN_ENTIDAD', 'ROLE_SUPERADMIN']);
        $response = $controller->disponibilidad($usuario, Request::create('/', 'GET', ['fecha' => '2099-03-19']));
        $data = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame([['inicio' => '12:00', 'fin' => '14:00']], $data['ocupadas']);
        self::assertSame([['inicio' => '17:00', 'fin' => '18:00']], $data['pendientesPropias']);
        self::assertSame($usuario->getEntidad(), $builder->getParameter('entidad')->getValue());
        self::assertSame($usuario, $builder->getParameter('usuario')->getValue());
        self::assertStringContainsString('r.estado = :pendiente AND r.solicitante = :usuario', $builder->getDQL());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    #[DataProvider('fechasInvalidas')]
    public function testDisponibilidadRechazaFechasInvalidas(string $fecha): void
    {
        [$controller, $em] = $this->entorno();
        $em->expects(self::never())->method('createQueryBuilder');
        self::assertSame(422, $controller->disponibilidad($this->usuario(), Request::create('/', 'GET', ['fecha' => $fecha]))->getStatusCode());
    }

    public static function fechasInvalidas(): iterable
    {
        yield [''];
        yield ['2099-02-29'];
        yield ['2099-13-01'];
        yield ['19/03/2099'];
    }

    public function testCalendarioSoloConsultaConfirmadasDelIntervaloYNoExponeSolicitantes(): void
    {
        $usuario = $this->usuario();
        $reserva = new ReservaCasal($this->usuario($usuario->getEntidad()), new \DateTimeImmutable('2099-03-19'), '12:00', '14:00');
        $reserva->estado = Estado::Aprobada;
        [$controller, , $builder] = $this->entorno([$reserva]);
        $response = $controller->listar($usuario, Request::create('/', 'GET', [
            'vista' => 'calendario', 'desde' => '2099-03-01', 'hasta' => '2099-03-31',
        ]));
        $data = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('aprobada', $builder->getParameter('aprobada')->getValue());
        self::assertSame('2099-03-01', $builder->getParameter('desde')->getValue());
        self::assertSame($usuario->getEntidad(), $builder->getParameter('entidad')->getValue());
        self::assertStringContainsString('r.estado = :aprobada', $builder->getDQL());
        self::assertNull($data['items'][0]['solicitante']);
        self::assertNull($data['items'][0]['entidad']);
    }

    public function testHistorialPropioNoEstaLimitadoAFechasFuturas(): void
    {
        $usuario = $this->usuario();
        [$controller, , $builder] = $this->entorno();
        $controller->listar($usuario, Request::create('/', 'GET', ['vista' => 'solicitudes']));
        self::assertSame($usuario, $builder->getParameter('usuario')->getValue());
        self::assertNull($builder->getParameter('hoy'));
        self::assertStringNotContainsString('OR r.estado', $builder->getDQL());
    }

    public function testGestionGlobalConservaAccesoDelSuperadmin(): void
    {
        [$controller, , $builder] = $this->entorno([], ['ROLE_ADMIN_ENTIDAD', 'ROLE_SUPERADMIN']);
        $controller->listar($this->usuario(), Request::create('/', 'GET', ['vista' => 'solicitudes']));
        self::assertNull($builder->getParameter('entidad'));
        self::assertNull($builder->getParameter('usuario'));
    }

    public function testSolicitudFuturaSinConflictoSeGuardaBajoBloqueo(): void
    {
        [$controller, $em, , $query] = $this->entorno();
        $usuario = $this->usuario();
        $em->expects(self::once())->method('lock')->with($usuario->getEntidad(), LockMode::PESSIMISTIC_WRITE);
        $query->expects(self::once())->method('setLockMode')->with(LockMode::PESSIMISTIC_WRITE)->willReturnSelf();
        $query->expects(self::once())->method('setHint')->with(Query::HINT_REFRESH, true)->willReturnSelf();
        $em->expects(self::once())->method('persist')->with(self::callback(static fn (ReservaCasal $r) =>
            $r->fecha->format('Y-m-d') === '2099-03-19' && $r->estado === Estado::Pendiente
        ));
        self::assertSame(201, $controller->solicitar($usuario, $this->solicitud())->getStatusCode());
    }

    public function testSolicitudSolapadaConConfirmadaNoSeGuarda(): void
    {
        $usuario = $this->usuario();
        $reserva = new ReservaCasal($this->usuario($usuario->getEntidad()), new \DateTimeImmutable('2099-03-19'), '13:00', '15:00');
        $reserva->estado = Estado::Aprobada;
        [$controller, $em] = $this->entorno([$reserva]);
        $em->expects(self::never())->method('persist');
        self::assertSame(409, $controller->solicitar($usuario, $this->solicitud())->getStatusCode());
    }

    public function testSolicitudInvalidaNoAbreTransaccion(): void
    {
        [$controller, $em] = $this->entorno();
        $em->expects(self::never())->method('wrapInTransaction');
        self::assertSame(422, $controller->solicitar($this->usuario(), $this->solicitud('14:00', '12:00'))->getStatusCode());
    }

    #[DataProvider('resoluciones')]
    public function testResoluciones(string $accion, Estado $inicial, Estado $final): void
    {
        $usuario = $this->usuario();
        $reserva = new ReservaCasal($usuario, new \DateTimeImmutable('2099-03-19'), '12:00', '14:00');
        $reserva->estado = $inicial;
        [$controller, $em] = $this->entorno([$reserva], ['ROLE_ADMIN_ENTIDAD']);
        $repo = $this->createMock(EntityRepository::class);
        $repo->method('findOneBy')->with(['id' => 1, 'entidad' => $usuario->getEntidad()])->willReturn($reserva);
        $em->method('getRepository')->with(ReservaCasal::class)->willReturn($repo);
        $em->expects(self::once())->method('lock')->with($reserva->entidad, LockMode::PESSIMISTIC_WRITE);
        $em->expects(self::once())->method('refresh')->with($reserva, LockMode::PESSIMISTIC_WRITE);

        self::assertSame(204, $controller->resolver($usuario, 1, $accion)->getStatusCode());
        self::assertSame($final, $reserva->estado);
    }

    public static function resoluciones(): iterable
    {
        yield ['aprobar', Estado::Pendiente, Estado::Aprobada];
        yield ['rechazar', Estado::Pendiente, Estado::Rechazada];
        yield ['cancelar', Estado::Pendiente, Estado::Cancelada];
        yield ['cancelar', Estado::Aprobada, Estado::Cancelada];
    }

    public function testSegundaAprobacionSolapadaSeRechazaTrasRefrescar(): void
    {
        $usuario = $this->usuario();
        $reserva = new ReservaCasal($usuario, new \DateTimeImmutable('2099-03-19'), '12:00', '14:00');
        $otra = new ReservaCasal($this->usuario($usuario->getEntidad()), $reserva->fecha, '13:00', '15:00');
        $otra->estado = Estado::Aprobada;
        [$controller, $em, , $query] = $this->entorno([$reserva, $otra], ['ROLE_ADMIN_ENTIDAD']);
        $repo = $this->createConfiguredMock(EntityRepository::class, ['findOneBy' => $reserva]);
        $em->method('getRepository')->willReturn($repo);
        $query->expects(self::once())->method('setHint')->with(Query::HINT_REFRESH, true)->willReturnSelf();
        self::assertSame(409, $controller->resolver($usuario, 1, 'aprobar')->getStatusCode());
        self::assertSame(Estado::Pendiente, $reserva->estado);
    }

    #[DataProvider('accionesDeOtros')]
    public function testUsuarioNoPuedeGestionarSolicitudesAjenas(string $accion): void
    {
        $usuario = $this->usuario();
        $reserva = new ReservaCasal($this->usuario($usuario->getEntidad()), new \DateTimeImmutable('2099-03-19'), '12:00', '14:00');
        [$controller, $em] = $this->entorno();
        $em->method('getRepository')->willReturn($this->createConfiguredMock(EntityRepository::class, ['findOneBy' => $reserva]));
        $this->expectException(AccessDeniedException::class);
        $controller->resolver($usuario, 1, $accion);
    }

    public static function accionesDeOtros(): iterable
    {
        yield ['aprobar'];
        yield ['rechazar'];
        yield ['cancelar'];
    }

    public function testUsuarioPuedeRetirarSuPropiaSolicitud(): void
    {
        $usuario = $this->usuario();
        $reserva = new ReservaCasal($usuario, new \DateTimeImmutable('2099-03-19'), '12:00', '14:00');
        [$controller, $em] = $this->entorno();
        $em->method('getRepository')->willReturn($this->createConfiguredMock(EntityRepository::class, ['findOneBy' => $reserva]));
        self::assertSame(204, $controller->resolver($usuario, 1, 'cancelar')->getStatusCode());
    }

    public function testUsuarioSinAccesoNoPuedeConsultarDisponibilidad(): void
    {
        [$controller, $em] = $this->entorno();
        $em->expects(self::never())->method('createQueryBuilder');
        $this->expectException(AccessDeniedException::class);
        $controller->disponibilidad($this->usuario(acceso: false), Request::create('/'));
    }

    private function solicitud(string $inicio = '12:00', string $fin = '14:00'): Request
    {
        return Request::create('/', 'POST', content: json_encode([
            'fecha' => '2099-03-19', 'inicio' => $inicio, 'fin' => $fin,
        ], JSON_THROW_ON_ERROR));
    }
}
