<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\ReservaCasal;
use App\Repository\PushSubscriptionRepository;
use App\Repository\UsuarioRepository;

final class ReservaCasalNotificationService
{
    public function __construct(
        private readonly EmailQueueService $emailQueue,
        private readonly UsuarioRepository $usuarios,
        private readonly PushSubscriptionRepository $pushSubscriptions,
        private readonly PushNotificationSenderInterface $pushNotifications,
        private readonly string $defaultUri,
    ) {}

    public function encolarSolicitud(ReservaCasal $reserva): void
    {
        $solicitante = $reserva->solicitante;
        $contexto = $this->contexto($reserva) + [
            'accion' => 'nueva',
            'nombre' => $solicitante->getNombre(),
            'solicitante' => trim($solicitante->getNombre() . ' ' . $solicitante->getApellidos()),
        ];
        $asunto = sprintf('Nueva solicitud del casal para el %s', $reserva->fecha->format('d/m/Y'));

        foreach ($this->usuarios->findAdministradoresActivosByEntidad($reserva->entidad) as $administrador) {
            if ($administrador->getId() === $solicitante->getId()) {
                continue;
            }

            $this->emailQueue->enqueue(
                $administrador->getEmail(),
                $asunto,
                'email/reserva_casal.html.twig',
                array_replace($contexto, ['nombre' => $administrador->getNombre()]),
                $reserva->entidad,
                $administrador,
            );
        }
    }

    public function enviarPushSolicitud(ReservaCasal $reserva): void
    {
        $subscriptions = [];
        foreach ($this->usuarios->findAdministradoresActivosByEntidad($reserva->entidad) as $administrador) {
            if ($administrador->getId() === $reserva->solicitante->getId()) {
                continue;
            }
            array_push(
                $subscriptions,
                ...$this->pushSubscriptions->findByUsuarioId((string) $administrador->getId()),
            );
        }

        $this->pushNotifications->sendToMany(
            $subscriptions,
            'Nueva solicitud del casal',
            sprintf(
                '%s · %s · %s–%s',
                trim($reserva->solicitante->getNombre() . ' ' . $reserva->solicitante->getApellidos()),
                $reserva->fecha->format('d/m/Y'),
                $reserva->inicio,
                $reserva->fin,
            ),
            '/eventos/casal',
        );
    }

    public function encolarResolucion(ReservaCasal $reserva, string $accion): void
    {
        $accionLabel = match ($accion) {
            'aprobar' => 'aprobada',
            'rechazar' => 'rechazada',
            'cancelar' => 'cancelada',
            default => throw new \InvalidArgumentException('Acción de reserva no válida.'),
        };
        $solicitante = $reserva->solicitante;

        $this->emailQueue->enqueue(
            $solicitante->getEmail(),
            sprintf('Tu solicitud del casal ha sido %s', $accionLabel),
            'email/reserva_casal.html.twig',
            $this->contexto($reserva) + [
                'accion' => $accionLabel,
                'nombre' => $solicitante->getNombre(),
                'solicitante' => trim($solicitante->getNombre() . ' ' . $solicitante->getApellidos()),
            ],
            $reserva->entidad,
            $solicitante,
        );
    }

    public function enviarPushResolucion(ReservaCasal $reserva, string $accion): void
    {
        $accionLabel = match ($accion) {
            'aprobar' => 'aprobada',
            'rechazar' => 'rechazada',
            'cancelar' => 'cancelada',
            default => throw new \InvalidArgumentException('Acción de reserva no válida.'),
        };
        $subscriptions = $this->pushSubscriptions->findByUsuarioId((string) $reserva->solicitante->getId());
        $this->pushNotifications->sendToMany(
            $subscriptions,
            sprintf('Solicitud del casal %s', $accionLabel),
            sprintf(
                '%s · %s–%s',
                $reserva->fecha->format('d/m/Y'),
                $reserva->inicio,
                $reserva->fin,
            ),
            '/eventos/casal',
        );
    }

    private function contexto(ReservaCasal $reserva): array
    {
        return [
            'fecha' => $reserva->fecha->format('d/m/Y'),
            'inicio' => $reserva->inicio,
            'fin' => $reserva->fin,
            'casalUrl' => rtrim($this->defaultUri, '/') . '/eventos/casal',
        ];
    }
}
