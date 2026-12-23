<?php

namespace App\Controller;

use ApiPlatform\Metadata\IriConverterInterface;
use App\Entity\Evento;
use App\Entity\SeleccionParticipanteEvento;
use App\Entity\Usuario;
use App\Repository\EventoRepository;
use App\Repository\InvitadoRepository;
use App\Repository\InscripcionRepository;
use App\Repository\SeleccionParticipanteEventoRepository;
use App\Repository\UsuarioRepository;
use App\Service\InscripcionService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Annotation\Route;

#[Route('/api')]
class EventoController extends AbstractController
{
    public function __construct(
        private readonly EventoRepository $eventoRepository,
        private readonly InscripcionService $inscripcionService,
        private readonly InscripcionRepository $inscripcionRepository,
        private readonly InvitadoRepository $invitadoRepository,
        private readonly UsuarioRepository $usuarioRepository,
        private readonly SeleccionParticipanteEventoRepository $seleccionParticipanteEventoRepository,
        private readonly IriConverterInterface $iriConverter,
    ) {
    }

    /**
     * Register for an event.
     */
    #[Route('/eventos/{id}/inscribirme', name: 'api_eventos_inscribirme', methods: ['POST'])]
    public function inscribirme(string $id, Request $request): JsonResponse
    {
        /** @var Usuario $loggedUser */
        $loggedUser = $this->getUser();

        $evento = $this->eventoRepository->find($id);

        if (!$evento) {
            return $this->json(['error' => 'Evento no encontrado'], 404);
        }

        if ($evento->getEntidad()->getId() !== $loggedUser->getEntidad()->getId() && !$this->isGranted('ROLE_SUPERADMIN')) {
            return $this->json(['error' => 'No tienes acceso a este evento'], 403);
        }

        $data = json_decode($request->getContent(), true);

        $personas = isset($data['persona']) ? [$data['persona']] : ($data['personas'] ?? []);
        if (!is_array($personas) || !array_is_list($personas) || !$personas) {
            return $this->json(['error' => 'Se requiere al menos una persona'], 400);
        }

        $usuarioId = null;
        foreach ($personas as $linea) {
            $iri = $linea['usuario'] ?? null;
            if (!is_string($iri) || basename($iri) === '') {
                return $this->json(['error' => 'Se requiere un usuario'], 400);
            }
            $usuarioId ??= basename($iri);
            if ($usuarioId !== basename($iri)) {
                return $this->json(['error' => 'Las actividades deben pertenecer al mismo usuario'], 400);
            }
        }
        $persona = $usuarioId === $loggedUser->getId() ? $loggedUser : $this->usuarioRepository->find($usuarioId);

        if ($persona === null) {
            return $this->json(['error' => 'Usuario no encontrado'], 404);
        }

        try {
            $inscripcion = $this->inscripcionService->crearInscripcion(
                $evento,
                $persona,
                $personas,
            );

            return $this->json([
                'id' => $inscripcion->getId(),
                'codigo' => $inscripcion->getCodigo(),
                'estado' => $inscripcion->getEstadoInscripcion()->value,
                'estadoPago' => $inscripcion->getEstadoPago()->value,
                'importeTotal' => $inscripcion->getImporteTotal(),
                'importePagado' => $inscripcion->getImportePagado(),
                'lineas' => array_map(fn($linea) => [
                    'id' => $linea->getId(),
                    'nombrePersonaSnapshot' => $linea->getNombrePersonaSnapshot(),
                    'tipoPersonaSnapshot' => $linea->getTipoPersonaSnapshot(),
                    'franjaComidaSnapshot' => $linea->getFranjaComidaSnapshot(),
                    'nombreActividadSnapshot' => $linea->getNombreActividadSnapshot(),
                    'actividadId' => $linea->getActividad()->getId(),
                    'precioUnitario' => $linea->getPrecioUnitario(),
                    'esDePagoSnapshot' => $linea->isEsDePagoSnapshot(),
                    'estadoLinea' => $linea->getEstadoLinea()->value,
                    'pagada' => $linea->isPagada(),
                ], $inscripcion->getLineas()->toArray()),
            ], 201);
        } catch (UnprocessableEntityHttpException $e) {
            return $this->json([
                'error' => $e->getMessage(),
                'code' => InscripcionService::ERROR_CODE_INSCRIPCION_CERRADA,
            ], 422);
        } catch (BadRequestHttpException $e) {
            return $this->json(['error' => $e->getMessage()], 400);
        }
    }
}
