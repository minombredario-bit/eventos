<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Controller\Payment\PaymentCallbackController;
use App\Entity\{ActividadEvento, ColaCorreo, Entidad, Evento, Inscripcion, InscripcionLinea, Payment, Usuario};
use App\Enum\{CompatibilidadPersonaActividadEnum, EstadoEventoEnum, FranjaComidaEnum, PaymentMethod, PaymentStatus, PaymentType};
use App\Service\Payment\{PaymentProcessor, RedsysService};
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;

final class PaymentCallbackTest extends KernelTestCase
{
    public static function responses(): iterable
    {
        yield 'confirmed' => ['0000', PaymentStatus::Paid, 'Pago confirmado'];
        yield 'declined' => ['0190', PaymentStatus::Failed, 'Pago rechazado'];
    }

    #[DataProvider('responses')]
    public function testSignedNotificationIsAppliedOnlyOnce(string $code, PaymentStatus $expected, string $subject): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $em = $container->get('doctrine')->getManager();
        $em->beginTransaction();
        try {
            $id = bin2hex(random_bytes(5));
            $email = $id.'@example.test';
            $entity = (new Entidad())->setNombre($id)->setSlug($id)->setTemporadaActual('2026')
                ->setCodigoRegistro($id)->setEmailContacto($email);
            $user = (new Usuario())->setNombre('Test')->setApellidos('Payment')->setEntidad($entity)
                ->setEmail($email)->setPassword(password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT));
            // Usuario genera el nombre completo del snapshot al persistir.
            $em->persist($entity);
            $em->persist($user);
            $em->flush();
            $event = (new Evento())->setTitulo($id)->setSlug($id)->setEntidad($entity)
                ->setFechaEvento(new \DateTimeImmutable('+3 days'))->setEstado(EstadoEventoEnum::PUBLICADO);
            $activity = (new ActividadEvento())->setEvento($event)->setNombre('Test')
                ->setFranjaComida(FranjaComidaEnum::cases()[0])
                ->setCompatibilidadPersona(CompatibilidadPersonaActividadEnum::cases()[0])->setPrecioBase(12.34);
            $registration = (new Inscripcion())->setEntidad($entity)->setEvento($event)->setUsuario($user)
                ->setCodigo($id)->setImporteTotal(12.34)->setEstadoPago(PaymentStatus::Pending);
            $line = (new InscripcionLinea())->setUsuario($user)->setActividad($activity)->setPrecioUnitario(12.34);
            $registration->addLinea($line);
            $line->crearSnapshot();
            $payment = new Payment($user, PaymentType::ActivityPayment, PaymentMethod::RedsysRedirect, 1234);
            $payment->setInscripcion($registration);
            foreach ([$event, $activity, $registration, $line, $payment] as $object) {
                $em->persist($object);
            }
            $em->flush();

            $logger = new NullLogger();
            $redsys = new RedsysService('111111111', '1', base64_encode(random_bytes(24)), '', '', $logger);
            $repository = $container->get(\App\Repository\PaymentRepository::class);
            $processor = new PaymentProcessor($redsys, $em, $repository, $container->get('event_dispatcher'), $logger);
            $controller = new PaymentCallbackController($redsys, $processor, $repository, $logger, '');
            $order = $payment->getRedsysOrder();
            $notify = static function (int $amount, bool $valid = true) use ($order, $code, $redsys, $controller): int {
                $payload = base64_encode(json_encode([
                    'Ds_Order' => $order, 'Ds_Amount' => $amount, 'Ds_Currency' => '978',
                    'Ds_MerchantCode' => '111111111', 'Ds_Terminal' => '1', 'Ds_TransactionType' => '0',
                    'Ds_Response' => $code, 'Ds_AuthorisationCode' => '001122',
                ], JSON_THROW_ON_ERROR));
                $signature = (new \ReflectionMethod($redsys, 'sign'))->invoke($redsys, $payload, $order);
                return $controller->notification(Request::create('/api/payment/notification', 'POST', [
                    'Ds_MerchantParameters' => $payload, 'Ds_SignatureVersion' => 'HMAC_SHA256_V1',
                    'Ds_Signature' => $valid ? $signature : '',
                ]))->getStatusCode();
            };

            self::assertSame(400, $notify(1234, false));
            self::assertSame(400, $notify(1235));
            self::assertTrue($payment->isPending());
            self::assertSame(200, $notify(1234));
            self::assertSame(200, $notify(1234));
            $em->refresh($payment);
            $em->refresh($registration);
            self::assertSame($expected, $payment->getStatus());
            self::assertSame(1, $payment->getAttempts());
            self::assertSame($expected === PaymentStatus::Paid ? 0 : 1234, $registration->importePendienteCents());
            $queue = $em->getRepository(ColaCorreo::class);
            self::assertSame(1, $queue->count(['usuario' => $user]));
            self::assertSame(1, $queue->count(['usuario' => $user, 'asunto' => $subject]));
        } finally {
            $em->getConnection()->rollBack();
        }
    }
}
