<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ColaCorreo;
use App\Entity\Entidad;
use App\Entity\Inscripcion;
use App\Entity\Payment;
use App\Entity\Subscription;
use App\Entity\Usuario;
use App\Enum\PaymentMethod;
use App\Enum\PaymentStatus;
use App\Enum\PaymentType;
use App\Enum\SubscriptionStatus;
use App\Service\Payment\RedsysService;
use App\Service\Payment\RedsysTransport;
use App\Service\Payment\RefundService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final class PaymentRefundAuthorizationTest extends WebTestCase
{
    #[RunInSeparateProcess]
    public function testRefundAuthorizationAcrossEntities(): void
    {
        $privateKeyFile = tempnam(sys_get_temp_dir(), 'festapp-test-private-');
        $publicKeyFile = tempnam(sys_get_temp_dir(), 'festapp-test-public-');
        $errorLog = tempnam(sys_get_temp_dir(), 'festapp-test-log-');
        self::assertIsString($privateKeyFile);
        self::assertIsString($publicKeyFile);
        self::assertIsString($errorLog);

        try {
            ini_set('error_log', $errorLog);
            $key = openssl_pkey_new(['private_key_bits' => 2048]);
            self::assertNotFalse($key);
            self::assertTrue(openssl_pkey_export($key, $privateKey));
            $details = openssl_pkey_get_details($key);
            self::assertIsArray($details);
            self::assertNotFalse(file_put_contents($privateKeyFile, $privateKey));
            self::assertNotFalse(file_put_contents($publicKeyFile, $details['key']));

            foreach ([
                'APP_ENV' => 'test',
                'APP_DEBUG' => '0',
                'APP_SECRET' => 'isolated-test-only',
                'DATABASE_URL' => 'sqlite:///:memory:',
                'JWT_SECRET_KEY' => $privateKeyFile,
                'JWT_PUBLIC_KEY' => $publicKeyFile,
                'JWT_PASSPHRASE' => '',
                'MAILER_DSN' => 'null://null',
                'MAILER_FROM' => 'test@example.invalid',
                'DEFAULT_URI' => 'https://example.invalid',
                'PUBLIC_ASSET_URI' => 'https://example.invalid',
                'WEB_PUSH_PUBLIC_KEY' => 'test',
                'WEB_PUSH_PRIVATE_KEY' => 'test',
                'WEB_PUSH_SUBJECT' => 'mailto:test@example.invalid',
                'REDSYS_MERCHANT_CODE' => 'test',
                'REDSYS_MERCHANT_TERMINAL' => '1',
                'REDSYS_SECRET_KEY' => 'test',
                'REDSYS_ENDPOINT_URL' => 'https://invalid.example',
                'REDSYS_REST_URL' => 'https://invalid.example',
                'REDSYS_CURRENCY' => '978',
            ] as $name => $value) {
                putenv($name . '=' . $value);
                $_ENV[$name] = $_SERVER[$name] = $value;
            }

            $client = self::createClient(['environment' => 'test', 'debug' => false]);
            $client->disableReboot();
            $container = self::getContainer();
            $em = $container->get(EntityManagerInterface::class);
            self::assertSame('pdo_sqlite', $em->getConnection()->getParams()['driver']);
            self::assertTrue($em->getConnection()->getParams()['memory'] ?? false);

            $metadata = array_map(
                $em->getClassMetadata(...),
                [Entidad::class, Usuario::class, Payment::class, Subscription::class, Inscripcion::class, ColaCorreo::class],
            );
            $em->getConnection()->executeStatement('PRAGMA foreign_keys = OFF');
            $em->getConfiguration()->setUseSchemaEditorApi(true);
            (new SchemaTool($em))->createSchema($metadata);

            $transport = $this->createMock(RedsysTransport::class);
            $transport->expects(self::never())->method('post');
            $logger = new NullLogger();
            $gateway = new RedsysService('', '', '', '', '', $logger, $transport);
            $container->set(RefundService::class, new RefundService(
                $gateway,
                $em,
                $container->get(EventDispatcherInterface::class),
                $logger,
                'dev',
            ));

            $a = $this->entity('a');
            $b = $this->entity('b');
            $adminA = $this->user($a, 'admin-a', 'ROLE_ADMIN_ENTIDAD');
            $adminB = $this->user($b, 'admin-b', 'ROLE_ADMIN_ENTIDAD');
            $accountant = $this->user($a, 'accountant', 'ROLE_CONTABLE');
            $ordinary = $this->user($b, 'ordinary', 'ROLE_USER');
            $superadmin = $this->user($a, 'superadmin', 'ROLE_SUPERADMIN');
            $paymentA = $this->payment($adminA, 'SIMU00000001');
            $paymentB = $this->payment($adminB, 'SIMU00000002');
            $paymentSuper = $this->payment($adminB, 'SIMU00000003');
            $subscriptionA = new Subscription($adminA, 1500);
            $subscriptionB = new Subscription($adminB, 1500);
            $subscriptionA->activate(new \DateTimeImmutable('2027-01-01'));
            $subscriptionB->activate(new \DateTimeImmutable('2027-01-01'));

            foreach ([$a, $b, $adminA, $adminB, $accountant, $ordinary, $superadmin, $paymentA, $paymentB, $paymentSuper, $subscriptionA, $subscriptionB] as $entity) {
                $em->persist($entity);
            }
            $em->flush();

            $tokens = $container->get(JWTTokenManagerInterface::class);
            $tokenA = $tokens->create($adminA);
            $tokenB = $tokens->create($adminB);
            $tokenAccountant = $tokens->create($accountant);
            $tokenOrdinary = $tokens->create($ordinary);
            $tokenSuper = $tokens->create($superadmin);
            $idA = (string) $paymentA->getId();
            $idB = (string) $paymentB->getId();
            $idSuper = (string) $paymentSuper->getId();
            $subscriptionIdA = (string) $subscriptionA->getId();
            $subscriptionIdB = (string) $subscriptionB->getId();
            $ownerA = (string) $adminA->getId();
            $ownerB = (string) $adminB->getId();
            $accountantId = (string) $accountant->getId();
            $em->clear();

            $request = static function (string $method, string $url, string $token, ?array $body = null) use ($client): int {
                $client->request($method, $url, server: [
                    'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
                    'CONTENT_TYPE' => 'application/json',
                ], content: $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR));
                return $client->getResponse()->getStatusCode();
            };
            $body = ['amountCents' => 500, 'expectedRefundedCents' => 0];

            self::assertSame(200, $request('GET', '/api/admin/payments/' . $idA, $tokenA));
            self::assertSame(404, $request('GET', '/api/admin/payments/' . $idB, $tokenA));
            self::assertSame(200, $request('GET', '/api/admin/payments', $tokenA));
            $list = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(1, $list['hydra:totalItems']);
            self::assertSame($idA, $list['hydra:member'][0]['id']);
            self::assertSame(200, $request('GET', '/api/admin/payments?user=' . $ownerB, $tokenA));
            $list = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(0, $list['hydra:totalItems']);
            self::assertSame([], $list['hydra:member']);

            self::assertSame(404, $request('POST', '/api/admin/payments/' . $idB . '/refund', $tokenA, $body));
            self::assertSame(404, $request('POST', '/api/admin/payments/' . $idB . '/refund', $tokenAccountant, $body));
            self::assertSame(403, $request('POST', '/api/admin/payments/' . $idB . '/refund', $tokenOrdinary, $body));
            $em->clear();
            foreach ([$idA, $idB] as $id) {
                $payment = $em->find(Payment::class, $id);
                self::assertSame(PaymentStatus::Paid, $payment->getStatus());
                self::assertNull($payment->getRefundedAmountCents());
                self::assertNull($payment->getRefundPendingCents());
                self::assertSame(3000, $payment->getAmountCents());
                self::assertNull($payment->getSubscription());
                self::assertNull($payment->getInscripcion());
            }
            self::assertSame($ownerB, (string) $em->find(Payment::class, $idB)->getUsuario()->getId());

            self::assertSame(200, $request('POST', '/api/admin/payments/' . $idA . '/refund', $tokenAccountant, $body));
            self::assertSame(200, $request('POST', '/api/admin/payments/' . $idB . '/refund', $tokenB, $body + ['usuario' => '/api/usuarios/' . $ownerA]));
            self::assertSame(200, $request('POST', '/api/admin/payments/' . $idSuper . '/refund', $tokenSuper, $body));
            $em->clear();
            $payment = $em->find(Payment::class, $idA);
            self::assertSame(PaymentStatus::Refunded, $payment->getStatus());
            self::assertSame(500, $payment->getRefundedAmountCents());
            self::assertSame($accountantId, $payment->getRefundedByUserId());
            self::assertSame($ownerA, (string) $payment->getUsuario()->getId());
            foreach ([$idB, $idSuper] as $id) {
                $payment = $em->find(Payment::class, $id);
                self::assertSame(PaymentStatus::Refunded, $payment->getStatus());
                self::assertSame(500, $payment->getRefundedAmountCents());
                self::assertNull($payment->getRefundPendingCents());
                self::assertSame($ownerB, (string) $payment->getUsuario()->getId());
            }

            $cancelUrl = '/api/admin/payments/subscription/';
            self::assertSame(404, $request('POST', $cancelUrl . $subscriptionIdB . '/cancel', $tokenAccountant, ['reason' => 'admin']));
            self::assertSame(403, $request('POST', $cancelUrl . $subscriptionIdA . '/cancel', $tokenOrdinary, ['reason' => 'admin']));
            $em->clear();
            foreach ([$subscriptionIdA, $subscriptionIdB] as $id) {
                self::assertSame(SubscriptionStatus::Active, $em->find(Subscription::class, $id)->getStatus());
            }
            self::assertSame(0, $em->getRepository(ColaCorreo::class)->count([]));

            self::assertSame(200, $request('POST', $cancelUrl . $subscriptionIdA . '/cancel', $tokenAccountant, ['reason' => 'admin']));
            self::assertSame(200, $request('POST', $cancelUrl . $subscriptionIdB . '/cancel', $tokenB, ['reason' => 'admin']));
            $em->clear();
            self::assertSame(SubscriptionStatus::Cancelled, $em->find(Subscription::class, $subscriptionIdA)->getStatus());
            self::assertSame($ownerA, (string) $em->find(Subscription::class, $subscriptionIdA)->getUsuario()->getId());
            self::assertSame(SubscriptionStatus::Cancelled, $em->find(Subscription::class, $subscriptionIdB)->getStatus());
            self::assertSame($ownerB, (string) $em->find(Subscription::class, $subscriptionIdB)->getUsuario()->getId());
            self::assertSame(2, $em->getRepository(ColaCorreo::class)->count([]));
        } finally {
            self::ensureKernelShutdown();
            unlink($privateKeyFile);
            unlink($publicKeyFile);
            unlink($errorLog);
        }
    }

    private function entity(string $suffix): Entidad
    {
        return (new Entidad())
            ->setNombre('Entidad ' . $suffix)
            ->setSlug('test-' . $suffix)
            ->setEmailContacto($suffix . '@example.invalid')
            ->setCodigoRegistro('test-' . $suffix)
            ->setTemporadaActual('2026');
    }

    private function user(Entidad $entity, string $name, string $role): Usuario
    {
        return (new Usuario())
            ->setEntidad($entity)
            ->setNombre($name)
            ->setApellidos('Test')
            ->setEmail($name . '@example.invalid')
            ->setPassword('not-used')
            ->setRoles([$role]);
    }

    private function payment(Usuario $user, string $order): Payment
    {
        $payment = new Payment($user, PaymentType::ActivityPayment, PaymentMethod::RedsysRedirect, 3000);
        (new \ReflectionProperty($payment, 'redsysOrder'))->setValue($payment, $order);
        $payment->markAsPaid('SIMDEV');

        return $payment;
    }
}
