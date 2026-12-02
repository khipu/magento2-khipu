<?php
declare(strict_types=1);

namespace Khipu\Payment\Test\Unit\Observer;

use Khipu\Payment\Model\PendingChargeDeleter;
use Khipu\Payment\Model\Refund\RefundException;
use Khipu\Payment\Model\Refund\Service;
use Khipu\Payment\Observer\DeleteChargeOnCancel;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Cancelar desde el panel
 * dejaba el cobro vivo en Khipu. Ahora se intenta borrar, con la misma regla
 * que el regreso sin pagar, y nunca se impide la cancelación.
 */
class DeleteChargeOnCancelTest extends TestCase
{
    private Service&MockObject $service;
    private LoggerInterface&MockObject $logger;
    private DeleteChargeOnCancel $observer;

    protected function setUp(): void
    {
        $this->service = $this->createMock(Service::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->observer = new DeleteChargeOnCancel(new PendingChargeDeleter($this->service, $this->logger), $this->logger);
    }

    private function orden(string $metodo = 'simplified', ?string $khipuPaymentId = 'cqnt0m9cj1io', bool $yaResuelto = false): Order&MockObject
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn($metodo);
        $payment->method('getAdditionalInformation')->willReturnCallback(
            static fn($key = null) => $key === 'khipu_payment_id' ? $khipuPaymentId : null
        );
        $order = $this->createMock(Order::class);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getIncrementId')->willReturn('000000107');
        $order->method('getData')->willReturnCallback(
            static fn($key = '') => $key === PendingChargeDeleter::RESOLVED_FLAG ? $yaResuelto : null
        );

        return $order;
    }

    private function cancelar(Order $order): void
    {
        $this->observer->execute(new Observer(['event' => new Event(['order' => $order])]));
    }

    private function cobro(string $status): \stdClass
    {
        return (object) ['payment_id' => 'cqnt0m9cj1io', 'status' => $status, 'expires_date' => '2099-01-01T00:00:00Z'];
    }

    public function testCobroPendienteSeBorraSinNota(): void
    {
        $order = $this->orden();
        $this->service->method('getPayment')->willReturn($this->cobro('pending'));
        $this->service->expects($this->once())->method('deletePayment')->with('cqnt0m9cj1io');
        $order->expects($this->never())->method('addCommentToStatusHistory');

        $this->cancelar($order);
    }

    /** @dataProvider estadosPagados */
    public function testCobroPagadoNoSeBorraYDejaNota(string $status): void
    {
        $order = $this->orden();
        $this->service->method('getPayment')->willReturn($this->cobro($status));
        $this->service->expects($this->never())->method('deletePayment');
        $order->expects($this->once())->method('addCommentToStatusHistory')->with($this->callback(
            static fn($nota) => (string) $nota === 'Khipu: el cobro cqnt0m9cj1io de este pedido ya está pagado o en verificación '
                . 'en Khipu, así que no se borró. Si Khipu confirma el pago, quedará una nota en este pedido; el pedido no se facturará.'
        ));

        $this->cancelar($order);
    }

    public static function estadosPagados(): array
    {
        return ['pagado' => ['done'], 'en verificación' => ['verifying']];
    }

    /** @dataProvider estadosYaMuertos */
    public function testCobroBorradoOVencidoNoSePideBorrar(string $status): void
    {
        $order = $this->orden();
        $this->service->method('getPayment')->willReturn($this->cobro($status));
        $this->service->expects($this->never())->method('deletePayment');
        $order->expects($this->never())->method('addCommentToStatusHistory');

        $this->cancelar($order);
    }

    public static function estadosYaMuertos(): array
    {
        return ['borrado' => ['deleted'], 'vencido' => ['expired']];
    }

    /** @dataProvider codigosDesconocidos */
    public function testSiNoSeSabeElEstadoNoSeBorraYDejaNota(int $codigo): void
    {
        $order = $this->orden();
        $this->service->method('getPayment')->willThrowException(new RefundException('x', $codigo));
        $this->service->expects($this->never())->method('deletePayment');
        $order->expects($this->once())->method('addCommentToStatusHistory')
            ->with($this->callback(static fn($nota) => str_contains((string) $nota, 'no se pudo borrar el cobro cqnt0m9cj1io')));

        $this->cancelar($order);
    }

    public static function codigosDesconocidos(): array
    {
        return ['403' => [403], '404' => [404], '503' => [503], 'sin respuesta' => [0]];
    }

    public function testSiKhipuNoBorraDejaNota(): void
    {
        $order = $this->orden();
        $this->service->method('getPayment')->willReturn($this->cobro('pending'));
        $this->service->method('deletePayment')->willThrowException(new RefundException('x', 400));
        $order->expects($this->once())->method('addCommentToStatusHistory')
            ->with($this->callback(static fn($nota) => str_contains((string) $nota, 'no se pudo borrar')));

        $this->cancelar($order);
    }

    public function testCobroDeOtraCuentaSueltaLaReferencia(): void
    {
        $order = $this->orden();
        $this->service->method('getPayment')->willThrowException(new RefundException('x', 400));
        $this->service->expects($this->never())->method('deletePayment');
        $order->getPayment()->expects($this->once())->method('unsAdditionalInformation')->with('khipu_payment_id');
        $order->expects($this->once())->method('addCommentToStatusHistory')
            ->with($this->callback(static fn($nota) => str_contains((string) $nota, 'no reconoce el cobro')));

        $this->cancelar($order);
    }

    /** El regreso sin pagar ya resolvió el cobro antes de cancelar: no se consulta otra vez. */
    public function testCobroYaResueltoNoSeConsulta(): void
    {
        $this->service->expects($this->never())->method('getPayment');

        $this->cancelar($this->orden('simplified', 'cqnt0m9cj1io', true));
    }

    public function testOtroMedioNoLlamaAKhipu(): void
    {
        $this->service->expects($this->never())->method('getPayment');

        $this->cancelar($this->orden('checkmo', 'cqnt0m9cj1io'));
    }

    public function testSinCobroGuardadoNoLlamaAKhipu(): void
    {
        $this->service->expects($this->never())->method('getPayment');

        $this->cancelar($this->orden('simplified', null));
    }

    /** Un error inesperado no impide cancelar: no se propaga y queda la nota. */
    public function testErrorInesperadoNoImpideCancelar(): void
    {
        $deleter = $this->createMock(PendingChargeDeleter::class);
        $deleter->method('delete')->willThrowException(new \RuntimeException('boom'));
        $observer = new DeleteChargeOnCancel($deleter, $this->logger);
        $order = $this->orden();
        $order->expects($this->once())->method('addCommentToStatusHistory');
        $this->logger->expects($this->once())->method('error');

        $observer->execute(new Observer(['event' => new Event(['order' => $order])]));
    }
}
