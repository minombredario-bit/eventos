<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\ReservaCasal;
use App\Entity\Usuario;
use App\Enum\EstadoReservaCasal as Estado;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/reservas_casal')]
final class ReservaCasalController extends AbstractController
{
    public function __construct(private EntityManagerInterface $em) {}

    private function ahora(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('Europe/Madrid'));
    }

    #[Route('', methods: ['GET'])]
    public function listar(#[CurrentUser] Usuario $usuario): JsonResponse
    {
        if (!$usuario->puedeAcceder()) {
            throw $this->createAccessDeniedException();
        }
        $admin = $this->isGranted('ROLE_ADMIN_ENTIDAD');
        $query = $this->em->createQueryBuilder()
            ->select('r', 'u')->from(ReservaCasal::class, 'r')->join('r.solicitante', 'u')
            ->where('r.fecha >= :hoy')
            ->setParameter('hoy', $this->ahora()->format('Y-m-d'))
            ->orderBy('r.fecha')->addOrderBy('r.inicio');
        $global = $this->isGranted('ROLE_SUPERADMIN');
        if (!$global) {
            $query->andWhere('r.entidad = :entidad')->setParameter('entidad', $usuario->getEntidad());
        }
        if (!$admin) {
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

        return new JsonResponse(['admin' => $admin, 'items' => $items]);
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

        return $this->em->wrapInTransaction(function () use ($usuario, $fecha, $inicio, $fin) {
            $this->em->lock($usuario->getEntidad(), LockMode::PESSIMISTIC_WRITE);
            $reserva = new ReservaCasal($usuario, new \DateTimeImmutable($fecha), $inicio, $fin);
            if ($this->hayConflicto($reserva)) {
                return $this->conflicto();
            }
            $this->em->persist($reserva);

            return new JsonResponse(null, 201);
        });
    }

    #[Route('/{id}/{accion}', requirements: ['id' => '\d+', 'accion' => 'aprobar|rechazar|cancelar'], methods: ['POST'])]
    public function resolver(#[CurrentUser] Usuario $usuario, int $id, string $accion): JsonResponse
    {
        if (!$usuario->puedeAcceder()) {
            throw $this->createAccessDeniedException();
        }

        return $this->em->wrapInTransaction(function () use ($usuario, $id, $accion) {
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

            return new JsonResponse(null, 204);
        });
    }

    private function hayConflicto(ReservaCasal $reserva): bool
    {
        $reservas = $this->em->createQueryBuilder()
            ->select('r')->from(ReservaCasal::class, 'r')
            ->where('r.entidad = :entidad AND r.fecha = :fecha')
            ->setParameter('entidad', $reserva->entidad)->setParameter('fecha', $reserva->fecha)
            ->getQuery()->setLockMode(LockMode::PESSIMISTIC_WRITE)->getResult();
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
