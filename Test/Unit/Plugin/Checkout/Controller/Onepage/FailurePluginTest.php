<?php
declare(strict_types=1);

namespace Khipu\Payment\Test\Unit\Plugin\Checkout\Controller\Onepage;

use Khipu\Payment\Model\Refund\RefundException;
use Khipu\Payment\Model\Refund\Service;
use Khipu\Payment\Plugin\Checkout\Controller\Onepage\FailurePlugin;
use Magento\Checkout\Controller\Onepage\Failure;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\UrlInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteFactory;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class FailurePluginTest extends TestCase
{
    private CheckoutSession&MockObject $session;
    private QuoteFactory&MockObject $quoteFactory;
    private Quote&MockObject $quote;
    private Redirect&MockObject $redirect;
    private Service&MockObject $service;
    private LoggerInterface&MockObject $logger;
    private ManagerInterface&MockObject $messages;
    private FailurePlugin $plugin;

    protected function setUp(): void
    {
        $this->session = $this->createMock(CheckoutSession::class);

        $this->quote = $this->createMock(Quote::class);
        $this->quote->method('loadByIdWithoutStore')->willReturnSelf();
        $this->quote->method('getId')->willReturn(7);
        $this->quote->method('setIsActive')->willReturnSelf();
        $this->quote->method('setReservedOrderId')->willReturnSelf();

        $this->quoteFactory = $this->getMockBuilder(QuoteFactory::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['create'])
            ->getMock();
        $this->quoteFactory->method('create')->willReturn($this->quote);

        $this->redirect = $this->createMock(Redirect::class);
        $this->redirect->method('setPath')->willReturnSelf();
        $redirectFactory = $this->createMock(RedirectFactory::class);
        $redirectFactory->method('create')->willReturn($this->redirect);

        $this->service = $this->createMock(Service::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->messages = $this->createMock(ManagerInterface::class);

        $this->plugin = new FailurePlugin(
            $this->session,
            $this->quoteFactory,
            $this->createMock(UrlInterface::class),
            $redirectFactory,
            $this->service,
            $this->logger,
            $this->messages
        );
    }

    private function orden(string $status, string $metodo, ?string $khipuPaymentId): Order&MockObject
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn($metodo);
        $payment->method('getAdditionalInformation')->willReturnCallback(
            static fn($key = null) => $key === 'khipu_payment_id' ? $khipuPaymentId : null
        );

        $order = $this->createMock(Order::class);
        $order->method('getStatus')->willReturn($status);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getQuoteId')->willReturn(7);
        $order->method('getIncrementId')->willReturn('000000050');
        $order->method('cancel')->willReturnSelf();

        $this->session->method('getLastRealOrder')->willReturn($order);

        return $order;
    }

    private function ejecutar()
    {
        return $this->plugin->aroundExecute(
            $this->createMock(Failure::class),
            static fn() => 'proceed'
        );
    }

    /** Cobro tal como lo devuelve GET /v3/payments/{id}. */
    private function cobroEnKhipu(string $status, string $expira = '2099-01-01T00:00:00Z'): \stdClass
    {
        return (object) ['payment_id' => 'cqnt0m9cj1io', 'status' => $status, 'expires_date' => $expira];
    }

    public function testCobroBorradoCancelaYRestauraElCarro(): void
    {
        $order = $this->orden('pending', 'simplified', 'cqnt0m9cj1io');
        $this->service->expects($this->once())->method('getPayment')->with('cqnt0m9cj1io')
            ->willReturn($this->cobroEnKhipu('pending'));
        $this->service->expects($this->once())->method('deletePayment')->with('cqnt0m9cj1io');
        $order->expects($this->once())->method('cancel');
        $this->quote->expects($this->once())->method('save');
        $this->redirect->expects($this->once())->method('setPath')->with('checkout/cart');
        // El comprador vuelve al carro sabiendo qué pasó (cerró el modal o abandonó en Khipu).
        $this->messages->expects($this->once())->method('addNoticeMessage')->with($this->callback(
            static fn($mensaje) => (string) $mensaje
                === 'El pago con Khipu no se completó y tu pedido fue cancelado. Puedes intentar de nuevo.'
        ));
        $this->messages->expects($this->never())->method('addWarningMessage');

        $this->assertSame($this->redirect, $this->ejecutar());
    }

    /**
     * Un 404 al borrar no confirma nada (Khipu responde 400 para un cobro
     * inexistente): el pedido no se cancela.
     */
    public function testUn404AlBorrarNoCancela(): void
    {
        $order = $this->orden('pending', 'simplified', 'cqnt0m9cj1io');
        $this->service->method('getPayment')->willReturn($this->cobroEnKhipu('pending'));
        $this->service->method('deletePayment')
            ->willThrowException(new RefundException('Not found', 404));
        $order->expects($this->never())->method('cancel');
        $this->quoteFactory->expects($this->never())->method('create');
        $this->logger->expects($this->once())->method('error');
        $this->messages->expects($this->once())->method('addWarningMessage');

        $this->assertSame($this->redirect, $this->ejecutar());
    }

    /**
     * La tienda cambió de credenciales: el cobro guardado es de la cuenta
     * anterior y Khipu responde 400 al consultarlo. Antes ese pedido no se podía
     * cancelar nunca desde la tienda. Ahora se cancela sin tocar Khipu, se
     * suelta la referencia y queda una nota.
     */
    public function testCobroDeOtraCuentaCancelaSinBorrarYDejaNota(): void
    {
        $order = $this->orden('pending', 'simplified', 'cqnt0m9cj1io');
        $this->service->method('getPayment')->willThrowException(
            new RefundException('Error de validación', 400, '{"status":400,"message":"Error de validación"}')
        );
        $this->service->expects($this->never())->method('deletePayment');
        $order->getPayment()->expects($this->once())->method('unsAdditionalInformation')->with('khipu_payment_id');
        $order->expects($this->once())->method('addCommentToStatusHistory')->with($this->callback(
            static fn($nota) => (string) $nota === 'Khipu: la cuenta de Khipu configurada no reconoce el cobro '
                . 'cqnt0m9cj1io guardado en este pedido (HTTP 400): es de otra cuenta o ya no existe. '
                . 'No se tocó en Khipu; el pedido se cancela sin borrarlo.'
        ));
        $order->expects($this->once())->method('cancel');
        $this->quote->expects($this->once())->method('save');
        $this->logger->expects($this->once())->method('warning');
        $this->messages->expects($this->once())->method('addNoticeMessage');
        $this->messages->expects($this->never())->method('addWarningMessage');

        $this->assertSame($this->redirect, $this->ejecutar());
    }

    /**
     * Khipu informa el cobro como borrado o vencido: se cancela sin pedir el
     * borrado (el DELETE de un cobro ya borrado responde 400, y el pedido
     * quedaría pendiente para siempre).
     *
     * @dataProvider cobrosQueYaNoSePuedenPagar
     */
    public function testCobroBorradoOVencidoEnKhipuCancelaSinBorrar(string $status, string $expira): void
    {
        $order = $this->orden('pending', 'simplified', 'cqnt0m9cj1io');
        $this->service->method('getPayment')->willReturn($this->cobroEnKhipu($status, $expira));
        $this->service->expects($this->never())->method('deletePayment');
        $order->expects($this->once())->method('cancel');

        $this->assertSame($this->redirect, $this->ejecutar());
    }

    public static function cobrosQueYaNoSePuedenPagar(): array
    {
        return [
            'borrado' => ['deleted', '2099-01-01T00:00:00Z'],
            'vencido (estado)' => ['expired', '2099-01-01T00:00:00Z'],
            'pendiente con la fecha de vencimiento pasada' => ['pending', '2020-01-01T00:00:00Z'],
        ];
    }

    /**
     * Pagado o en verificación: ni se borra ni se cancela; el webhook resuelve.
     *
     * @dataProvider estadosPagados
     */
    public function testCobroPagadoOEnVerificacionNoSeBorraNiSeCancela(string $status): void
    {
        $order = $this->orden('pending', 'simplified', 'cqnt0m9cj1io');
        $this->service->method('getPayment')->willReturn($this->cobroEnKhipu($status));
        $this->service->expects($this->never())->method('deletePayment');
        $order->expects($this->never())->method('cancel');
        $this->quoteFactory->expects($this->never())->method('create');
        $this->messages->expects($this->once())->method('addWarningMessage');

        $this->assertSame($this->redirect, $this->ejecutar());
    }

    public static function estadosPagados(): array
    {
        return ['verificando' => ['verifying'], 'pagado' => ['done']];
    }

    /**
     * No se pudo saber el estado del cobro: no se borra ni se cancela.
     *
     * @dataProvider respuestasQueNoDicenNada
     */
    public function testSiNoSeSabeElEstadoDelCobroNoSeTocaNada(int $codigo): void
    {
        $order = $this->orden('pending', 'simplified', 'cqnt0m9cj1io');
        $this->service->method('getPayment')->willThrowException(
            new RefundException('error', $codigo, '{"status":' . $codigo . ',"message":"error"}')
        );
        $this->service->expects($this->never())->method('deletePayment');
        $order->expects($this->never())->method('cancel');
        $order->expects($this->never())->method('addCommentToStatusHistory');
        $this->quoteFactory->expects($this->never())->method('create');
        $this->logger->expects($this->once())->method('error');
        $this->messages->expects($this->once())->method('addWarningMessage');

        $this->assertSame($this->redirect, $this->ejecutar());
    }

    public static function respuestasQueNoDicenNada(): array
    {
        return [
            '401' => [401],
            '403' => [403],
            '404: no dice nada del cobro (antes cancelaba)' => [404],
            '429' => [429],
            '500' => [500],
            'sin respuesta' => [0],
            '200 sin los campos de un cobro' => [200],
        ];
    }

    public function testErrorInesperadoAlConsultarNoCancelaYAvisa(): void
    {
        $order = $this->orden('pending', 'simplified', 'cqnt0m9cj1io');
        $this->service->method('getPayment')->willThrowException(new \TypeError('inesperado'));
        $this->service->expects($this->never())->method('deletePayment');
        $order->expects($this->never())->method('cancel');
        $this->logger->expects($this->once())->method('error');
        $this->messages->expects($this->once())->method('addWarningMessage');

        $this->ejecutar();
    }

    /** Cobro pendiente que Khipu no deja borrar (400 en el DELETE): pudo pagarse entre la consulta y el borrado. */
    public function testSiKhipuNoPermiteBorrarNoCancelaYAvisa(): void
    {
        $order = $this->orden('pending', 'simplified', 'cqnt0m9cj1io');
        $this->service->method('getPayment')->willReturn($this->cobroEnKhipu('pending'));
        $this->service->method('deletePayment')
            ->willThrowException(new RefundException('El pago no se puede eliminar', 400));
        $order->expects($this->never())->method('cancel');
        $this->quoteFactory->expects($this->never())->method('create');
        $this->logger->expects($this->once())->method('error');
        $this->messages->expects($this->once())
            ->method('addWarningMessage')
            ->with(
                'No pudimos cancelar tu pago en Khipu. Si ya pagaste, recibirás la confirmación por correo.'
            );
        $this->redirect->expects($this->once())->method('setPath')->with('checkout/cart');

        $this->assertSame($this->redirect, $this->ejecutar());
    }

    public function testErrorDeRedAlBorrarNoCancela(): void
    {
        $order = $this->orden('pending', 'simplified', 'cqnt0m9cj1io');
        $this->service->method('deletePayment')
            ->willThrowException(new RefundException('Connection timed out', 0));
        $order->expects($this->never())->method('cancel');
        $this->messages->expects($this->once())->method('addWarningMessage');

        $this->ejecutar();
    }

    public function testErrorInesperadoAlBorrarNoCancelaYAvisa(): void
    {
        $order = $this->orden('pending', 'simplified', 'cqnt0m9cj1io');
        $this->service->method('deletePayment')
            ->willThrowException(new \TypeError('inesperado'));
        $order->expects($this->never())->method('cancel');
        $this->quoteFactory->expects($this->never())->method('create');
        $this->logger->expects($this->once())->method('error');
        $this->messages->expects($this->once())->method('addWarningMessage');
        $this->redirect->expects($this->once())->method('setPath')->with('checkout/cart');

        $this->assertSame($this->redirect, $this->ejecutar());
    }

    public function testOrdenDeOtroMedioNoLlamaAKhipu(): void
    {
        $order = $this->orden('pending', 'checkmo', null);
        $this->service->expects($this->never())->method('deletePayment');
        $order->expects($this->once())->method('cancel');

        $this->ejecutar();
    }

    public function testOrdenSinIdDeKhipuCancelaSinLlamarAKhipu(): void
    {
        $order = $this->orden('pending', 'simplified', null);
        $this->service->expects($this->never())->method('deletePayment');
        $order->expects($this->once())->method('cancel');

        $this->ejecutar();
    }

    public function testOrdenNoPendienteNoHaceNada(): void
    {
        $order = $this->orden('canceled', 'simplified', 'cqnt0m9cj1io');
        $this->service->expects($this->never())->method('deletePayment');
        $order->expects($this->never())->method('cancel');

        $this->assertSame('proceed', $this->ejecutar());
    }
}
