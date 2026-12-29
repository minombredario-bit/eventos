<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ColaCorreo;
use App\Entity\Entidad;
use App\Entity\PushSubscription;
use App\Entity\ReservaCasal;
use App\Entity\Usuario;
use App\Enum\EstadoReservaCasal;
use App\Service\PushNotificationSenderInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ReservaCasalWorkflowTest extends WebTestCase
{
    #[RunInSeparateProcess]
    public function testRequestApprovalRejectionAndNotifications(): void
    {
        $privateKeyFile = tempnam(sys_get_temp_dir(), 'festapp-casal-private-');
        $publicKeyFile = tempnam(sys_get_temp_dir(), 'festapp-casal-public-');
        $errorLog = tempnam(sys_get_temp_dir(), 'festapp-casal-log-');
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
                'APP_SECRET' => 'isolated-casal-test-only',
                'DATABASE_URL' => 'sqlite:///:memory:',
                'JWT_SECRET_KEY' => $privateKeyFile,
                'JWT_PUBLIC_KEY' => $publicKeyFile,
                'JWT_PASSPHRASE' => '',
                'MAILER_DSN' => 'null://null',
                'MAILER_FROM' => 'test@example.invalid',
                'DEFAULT_URI' => 'https://festapp.example.invalid',
                'PUBLIC_ASSET_URI' => 'https://festapp.example.invalid',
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
                [Entidad::class, Usuario::class, ReservaCasal::class, ColaCorreo::class, PushSubscription::class],
            );
            $em->getConnection()->executeStatement('PRAGMA foreign_keys = OFF');
            $em->getConfiguration()->setUseSchemaEditorApi(true);
            (new SchemaTool($em))->createSchema($metadata);

            $entidadA = $this->entity('a');
            $entidadB = $this->entity('b');
            $solicitante = $this->user($entidadA, 'solicitante', 'ROLE_USER');
            $usuarioA = $this->user($entidadA, 'usuario-a', 'ROLE_USER');
            $adminA = $this->user($entidadA, 'admin-a', 'ROLE_ADMIN_ENTIDAD');
            $adminB = $this->user($entidadB, 'admin-b', 'ROLE_ADMIN_ENTIDAD');
            $usuarioB = $this->user($entidadB, 'usuario-b', 'ROLE_USER');
            $pushSolicitante = $this->pushSubscription($solicitante, $entidadA);
            $pushAdminA = $this->pushSubscription($adminA, $entidadA);
            $pushAdminB = $this->pushSubscription($adminB, $entidadB);
            $pushUsuarioB = $this->pushSubscription($usuarioB, $entidadB);
            foreach ([$entidadA, $entidadB, $solicitante, $usuarioA, $adminA, $adminB, $usuarioB, $pushSolicitante, $pushAdminA, $pushAdminB, $pushUsuarioB] as $entity) {
                $em->persist($entity);
            }
            $em->flush();

            $pushCalls = [];
            $pushSender = $this->createMock(PushNotificationSenderInterface::class);
            $pushSender->expects(self::exactly(4))->method('sendToMany')
                ->willReturnCallback(static function (array $subscriptions, string $title, string $body, string $url) use (&$pushCalls): void {
                    $pushCalls[] = [
                        'userIds' => array_map(static fn (PushSubscription $subscription): ?string => $subscription->getUsuarioId(), $subscriptions),
                        'title' => $title,
                        'body' => $body,
                        'url' => $url,
                    ];
                });
            $container->set(PushNotificationSenderInterface::class, $pushSender);

            $tokens = $container->get(JWTTokenManagerInterface::class);
            $tokenSolicitante = $tokens->create($solicitante);
            $tokenUsuarioA = $tokens->create($usuarioA);
            $tokenAdminA = $tokens->create($adminA);
            $tokenAdminB = $tokens->create($adminB);
            $tokenUsuarioB = $tokens->create($usuarioB);
            $solicitanteId = (string) $solicitante->getId();
            $adminAId = (string) $adminA->getId();
            $adminBId = (string) $adminB->getId();
            $em->clear();

            $request = static function (string $method, string $url, string $token, ?array $body = null) use ($client): int {
                $client->request($method, $url, server: [
                    'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
                    'CONTENT_TYPE' => 'application/json',
                ], content: $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR));

                return $client->getResponse()->getStatusCode();
            };
            $payload = ['fecha' => '2099-06-15', 'inicio' => '10:00', 'fin' => '12:00'];

            self::assertSame(201, $request('POST', '/api/reservas_casal', $tokenSolicitante, $payload));
            $reservas = $em->getRepository(ReservaCasal::class)->findBy(['solicitante' => $solicitante]);
            self::assertCount(1, $reservas);
            $reserva = $reservas[0];
            self::assertSame(EstadoReservaCasal::Pendiente, $reserva->estado);

            $correos = $em->getRepository(ColaCorreo::class)->findAll();
            self::assertCount(1, $correos);
            self::assertSame($adminA->getEmail(), $correos[0]->getDestinatario());
            self::assertSame($adminAId, (string) $correos[0]->getUsuario()->getId());
            self::assertSame('nueva', $correos[0]->getContexto()['accion']);
            self::assertSame('admin-a', $correos[0]->getContexto()['nombre']);
            self::assertSame([[(string) $adminA->getId()]], array_column($pushCalls, 'userIds'));
            self::assertSame('Nueva solicitud del casal', $pushCalls[0]['title']);
            self::assertStringContainsString('10:00–12:00', $pushCalls[0]['body']);
            self::assertSame('/eventos/casal', $pushCalls[0]['url']);

            self::assertSame(404, $request('POST', '/api/reservas_casal/' . $reserva->id . '/aprobar', $tokenAdminB));
            self::assertSame(403, $request('POST', '/api/reservas_casal/' . $reserva->id . '/aprobar', $tokenUsuarioA));
            self::assertSame(1, $em->getRepository(ColaCorreo::class)->count([]));
            self::assertSame(EstadoReservaCasal::Pendiente, $em->find(ReservaCasal::class, $reserva->id)->estado);
            self::assertCount(1, $pushCalls);

            self::assertSame(200, $request('GET', '/api/reservas_casal?vista=solicitudes', $tokenAdminA));
            $adminList = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertTrue($adminList['admin']);
            self::assertSame($solicitanteId, (string) $em->find(Usuario::class, $solicitanteId)->getId());
            self::assertSame('solicitante Test', $adminList['items'][0]['solicitante']);

            self::assertSame(204, $request('POST', '/api/reservas_casal/' . $reserva->id . '/aprobar', $tokenAdminA));
            $em->clear();
            self::assertSame(EstadoReservaCasal::Aprobada, $em->find(ReservaCasal::class, $reserva->id)->estado);
            $correos = $em->getRepository(ColaCorreo::class)->findAll();
            self::assertCount(2, $correos);
            self::assertSame($solicitante->getEmail(), $correos[1]->getDestinatario());
            self::assertSame($solicitanteId, (string) $correos[1]->getUsuario()->getId());
            self::assertSame('aprobada', $correos[1]->getContexto()['accion']);
            self::assertSame([$solicitanteId], $pushCalls[1]['userIds']);
            self::assertSame('Solicitud del casal aprobada', $pushCalls[1]['title']);

            $payload['inicio'] = '12:00';
            $payload['fin'] = '13:00';
            self::assertSame(201, $request('POST', '/api/reservas_casal', $tokenSolicitante, $payload));
            $reservas = $em->getRepository(ReservaCasal::class)->findBy(['solicitante' => $solicitante], ['inicio' => 'ASC']);
            self::assertCount(2, $reservas);
            $segunda = $reservas[1];
            self::assertSame(EstadoReservaCasal::Pendiente, $segunda->estado);
            self::assertSame(3, $em->getRepository(ColaCorreo::class)->count([]));
            self::assertSame([(string) $adminA->getId()], $pushCalls[2]['userIds']);

            self::assertSame(204, $request('POST', '/api/reservas_casal/' . $segunda->id . '/rechazar', $tokenAdminA));
            $em->clear();
            self::assertSame(EstadoReservaCasal::Rechazada, $em->find(ReservaCasal::class, $segunda->id)->estado);
            $correos = $em->getRepository(ColaCorreo::class)->findAll();
            self::assertCount(4, $correos);
            self::assertSame($solicitante->getEmail(), $correos[3]->getDestinatario());
            self::assertSame('rechazada', $correos[3]->getContexto()['accion']);
            self::assertSame([$solicitanteId], $pushCalls[3]['userIds']);
            self::assertSame('Solicitud del casal rechazada', $pushCalls[3]['title']);
            self::assertSame($adminBId, (string) $em->find(Usuario::class, $adminBId)->getId());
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
            ->setSlug('casal-test-' . $suffix)
            ->setEmailContacto($suffix . '@example.invalid')
            ->setCodigoRegistro('casal-' . $suffix)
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

    private function pushSubscription(Usuario $user, Entidad $entity): PushSubscription
    {
        return (new PushSubscription())
            ->setEndpoint('https://push.example.invalid/' . $user->getId())
            ->setP256dh('public-key')
            ->setAuth('auth-token')
            ->setUsuarioId((string) $user->getId())
            ->setEntidadId((string) $entity->getId());
    }
}
