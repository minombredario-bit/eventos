<?php

declare(strict_types=1);

namespace App\Controller\Payment;

use App\Repository\PaymentRepository;
use App\Service\Payment\PaymentProcessor;
use App\Service\Payment\RedsysService;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Controlador de callbacks de Redsys.
 *
 * Cambios respecto a la versión base:
 *   - ok() y ko() incluyen paymentId (UUID) en la redirección al frontend.
 *   - El frontend puede usar paymentId directamente para polling.
 *   - Usa el parámetro app.frontend_url del contenedor.
 */
#[Route('/api/payment', name: 'payment_')]
final class PaymentCallbackController extends AbstractController
{
    public function __construct(
        private readonly RedsysService    $redsys,
        private readonly PaymentProcessor $processor,
        private readonly PaymentRepository $paymentRepository,
        private readonly LoggerInterface  $logger,
        private readonly string $defaultUri
    ) {}

    /**
     * POST /api/payment/notification
     * Webhook server-to-server de Redsys.
     */
    #[Route('/notification', name: 'notification', methods: ['POST'])]
    public function notification(Request $request): Response
    {
        $signatureVersion   = $request->request->get('Ds_SignatureVersion', '');
        $merchantParameters = $request->request->get('Ds_MerchantParameters', '');
        $signature          = $request->request->get('Ds_Signature', '');

        try {
            if ($signatureVersion !== 'HMAC_SHA256_V1' || !$this->redsys->validateNotification($merchantParameters, $signature)) {
                return new Response('KO', Response::HTTP_BAD_REQUEST);
            }
            $result = $this->processor->processNotification($this->redsys->decodeNotificationParams($merchantParameters));
            return $result['processed'] ? new Response('OK') : new Response('KO', Response::HTTP_BAD_REQUEST);
        } catch (\Throwable $e) {
            $this->logger->error('Error processing Redsys notification', ['exceptionType' => $e::class]);
            return new Response('KO', Response::HTTP_SERVICE_UNAVAILABLE);
        }
    }

    /**
     * GET /api/payment/ok
     * Redsys redirige al usuario tras pago exitoso.
     * Redirige a la SPA con result=ok + paymentId para polling.
     */
    #[Route('/ok', name: 'ok', methods: ['GET'])]
    public function ok(Request $request): Response
    {
        $order = $request->query->get('order', '');

        $params = ['result' => 'ok', 'order' => $order];

        // Añadir paymentId si encontramos el pago por redsysOrder
        if ($order !== '') {
            $payment = $this->paymentRepository->findOneByRedsysOrder($order);
            if ($payment !== null) {
                $params['paymentId'] = (string) $payment->getId();
            }
        }

        return $this->redirect(
            $this->defaultUri . '/eventos/pago-resultado?' . http_build_query($params)
        );
    }

    /**
     * GET /api/payment/ko
     * Redsys redirige al usuario tras pago fallido o cancelado.
     */
    #[Route('/ko', name: 'ko', methods: ['GET'])]
    public function ko(Request $request): Response
    {
        $order = $request->query->get('order', '');

        $params = ['result' => 'ko', 'order' => $order];

        if ($order !== '') {
            $payment = $this->paymentRepository->findOneByRedsysOrder($order);
            if ($payment !== null) {
                $params['paymentId'] = (string) $payment->getId();
            }
        }

        return $this->redirect(
            $this->defaultUri . '/eventos/pago-resultado?' . http_build_query($params)
        );
    }
}
