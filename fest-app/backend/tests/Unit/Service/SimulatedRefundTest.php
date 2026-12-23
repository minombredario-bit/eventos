<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Entity\Payment;
use App\Entity\Usuario;
use App\Enum\PaymentMethod;
use App\Enum\PaymentType;
use App\Service\Payment\RedsysService;
use App\Service\Payment\RedsysTransport;
use App\Service\Payment\RefundService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final class SimulatedRefundTest extends TestCase
{
    private function service(string $environment): RefundService
    {
        $transport = $this->createMock(RedsysTransport::class);
        $transport->expects(self::never())->method('post');
        $logger = new NullLogger();
        $gateway = new RedsysService('', '', '', '', '', $logger, $transport);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('wrapInTransaction')->willReturnCallback(static fn (callable $work) => $work());
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects(self::never())->method('dispatch');

        return new RefundService($gateway, $em, $dispatcher, $logger, $environment);
    }

    private function payment(): Payment
    {
        $payment = new Payment(new Usuario(), PaymentType::ActivityPayment, PaymentMethod::RedsysRedirect, 3000);
        (new \ReflectionProperty($payment, 'redsysOrder'))->setValue($payment, 'SIMU00000001');
        $payment->markAsPaid('SIMDEV');

        return $payment;
    }

    public function testPartialThenRemainingBalance(): void
    {
        $service = $this->service('dev');
        $payment = $this->payment();
        $admin = (string) $payment->getUsuario()->getId();
        $service->refund($payment, 750, $admin, 0);
        self::assertSame(2250, $payment->getRefundableAmountCents());
        self::assertTrue($payment->isRefundable());
        $service->refund($payment, 2250, $admin, 750);
        self::assertFalse($payment->isRefundable());
        self::assertNull($payment->getRefundPendingCents());
        self::assertTrue($payment->getRefundRedsysResponse()['simulated']);
    }

    public function testProductionRejectsSimulatedOrders(): void
    {
        $payment = $this->payment();
        $this->expectException(\InvalidArgumentException::class);
        $this->service('prod')->refund($payment, 3000, (string) $payment->getUsuario()->getId(), 0);
    }
}
