<?php

declare(strict_types=1);

namespace App\Controller\Payment;

use App\Service\Payment\PaymentProcessor;
use App\Service\Payment\RedsysService;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Controlador unificado para notificaciones y respuestas de Redsys.
 *
 * Endpoints:
 * - POST /payment/notification  → Notificación server-to-server de Redsys (firma obligatoria)
 * - GET  /payment/ok            → Redirección del usuario tras pago exitoso
 * - GET  /payment/ko            → Redirección del usuario tras pago fallido/cancelado
 */
#[Route('/payment', name: 'payment_')]
final class PaymentCallbackController extends AbstractController
{
    public function __construct(
        private readonly RedsysService $redsys,
        private readonly PaymentProcessor $processor,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Notificación server-to-server (webhook) de Redsys.
     *
     * Redsys llama a esta URL independientemente de si el usuario completa el flujo.
     * Es la única fuente de verdad para el estado del pago.
     * Debe responder 200 para que Redsys no reintente.
     */
    #[Route('/notification', name: 'notification', methods: ['POST'])]
    public function notification(Request $request): Response
    {
        $signatureVersion   = $request->request->get('Ds_SignatureVersion', '');
        $merchantParameters = $request->request->get('Ds_MerchantParameters', '');
        $signature          = $request->request->get('Ds_Signature', '');

        $this->logger->info('Redsys notification received', [
            'ip' => $request->getClientIp(),
        ]);

        // Validar firma ANTES de cualquier procesamiento
        if (!$this->redsys->validateNotification($merchantParameters, $signature)) {
            $this->logger->error('Invalid Redsys signature on notification', [
                'ip'     => $request->getClientIp(),
                'params' => mb_substr($merchantParameters, 0, 200),
            ]);

            // Devolver 200 igualmente para que Redsys no reintente con una notificación manipulada
            return new Response('KO', Response::HTTP_OK);
        }

        try {
            $decoded = $this->redsys->decodeNotificationParams($merchantParameters);
            $result  = $this->processor->processNotification($decoded);

            $this->logger->info('Redsys notification processed', $result);

            return new Response('OK', Response::HTTP_OK);

        } catch (\Throwable $e) {
            $this->logger->error('Error processing Redsys notification', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            // Devolver 200 para evitar reintentos. El pago queda en pending y
            // se puede reconciliar manualmente.
            return new Response('ERROR', Response::HTTP_OK);
        }
    }

    /**
     * Redirección del usuario tras pago exitoso.
     * NO es la confirmación del pago — eso llega por /notification.
     * Aquí simplemente mostramos feedback al usuario.
     */
    #[Route('/ok', name: 'ok', methods: ['GET'])]
    public function ok(Request $request): Response
    {
        $order = $request->query->get('order', '');

        $this->logger->info('User returned after successful payment', ['order' => $order]);

        // Redirigir a la app con un mensaje de confirmación
        // El estado real se actualiza por el webhook, no por esta URL
        return $this->redirectToRoute('app_payment_success', ['order' => $order]);
    }

    /**
     * Redirección del usuario tras pago fallido o cancelado.
     */
    #[Route('/ko', name: 'ko', methods: ['GET'])]
    public function ko(Request $request): Response
    {
        $order = $request->query->get('order', '');

        $this->logger->info('User returned after failed/cancelled payment', ['order' => $order]);

        return $this->redirectToRoute('app_payment_failed', ['order' => $order]);
    }
}
