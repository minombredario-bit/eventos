<?php

namespace App\Tests\Unit\Controller;

use App\Controller\EventoController;
use App\Entity\Inscripcion;
use App\Entity\InscripcionLinea;
use App\Entity\Invitado;
use App\Entity\ActividadEvento;
use App\Entity\SeleccionParticipanteEvento;
use App\Entity\Usuario;
use App\Enum\EstadoInscripcionEnum;
use App\Enum\EstadoLineaInscripcionEnum;
use App\Enum\EstadoPagoEnum;
use App\Repository\EventoRepository;
use App\Repository\InscripcionRepository;
use App\Repository\InvitadoRepository;
use App\Repository\SeleccionParticipanteEventoRepository;
use App\Repository\UsuarioRepository;
use App\Service\InscripcionService;
use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;

class EventoControllerTest extends TestCase
{
    public static function registrationPayloads(): iterable
    {
        $linea = ['usuario' => '/api/usuarios/user-1', 'actividad' => '/api/actividad_eventos/act-1'];
        yield 'frontend' => [['persona' => $linea]];
        yield 'legacy' => [['personas' => [$linea]]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('registrationPayloads')]
    public function testInscribirmeAcceptsActividadPayloadAndReturnsDualAliases(array $body): void
    {
        $entidad = $this->createConfiguredMock(\App\Entity\Entidad::class, ['getId' => 'entidad-1']);

        $evento = $this->createConfiguredMock(\App\Entity\Evento::class, [
            'getId' => 'evento-1',
            'getEntidad' => $entidad,
        ]);

        $usuario = $this->createConfiguredMock(Usuario::class, [
            'getId' => 'user-1',
            'getEntidad' => $entidad,
        ]);

        $linea = $this->createConfiguredMock(InscripcionLinea::class, [
            'getId' => 'linea-1',
            'getNombrePersonaSnapshot' => 'Ana Invitada',
            'getTipoPersonaSnapshot' => 'adulto',
            'getFranjaComidaSnapshot' => 'comida',
            'getNombreActividadSnapshot' => 'Taller de paella',
            'getActividad' => $this->createConfiguredMock(ActividadEvento::class, ['getId' => 'act-1']),
            'getPrecioUnitario' => 12.5,
            'isEsDePagoSnapshot' => true,
            'getEstadoLinea' => EstadoLineaInscripcionEnum::PENDIENTE,
            'isPagada' => false,
        ]);

        $inscripcion = $this->createConfiguredMock(Inscripcion::class, [
            'getId' => 'insc-1',
            'getCodigo' => 'ENT-2026-AAAAAA',
            'getEstadoInscripcion' => EstadoInscripcionEnum::PENDIENTE,
            'getEstadoPago' => EstadoPagoEnum::PENDIENTE,
            'getImporteTotal' => 12.5,
            'getImportePagado' => 0.0,
            'getLineas' => new ArrayCollection([$linea]),
        ]);

        $inscripcionService = $this->createMock(InscripcionService::class);
        $inscripcionService
            ->expects($this->once())
            ->method('crearInscripcion')
            ->with(
                $evento,
                $usuario,
                $this->callback(static fn(array $personas): bool => ($personas[0]['actividad'] ?? null) === '/api/actividad_eventos/act-1'),
            )
            ->willReturn($inscripcion);

        $eventoRepository = $this->createMock(EventoRepository::class);
        $eventoRepository->method('find')->with('evento-1')->willReturn($evento);

        $controller = $this->buildController(
            $usuario,
            $eventoRepository,
            $this->createMock(InscripcionRepository::class),
            $this->createMock(InvitadoRepository::class),
            $this->createMock(UsuarioRepository::class),
            $this->createMock(SeleccionParticipanteEventoRepository::class),
            $inscripcionService,
        );

        $request = Request::create('/api/eventos/evento-1/inscribirme', 'POST', [], [], [], [], json_encode($body, \JSON_THROW_ON_ERROR));

        $response = $controller->inscribirme('evento-1', $request);
        $payload = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('act-1', $payload['lineas'][0]['actividadId']);
        $this->assertSame('Taller de paella', $payload['lineas'][0]['nombreActividadSnapshot']);
        $this->assertSame('Taller de paella', $payload['lineas'][0]['nombreActividadSnapshot']);
        $this->assertNull($response->headers->get('Deprecation'));
        $this->assertNull($response->headers->get('Sunset'));
        $this->assertNull($response->headers->get('Warning'));
    }

    public function testInscribirmeUsesActividadWhenActividadAndActividadIdArePresentAndStillFlagsDeprecation(): void
    {
        $entidad = $this->createConfiguredMock(\App\Entity\Entidad::class, ['getId' => 'entidad-1']);

        $evento = $this->createConfiguredMock(\App\Entity\Evento::class, [
            'getId' => 'evento-1',
            'getEntidad' => $entidad,
        ]);

        $usuario = $this->createConfiguredMock(Usuario::class, [
            'getId' => 'user-1',
            'getEntidad' => $entidad,
        ]);

        $inscripcion = $this->createConfiguredMock(Inscripcion::class, [
            'getId' => 'insc-1',
            'getCodigo' => 'ENT-2026-DDDDDD',
            'getEstadoInscripcion' => EstadoInscripcionEnum::PENDIENTE,
            'getEstadoPago' => EstadoPagoEnum::PENDIENTE,
            'getImporteTotal' => 0.0,
            'getImportePagado' => 0.0,
            'getLineas' => new ArrayCollection([]),
        ]);

        $inscripcionService = $this->createMock(InscripcionService::class);
        $inscripcionService
            ->expects($this->once())
            ->method('crearInscripcion')
            ->with(
                $evento,
                $usuario,
                $this->callback(static fn(array $personas): bool =>
                    ($personas[0]['actividad'] ?? null) === '/api/actividad_eventos/actividad-canonic-1'
                ),
            )
            ->willReturn($inscripcion);

        $eventoRepository = $this->createMock(EventoRepository::class);
        $eventoRepository->method('find')->with('evento-1')->willReturn($evento);

        $controller = $this->buildController(
            $usuario,
            $eventoRepository,
            $this->createMock(InscripcionRepository::class),
            $this->createMock(InvitadoRepository::class),
            $this->createMock(UsuarioRepository::class),
            $this->createMock(SeleccionParticipanteEventoRepository::class),
            $inscripcionService,
        );

        $request = Request::create('/api/eventos/evento-1/inscribirme', 'POST', [], [], [], [], json_encode([
            'personas' => [[
                'usuario' => '/api/usuarios/user-1',
                'actividad' => '/api/actividad_eventos/actividad-canonic-1',
            ]],
        ], \JSON_THROW_ON_ERROR));

        $response = $controller->inscribirme('evento-1', $request);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertNull($response->headers->get('Deprecation'));
        $this->assertNull($response->headers->get('Sunset'));
        $this->assertNull($response->headers->get('Warning'));
        $this->assertNull($response->headers->get('Link'));
    }

    public function testInscribirmeDoesNotAttributeDifferentParticipantsToTheFirstUser(): void
    {
        $entidad = $this->createConfiguredMock(\App\Entity\Entidad::class, ['getId' => 'entidad-1']);
        $evento = $this->createConfiguredMock(\App\Entity\Evento::class, ['getEntidad' => $entidad]);
        $service = $this->createMock(InscripcionService::class);
        $service->expects($this->never())->method('crearInscripcion');
        $controller = $this->buildController(
            $this->createConfiguredMock(Usuario::class, ['getId' => 'user-1', 'getEntidad' => $entidad]),
            $this->createConfiguredMock(EventoRepository::class, ['find' => $evento]),
            $this->createMock(InscripcionRepository::class),
            $this->createMock(InvitadoRepository::class),
            $this->createMock(UsuarioRepository::class),
            $this->createMock(SeleccionParticipanteEventoRepository::class),
            $service,
        );
        $request = Request::create('/api/eventos/evento-1/inscribirme', 'POST', [], [], [], [], json_encode([
            'personas' => [
                ['usuario' => 'user-1', 'actividad' => 'act-1'],
                ['usuario' => 'user-2', 'actividad' => 'act-2'],
            ],
        ], JSON_THROW_ON_ERROR));
        $this->assertSame(400, $controller->inscribirme('evento-1', $request)->getStatusCode());
    }

    private function getOperation(string $resource, string $template): \ApiPlatform\Metadata\HttpOperation
    {
        $attributes = (new \ReflectionClass($resource))->getAttributes(\ApiPlatform\Metadata\ApiResource::class);
        foreach ($attributes as $attribute) {
            foreach ($attribute->newInstance()->getOperations() as $operation) {
                if ($operation->getUriTemplate() === $template && $operation->getMethod() === 'GET') {
                    return $operation;
                }
            }
        }
        $this->fail("GET $template is not registered");
    }

    public function testActividadesCanonicalRouteDoesNotReturnDeprecationHeaders(): void
    {
        $operation = $this->getOperation(ActividadEvento::class, '/actividad_eventos');
        $this->assertInstanceOf(\ApiPlatform\Metadata\GetCollection::class, $operation);
        $this->assertNull($operation->getDeprecationReason());
        $request = Request::create('/api/actividad_eventos', 'GET', ['evento' => 'evento-1']);
        $response = (new \ApiPlatform\State\Processor\RespondProcessor())->process(
            '[]', $operation, [], ['request' => $request],
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNull($response->headers->get('Deprecation'));
        $this->assertNull($response->headers->get('Sunset'));
        $this->assertNull($response->headers->get('Link'));
    }

    public function testGetApuntadosIncludesSelectedInvitadoWhenStillActive(): void
    {
        $page = $this->getApuntadosForGuest(false);
        $this->assertSame(1, $page->totalItems);
        $this->assertCount(1, $page->member);
        $this->assertSame('Ana Invitada', $page->member[0]->nombreCompleto);
        $this->assertSame(['Taller'], $page->member[0]->opciones);
    }

    public function testGetApuntadosOmitsDeletedInvitadoFromVisibleList(): void
    {
        $page = $this->getApuntadosForGuest(true);
        $this->assertSame(0, $page->totalItems);
        $this->assertSame([], $page->member);
    }

    private function getApuntadosForGuest(bool $deleted): \App\Dto\ApuntadosPageOutput
    {
        $entidad = $this->createConfiguredMock(\App\Entity\Entidad::class, ['getId' => 'entidad-1']);
        $evento = $this->createConfiguredMock(\App\Entity\Evento::class, [
            'getId' => 'evento-1',
            'getTitulo' => 'Evento',
            'getFechaEvento' => new \DateTimeImmutable('2026-04-01'),
            'getEntidad' => $entidad,
        ]);
        $usuario = $this->createConfiguredMock(Usuario::class, [
            'getId' => 'user-1',
            'getEntidad' => $entidad,
        ]);
        $invitado = (new Invitado())
            ->setEvento($evento)
            ->setNombre('Ana')
            ->setApellidos('Invitada')
            ->setDeletedAt($deleted ? new \DateTimeImmutable() : null);
        $seleccion = (new SeleccionParticipanteEvento())
            ->setEvento($evento)
            ->setInscritoPorUsuario($usuario)
            ->setInvitado($invitado);

        $eventos = $this->createMock(EventoRepository::class);
        $eventos->expects($this->once())->method('find')->with('evento-1')->willReturn($evento);
        $invitados = $this->createMock(InvitadoRepository::class);
        $invitados->expects($this->once())->method('find')->with($invitado->getId())->willReturn($invitado);
        $selecciones = $this->createMock(SeleccionParticipanteEventoRepository::class);
        $selecciones->expects($this->once())->method('findBy')->with(['evento' => $evento])->willReturn([$seleccion]);

        $linea = $this->createConfiguredMock(InscripcionLinea::class, [
            'getInvitado' => $invitado,
            'getEstadoLinea' => EstadoLineaInscripcionEnum::PENDIENTE,
            'getNombreActividadSnapshot' => 'Taller',
        ]);
        $inscripcion = $this->createConfiguredMock(Inscripcion::class, [
            'getId' => 'insc-1',
            'getLineas' => new ArrayCollection([$linea]),
        ]);
        $inscripciones = $this->createMock(InscripcionRepository::class);
        $inscripciones->expects($deleted ? $this->never() : $this->once())
            ->method('findOneByInvitadoAndEvento')
            ->with($invitado->getId(), 'evento-1')
            ->willReturn($inscripcion);

        $operation = $this->getOperation(\App\Entity\Evento::class, '/eventos/{id}/apuntados');
        $this->assertSame(\App\State\ApuntadosProvider::class, $operation->getProvider());
        $provider = new \App\State\ApuntadosProvider(
            $this->createConfiguredMock(\Symfony\Bundle\SecurityBundle\Security::class, ['getUser' => $usuario]),
            $eventos, $invitados, $selecciones, $inscripciones, $this->createMock(UsuarioRepository::class),
        );
        $page = $provider->provide($operation, ['id' => 'evento-1']);
        $response = (new \ApiPlatform\State\Processor\RespondProcessor())->process(
            json_encode($page, JSON_THROW_ON_ERROR), $operation, [], ['request' => new Request()],
        );
        $this->assertSame(200, $response->getStatusCode());
        return $page;
    }

    private function buildController(
        Usuario $usuario,
        EventoRepository $eventoRepository,
        InscripcionRepository $inscripcionRepository,
        InvitadoRepository $invitadoRepository,
        UsuarioRepository $usuarioRepository,
        SeleccionParticipanteEventoRepository $seleccionRepository,
        ?InscripcionService $inscripcionService = null,
    ): EventoController {
        $controller = $this->getMockBuilder(EventoController::class)
            ->setConstructorArgs([
                $eventoRepository,
                $inscripcionService ?? $this->createMock(InscripcionService::class),
                $inscripcionRepository,
                $invitadoRepository,
                $usuarioRepository,
                $seleccionRepository,
                $this->createMock(\ApiPlatform\Metadata\IriConverterInterface::class),
            ])
            ->onlyMethods(['getUser'])
            ->getMock();

        $controller->method('getUser')->willReturn($usuario);
        $controller->setContainer(new Container());

        return $controller;
    }
}
