<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Dto\Payment\EconomicSummaryDTO;
use App\Entity\{ColaCorreo, Entidad, Payment, Subscription, Usuario};
use App\Enum\{PaymentMethod, PaymentType};
use App\Repository\PaymentRepository;
use App\Service\Payment\{PaymentProcessor, RedsysService, RedsysTransport, RefundService, SubscriptionRenewalService};
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class PaymentLifecycleTest extends KernelTestCase
{
    public function testDeclinedRetrySchedulesNextAttemptUntilExhaustion(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $em = $container->get('doctrine')->getManager();
        $em->beginTransaction();
        try {
            $id = bin2hex(random_bytes(5));
            $entity = (new Entidad())->setNombre('Test')->setSlug('retry-'.$id)
                ->setTemporadaActual(date('Y'))->setCodigoRegistro($id)->setEmailContacto($id.'@example.invalid');
            $user = (new Usuario())->setNombre('Test')->setApellidos('Retry')->setEntidad($entity)
                ->setEmail($id.'@example.invalid')->setPassword(bin2hex(random_bytes(32)))->setRoles(['ROLE_USER']);
            $sub = new Subscription($user, 1500);
            $sub->activate(new \DateTimeImmutable('yesterday'));
            for ($i = 0; $i < $sub->getMaxFailedAttempts(); ++$i) {
                $sub->recordFailedAttempt();
            }
            foreach ([$entity, $user, $sub] as $object) {
                $em->persist($object);
            }
            $logger = new NullLogger();
            $gateway = new RedsysService('000000000', '001', base64_encode(random_bytes(24)), '', '', $logger);
            $processor = new PaymentProcessor($gateway, $em, $container->get(PaymentRepository::class), $container->get('event_dispatcher'), $logger);
            foreach ([3, 7, null] as $attempt => $delay) {
                $sub->incrementRetryCount();
                $payment = new Payment($user, PaymentType::Subscription, PaymentMethod::RedsysToken, 1500);
                $payment->setSubscription($sub);
                $em->persist($payment);
                $em->flush();
                $data = [
                    'Ds_Order' => $payment->getRedsysOrder(), 'Ds_Amount' => '1500', 'Ds_Currency' => '978',
                    'Ds_MerchantCode' => '000000000', 'Ds_Terminal' => '1', 'Ds_TransactionType' => '0',
                    'Ds_Response' => '0190',
                ];
                self::assertTrue($processor->processNotification($data)['processed']);
                self::assertTrue($processor->processNotification($data)['alreadyProcessed']);
                self::assertTrue($payment->isFailed());
                self::assertSame($attempt + 1, $sub->getRetryCount());
                self::assertSame($delay === null, $sub->isDefinitivelyFailed());
                self::assertSame($delay === null ? null : (new \DateTimeImmutable("today +$delay days"))->format('Y-m-d'),
                    $sub->getNextRetryDate()?->format('Y-m-d'));
            }
        } finally {
            $em->getConnection()->rollBack();
        }
    }

    public function testDuplicateNotificationAndPartialRefund(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $em = $container->get('doctrine')->getManager();
        $em->beginTransaction();
        try {
            $id = bin2hex(random_bytes(5));
            $entity = (new Entidad())->setNombre('Test')->setSlug('test-'.$id)
                ->setTemporadaActual(date('Y'))->setCodigoRegistro($id)->setEmailContacto($id.'@example.invalid');
            $user = (new Usuario())->setNombre('Test')->setApellidos('Payment')->setEntidad($entity)
                ->setEmail($id.'@example.invalid')->setPassword(bin2hex(random_bytes(32)))->setRoles(['ROLE_USER']);
            $sub = new Subscription($user, 1500);
            $sub->activate(new \DateTimeImmutable('yesterday'));
            $payment = new Payment($user, PaymentType::Subscription, PaymentMethod::RedsysToken, 1500);
            $payment->setSubscription($sub);
            foreach ([$entity, $user, $sub, $payment] as $object) {
                $em->persist($object);
            }
            $em->flush();

            $repo = $container->get(PaymentRepository::class);
            self::assertTrue($repo->hasPendingForSubscription($sub));
            self::assertSame('skipped', $container->get(SubscriptionRenewalService::class)->renewOne($sub));
            $logger = new NullLogger();
            $url = 'https://example.invalid';
            $gateway = new RedsysService('000000000', '001', base64_encode(random_bytes(24)), $url, $url, $logger);
            $processor = new PaymentProcessor($gateway, $em, $repo, $container->get('event_dispatcher'), $logger);
            $data = [
                'Ds_Order' => $payment->getRedsysOrder(), 'Ds_Amount' => '1500', 'Ds_Currency' => '978',
                'Ds_MerchantCode' => '000000000', 'Ds_Terminal' => '1', 'Ds_TransactionType' => '0',
                'Ds_Response' => '0000', 'Ds_AuthorisationCode' => 'TEST',
            ];
            self::assertFalse($processor->processNotification(['Ds_Amount' => '1501'] + $data)['processed']);
            self::assertTrue($payment->isPending());
            self::assertTrue($processor->processNotification($data)['success']);
            self::assertTrue($processor->processNotification($data)['alreadyProcessed']);
            self::assertFalse($sub->isBillingDue());
            self::assertSame(1, $em->getRepository(ColaCorreo::class)->count(['usuario' => $user]));

            $transport = $this->createMock(RedsysTransport::class);
            $gateway = new RedsysService('000000000', '001', base64_encode(random_bytes(24)), $url, $url, $logger, $transport);
            $transport->expects(self::exactly(2))->method('post')->willReturnCallback(
                static function (string $url, string $body) use ($payment, $gateway): string {
                    $params = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
                    $request = json_decode(base64_decode($params['Ds_MerchantParameters']), true, flags: JSON_THROW_ON_ERROR);
                    if ($request['DS_MERCHANT_AMOUNT'] === '1000') {
                        throw new \RuntimeException('timeout');
                    }
                    $order = $payment->getRedsysOrder();
                    $payload = base64_encode(json_encode([
                        'Ds_Order' => $order, 'Ds_Amount' => '500', 'Ds_Currency' => '978',
                        'Ds_MerchantCode' => '000000000', 'Ds_Terminal' => '1',
                        'Ds_Response' => '0900', 'Ds_TransactionType' => '3',
                    ], JSON_THROW_ON_ERROR));
                    return json_encode([
                        'Ds_SignatureVersion' => 'HMAC_SHA256_V1',
                        'Ds_MerchantParameters' => $payload,
                        'Ds_Signature' => (new \ReflectionMethod($gateway, 'sign'))->invoke($gateway, $payload, $order),
                    ], JSON_THROW_ON_ERROR);
                }
            );
            $refunds = new RefundService($gateway, $em, $container->get('event_dispatcher'), $logger);
            $refunds->refund($payment, 500, $user->getId(), 0);
            self::assertSame(2, $em->getRepository(ColaCorreo::class)->count(['usuario' => $user]));
            $from = date('Y-m-d', strtotime('yesterday'));
            $to = date('Y-m-d', strtotime('tomorrow'));
            $summary = EconomicSummaryDTO::fromRaw($repo->getSummaryByPeriod($from, $to, $entity), $from, $to);
            self::assertSame(1000, $summary->totalCollectedCents);
            self::assertSame(500, $summary->totalRefundedCents);
            self::assertSame(1, $repo->findByFilters(['entidad' => $entity, 'status' => 'refunded'])[1]);
            try {
                $payment->markAsRefunded(1001, 'TEST', 'TEST', [], $user->getId());
                self::fail('Over-refund accepted');
            } catch (\LogicException) {
                self::assertSame(1000, $payment->getRefundableAmountCents());
            }
            try {
                $refunds->refund($payment, 1000, $user->getId(), 500);
                self::fail('Unknown result accepted');
            } catch (\RuntimeException) {
                $em->refresh($payment);
                self::assertSame(1000, $payment->getRefundPendingCents());
                self::assertFalse($payment->isRefundable());
                self::assertSame(500, $payment->getRefundedAmountCents());
            }
            $this->expectException(\InvalidArgumentException::class);
            $refunds->refund($payment, 1000, $user->getId(), 500);
        } finally {
            $em->rollback();
        }
    }
}
