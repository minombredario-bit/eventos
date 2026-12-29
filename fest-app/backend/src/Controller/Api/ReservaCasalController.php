<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\ReservaCasal;
use App\Entity\Usuario;
use App\Enum\EstadoReservaCasal as Estado;
use App\Service\ReservaCasalNotificationService;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/reservas_casal')]
final class ReservaCasalController extends AbstractController
{
    public function __construct(
        private EntityManagerInterface $em,
        private ReservaCasalNotificationService $notifications,
    ) {}

    private function ahora(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('Europe/Madrid'));
    }

    #[Route('', methods: ['GET'])]
    public function listar(#[CurrentUser] Usuario $usuario, Request $request): JsonResponse
    {
        if (!$usuario->puedeAcceder()) {
            throw $this->createAccessDeniedException();
        }
        $admin = $this->isGranted('ROLE_ADMIN_ENTIDAD');
        $vista = $request->query->getString('vista');
        if (!in_array($vista, ['', 'calendario', 'solicitudes'], true)) {
            return new JsonResponse(['message' => 'Vista de reservas no válida.'], 422);
        }
        $query = $this->em->createQueryBuilder()
            ->select('r', 'u')->from(ReservaCasal::class, 'r')->join('r.solicitante', 'u')
            ->orderBy('r.fecha')->addOrderBy('r.inicio');
        if ($vista === 'calendario') {
            $desde = $request->query->getString('desde');
            $hasta = $request->query->getString('hasta');
            if (!ReservaCasal::fechaValida($desde) || !ReservaCasal::fechaValida($hasta) || $desde > $hasta) {
                return new JsonResponse(['message' => 'Indica un intervalo de fechas válido.'], 422);
            }
            $query->andWhere('r.fecha BETWEEN :desde AND :hasta AND r.estado = :aprobada')
                ->setParameter('desde', $desde)->setParameter('hasta', $hasta)
                ->setParameter('aprobada', Estado::Aprobada->value);
        } elseif ($vista === '') {
            $query->andWhere('r.fecha >= :hoy')->setParameter('hoy', $this->ahora()->format('Y-m-d'));
        }
        $global = $this->isGranted('ROLE_SUPERADMIN');
        if (!$global) {
            $query->andWhere('r.entidad = :entidad')->setParameter('entidad', $usuario->getEntidad());
        }
        if (!$admin && $vista === 'solicitudes') {
            $query->andWhere('r.solicitante = :usuario')->setParameter('usuario', $usuario);
        } elseif (!$admin && $vista === '') {
            $query->andWhere('r.solicitante = :usuario OR r.estado = :aprobada')
                ->setParameter('usuario', $usuario)->setParameter('aprobada', Estado::Aprobada->value);
        }
        $items = [];
        foreach ($query->getQuery()->getResult() as $r) {
            $items[] = [
                'id' => $r->id, 'fecha' => $r->fecha->format('Y-m-d'),
                'inicio' => $r->inicio, 'fin' => $r->fin, 'estado' => $r->estado->value,
                'entidad' => $global ? $r->entidad->getNombre() : null,
                'propia' => $r->solicitante === $usuario,
                'solicitante' => $admin ? $r->solicitante->getNombreCompleto() : null,
            ];
        }

        return new JsonResponse(['admin' => $admin, 'items' => $items], headers: ['Cache-Control' => 'private, no-store']);
    }

    #[Route('/disponibilidad', methods: ['GET'])]
    public function disponibilidad(#[CurrentUser] Usuario $usuario, Request $request): JsonResponse
    {
        if (!$usuario->puedeAcceder()) {
            throw $this->createAccessDeniedException();
        }
        $fecha = $request->query->getString('fecha');
        if (!ReservaCasal::fechaValida($fecha)) {
            return new JsonResponse(['message' => 'Indica una fecha válida.'], 422);
        }
        // La solicitud siempre se realiza para la entidad del usuario, también en el caso del superadmin.
        $reservas = $this->em->createQueryBuilder()
            ->select('r')->from(ReservaCasal::class, 'r')
            ->where('r.entidad = :entidad AND r.fecha = :fecha')
            ->andWhere('r.estado = :aprobada OR (r.estado = :pendiente AND r.solicitante = :usuario)')
            ->setParameter('entidad', $usuario->getEntidad())->setParameter('fecha', $fecha)
            ->setParameter('aprobada', Estado::Aprobada->value)->setParameter('pendiente', Estado::Pendiente->value)
            ->setParameter('usuario', $usuario)->orderBy('r.inicio')
            ->getQuery()->getResult();
        $ocupadas = [];
        $pendientesPropias = [];
        foreach ($reservas as $reserva) {
            $franja = ['inicio' => $reserva->inicio, 'fin' => $reserva->fin];
            if ($reserva->estado === Estado::Aprobada) {
                $ocupadas[] = $franja;
            } else {
                $pendientesPropias[] = $franja;
            }
        }

        return new JsonResponse([
            'fecha' => $fecha, 'ahora' => $this->ahora()->format(\DateTimeInterface::ATOM),
            'ocupadas' => $ocupadas, 'pendientesPropias' => $pendientesPropias,
        ], headers: ['Cache-Control' => 'private, no-store']);
    }

    #[Route('', methods: ['POST'])]
    public function solicitar(#[CurrentUser] Usuario $usuario, Request $request): JsonResponse
    {
        if (!$usuario->puedeAcceder()) {
            throw $this->createAccessDeniedException();
        }
        $datos = $request->getPayload();
        $fecha = $datos->getString('fecha');
        $inicio = $datos->getString('inicio');
        $fin = $datos->getString('fin');
        if (!ReservaCasal::horarioValido($fecha, $inicio, $fin, $this->ahora())) {
            return new JsonResponse(['message' => 'Elige un horario futuro con inicio y fin en el mismo día.'], 422);
        }

        $resultado = $this->em->wrapInTransaction(function () use ($usuario, $fecha, $inicio, $fin) {
            $this->em->lock($usuario->getEntidad(), LockMode::PESSIMISTIC_WRITE);
            if (!ReservaCasal::horarioValido($fecha, $inicio, $fin, $this->ahora())) {
                return new JsonResponse(['message' => 'Ya ha pasado la hora de inicio.'], 422);
            }
            $reserva = new ReservaCasal($usuario, new \DateTimeImmutable($fecha), $inicio, $fin);
            if ($this->hayConflicto($reserva)) {
                return $this->conflicto();
            }
            $this->em->persist($reserva);
            $this->notifications->encolarSolicitud($reserva);

            return $reserva;
        });
        if ($resultado instanceof JsonResponse) {
            return $resultado;
        }
        $this->notifications->enviarPushSolicitud($resultado);

        return new JsonResponse(null, 201);
    }

    #[Route('/{id}/{accion}', requirements: ['id' => '\d+', 'accion' => 'aprobar|rechazar|cancelar'], methods: ['POST'])]
    public function resolver(#[CurrentUser] Usuario $usuario, int $id, string $accion): JsonResponse
    {
        if (!$usuario->puedeAcceder()) {
            throw $this->createAccessDeniedException();
        }

        $resultado = $this->em->wrapInTransaction(function () use ($usuario, $id, $accion) {
            $criteria = ['id' => $id];
            if (!$this->isGranted('ROLE_SUPERADMIN')) {
                $criteria['entidad'] = $usuario->getEntidad();
            }
            $r = $this->em->getRepository(ReservaCasal::class)->findOneBy($criteria);
            if (!$r) {
                throw $this->createNotFoundException();
            }
            $this->em->lock($r->entidad, LockMode::PESSIMISTIC_WRITE);
            $this->em->refresh($r, LockMode::PESSIMISTIC_WRITE);
            if ($accion !== 'cancelar' || $r->solicitante !== $usuario) {
                $this->denyAccessUnlessGranted('ROLE_ADMIN_ENTIDAD');
            }
            if ($r->estado !== Estado::Pendiente && !($accion === 'cancelar' && $r->estado === Estado::Aprobada)) {
                return new JsonResponse(['message' => 'La solicitud ya se ha resuelto.'], 409);
            }
            if ($accion === 'aprobar') {
                if (!ReservaCasal::horarioValido($r->fecha->format('Y-m-d'), $r->inicio, $r->fin, $this->ahora())) {
                    return new JsonResponse(['message' => 'Ya ha pasado la hora de inicio.'], 409);
                }
                if ($this->hayConflicto($r)) {
                    return $this->conflicto();
                }
            }
            $r->estado = match ($accion) {
                'aprobar' => Estado::Aprobada,
                'rechazar' => Estado::Rechazada,
                'cancelar' => Estado::Cancelada,
            };
            $accionNotificada = $accion !== 'cancelar' || $r->solicitante !== $usuario ? $accion : null;
            if ($accionNotificada !== null) {
                $this->notifications->encolarResolucion($r, $accionNotificada);
            }

            return [$r, $accionNotificada];
        });
        if ($resultado instanceof JsonResponse) {
            return $resultado;
        }
        [$reserva, $accionNotificada] = $resultado;
        if ($accionNotificada !== null) {
            $this->notifications->enviarPushResolucion($reserva, $accionNotificada);
        }

        return new JsonResponse(null, 204);
    }

    private function hayConflicto(ReservaCasal $reserva): bool
    {
        $reservas = $this->em->createQueryBuilder()
            ->select('r')->from(ReservaCasal::class, 'r')
            ->where('r.entidad = :entidad AND r.fecha = :fecha')
            ->setParameter('entidad', $reserva->entidad)->setParameter('fecha', $reserva->fecha)
            ->getQuery()->setLockMode(LockMode::PESSIMISTIC_WRITE)
            // Una entidad ya hidratada no debe conservar un estado anterior a la espera del bloqueo.
            ->setHint(Query::HINT_REFRESH, true)->getResult();
        foreach ($reservas as $otra) {
            if ($otra !== $reserva && $otra->bloquea($reserva->inicio, $reserva->fin, $reserva->solicitante)) {
                return true;
            }
        }

        return false;
    }

    private function conflicto(): JsonResponse
    {
        return new JsonResponse(['message' => 'El horario coincide con una reserva aprobada o una solicitud tuya pendiente.'], 409);
    }
}
