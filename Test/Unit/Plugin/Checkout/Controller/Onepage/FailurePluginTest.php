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
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\UrlInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteFactory;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\OrderFactory;
use Magento\SalesRule\Model\Coupon\UpdateCouponUsages;
use Magento\Framework\App\RequestInterface;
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
    private UpdateCouponUsages&MockObject $cupones;
    private LockManagerInterface&MockObject $candado;
    private OrderFactory&MockObject $orderFactory;
    /** Si otra operación del mismo pedido tiene el candado. */
    private bool $candadoLibre = true;
    /** El pedido tal como está en la base al leerlo con el candado tomado (null: igual al de la sesión). */
    private ?Order $pedidoReleido = null;
    /** Orden de las llamadas que importan para el candado. */
    private array $pasos = [];
    /** Token de cancelación guardado en el pedido y el que trae la URL. */
    private ?string $tokenGuardado = null;
    private $tokenRecibido = null;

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
        $this->cupones = $this->createMock(UpdateCouponUsages::class);
        $this->candado = $this->createMock(LockManagerInterface::class);
        $this->candado->method('lock')->willReturnCallback(function () {
            $this->pasos[] = 'lock';
            return $this->candadoLibre;
        });
        $this->candado->method('unlock')->willReturnCallback(function () {
            $this->pasos[] = 'unlock';
            return true;
        });
        $this->orderFactory = $this->createMock(OrderFactory::class);

        $this->plugin = new FailurePlugin(
            $this->session,
            $this->quoteFactory,
            $this->createMock(UrlInterface::class),
            $redirectFactory,
            $this->service,
            $this->logger,
            $this->messages,
            $this->cupones,
            $this->candado,
            $this->orderFactory
        );
    }

    private function pedido(string $status, string $metodo, ?string $khipuPaymentId): Order&MockObject
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn($metodo);
        $payment->method('getAdditionalInformation')->willReturnCallback(
            fn($key = null) => $key === 'khipu_payment_id'
                ? $khipuPaymentId
                : ($key === 'khipu_cancel_token' ? $this->tokenGuardado : null)
        );

        $order = $this->createMock(Order::class);
        $order->method('getStatus')->willReturn($status);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getQuoteId')->willReturn(7);
        $order->method('getIncrementId')->willReturn('000000050');
        $order->method('getId')->willReturn(50);
        $order->method('cancel')->willReturnCallback(function () use ($order) {
            $this->pasos[] = 'cancel';
            return $order;
        });

        return $order;
    }

    /**
     * El pedido de la sesión. Dentro del candado el plugin lo vuelve a leer de
     * la base: por defecto es el mismo, o el de $pedidoReleido.
     */
    private function orden(string $status, string $metodo, ?string $khipuPaymentId): Order&MockObject
    {
        $order = $this->pedido($status, $metodo, $khipuPaymentId);
        $this->session->method('getLastRealOrder')->willReturn($order);

        $leido = $this->createMock(Order::class);
        $leido->method('loadByIncrementId')->willReturnCallback(function ($incrementId) use ($order) {
            $this->pasos[] = 'load ' . $incrementId;
            return $this->pedidoReleido ?? $order;
        });
        $this->orderFactory->method('create')->willReturn($leido);

        return $order;
    }

    private function ejecutar()
    {
        $request = $this->createMock(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(
            fn($nombre) => $nombre === 'khipu_cancel' ? $this->tokenRecibido : null
        );
        $failure = $this->createMock(Failure::class);
        $failure->method('getRequest')->willReturn($request);

        return $this->plugin->aroundExecute($failure, static fn() => 'proceed');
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

    /** El pedido pendiente de otro medio de pago no se cancela ni se consulta en Khipu. */
    public function testOrdenDeOtroMedioNoSeTocaNiLlamaAKhipu(): void
    {
        $order = $this->orden('pending', 'checkmo', null);
        $this->service->expects($this->never())->method('deletePayment');
        $order->expects($this->never())->method('cancel');

        $this->assertSame('proceed', $this->ejecutar());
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

    // ------------------------------------------------------------------
    // Token de cancelación
    // ------------------------------------------------------------------

    /** Con el token del pedido en la URL, se cancela como siempre. */
    public function testConElTokenDelPedidoCancela(): void
    {
        $this->tokenGuardado = 'a3f1c0de';
        $this->tokenRecibido = 'a3f1c0de';
        $order = $this->orden('pending', 'simplified', null);
        $order->expects($this->once())->method('cancel');

        $this->assertSame($this->redirect, $this->ejecutar());
    }

    public static function tokensQueNoCalzan(): array
    {
        return ['sin token' => [null], 'vacío' => [''], 'otro' => ['a3f1c0df'], 'un arreglo' => [['a3f1c0de']]];
    }

    /**
     * El pedido tiene token y la URL no lo trae: no se cancela, no se consulta
     * a Khipu y no se restaura el carro. @dataProvider tokensQueNoCalzan
     */
    public function testSinElTokenDelPedidoNoCancela($recibido): void
    {
        $this->tokenGuardado = 'a3f1c0de';
        $this->tokenRecibido = $recibido;
        $order = $this->orden('pending', 'simplified', 'cqnt0m9cj1io');
        $order->expects($this->never())->method('cancel');
        $this->service->expects($this->never())->method('getPayment');
        $this->service->expects($this->never())->method('deletePayment');
        $this->session->expects($this->never())->method('replaceQuote');
        $this->cupones->expects($this->never())->method('execute');

        $this->assertSame('proceed', $this->ejecutar());
    }

    /** Un pedido sin token guardado (cobro creado con una versión anterior) se cancela sin pedirlo. */
    public function testPedidoSinTokenGuardadoSeCancelaComoAntes(): void
    {
        $this->tokenGuardado = null;
        $this->tokenRecibido = 'cualquiera';
        $order = $this->orden('pending', 'simplified', null);
        $order->expects($this->once())->method('cancel');

        $this->assertSame($this->redirect, $this->ejecutar());
    }

    // ------------------------------------------------------------------
    // Cupón del pedido cancelado
    // ------------------------------------------------------------------

    /** Al cancelar el pedido que no se pagó, el uso de su cupón se devuelve. */
    public function testAlCancelarSeDevuelveElCupon(): void
    {
        $order = $this->orden('pending', 'simplified', null);
        $order->method('getState')->willReturn(Order::STATE_CANCELED);
        $this->cupones->expects($this->once())->method('execute')->with($order, false);

        $this->ejecutar();
    }

    /** Si el pedido no quedó cancelado, el cupón no se toca. */
    public function testSiElPedidoNoQuedoCanceladoNoSeDevuelveElCupon(): void
    {
        $order = $this->orden('pending', 'simplified', null);
        $order->method('getState')->willReturn(Order::STATE_NEW);
        $this->cupones->expects($this->never())->method('execute');

        $this->ejecutar();
    }

    /** Cobro pagado o sin poder borrarse: no se cancela y el cupón no se devuelve. */
    public function testSiNoSeCancelaNoSeDevuelveElCupon(): void
    {
        $this->orden('pending', 'simplified', 'cqnt0m9cj1io');
        $this->service->method('getPayment')->willReturn($this->cobroEnKhipu('done'));
        $this->cupones->expects($this->never())->method('execute');

        $this->ejecutar();
    }

    /** Un fallo al devolver el cupón queda en el log y no deshace la cancelación ni el carro. */
    public function testUnFalloAlDevolverElCuponNoDeshaceLaCancelacion(): void
    {
        $order = $this->orden('pending', 'simplified', null);
        $order->method('getState')->willReturn(Order::STATE_CANCELED);
        $this->cupones->method('execute')->willThrowException(new \RuntimeException('boom'));
        $this->logger->expects($this->once())->method('warning')->with($this->stringContains('cupón'));
        $this->session->expects($this->once())->method('replaceQuote');

        $this->assertSame($this->redirect, $this->ejecutar());
    }

    // ------------------------------------------------------------------
    // Candado del pedido
    // ------------------------------------------------------------------

    /** El pedido se lee, se cancela y su cupón se devuelve con el candado del pedido tomado. */
    public function testCancelaConElCandadoDelPedidoTomado(): void
    {
        $order = $this->orden('pending', 'simplified', null);
        $order->method('getState')->willReturn(Order::STATE_CANCELED);
        $this->candado->expects($this->once())->method('lock')->with('khipu_order_000000050', FailurePlugin::LOCK_TIMEOUT);
        $this->candado->expects($this->once())->method('unlock')->with('khipu_order_000000050');
        $this->cupones->expects($this->once())->method('execute')->willReturnCallback(function () {
            $this->pasos[] = 'cupon';
        });

        $this->ejecutar();

        $this->assertSame(['lock', 'load 000000050', 'cancel', 'cupon', 'unlock'], $this->pasos);
    }

    /**
     * Dos visitas a la vez: la segunda entra cuando la primera ya canceló. Lee
     * el pedido de nuevo, ve que ya no espera el pago y no cancela ni devuelve
     * el cupón otra vez.
     */
    public function testSiElPedidoYaNoEsperaElPagoAlLeerloDeNuevoNoSeTocaNada(): void
    {
        $order = $this->orden('pending', 'simplified', 'cqnt0m9cj1io');
        $this->pedidoReleido = $this->pedido('canceled', 'simplified', 'cqnt0m9cj1io');
        $this->service->expects($this->never())->method('getPayment');
        $this->service->expects($this->never())->method('deletePayment');
        $order->expects($this->never())->method('cancel');
        $this->pedidoReleido->expects($this->never())->method('cancel');
        $this->cupones->expects($this->never())->method('execute');
        $this->session->expects($this->never())->method('replaceQuote');

        $this->assertSame('proceed', $this->ejecutar());
        $this->assertSame(['lock', 'load 000000050', 'unlock'], $this->pasos);
    }

    /** Se cancela el pedido leído dentro del candado, no la copia de la sesión. */
    public function testSeCancelaElPedidoLeidoConElCandado(): void
    {
        $order = $this->orden('pending', 'simplified', null);
        $this->pedidoReleido = $this->pedido('pending', 'simplified', null);
        $this->pedidoReleido->method('getState')->willReturn(Order::STATE_CANCELED);
        $order->expects($this->never())->method('cancel');
        $this->pedidoReleido->expects($this->once())->method('cancel');
        $this->cupones->expects($this->once())->method('execute')->with($this->pedidoReleido, false);

        $this->assertSame($this->redirect, $this->ejecutar());
    }

    /** Otra operación del mismo pedido sigue en curso: no se lee ni se toca el pedido. */
    public function testSinElCandadoNoSeTocaElPedido(): void
    {
        $order = $this->orden('pending', 'simplified', 'cqnt0m9cj1io');
        $this->candadoLibre = false;
        $this->orderFactory->expects($this->never())->method('create');
        $this->service->expects($this->never())->method('getPayment');
        $order->expects($this->never())->method('cancel');
        $this->cupones->expects($this->never())->method('execute');
        $this->candado->expects($this->never())->method('unlock');
        $this->logger->expects($this->once())->method('warning');

        $this->assertSame('proceed', $this->ejecutar());
    }

    /** El candado se suelta aunque la cancelación falle. */
    public function testElCandadoSeSueltaAunqueFalleLaCancelacion(): void
    {
        $order = $this->orden('pending', 'simplified', null);
        $order->method('save')->willThrowException(new \RuntimeException('boom'));
        $this->candado->expects($this->once())->method('unlock')->with('khipu_order_000000050');

        try {
            $this->ejecutar();
            $this->fail('Se esperaba la excepción');
        } catch (\RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }
    }

    /** Un pedido que no espera el pago no toma el candado. */
    public function testSinNadaQueCancelarNoSeTomaElCandado(): void
    {
        $this->orden('processing', 'simplified', 'cqnt0m9cj1io');
        $this->candado->expects($this->never())->method('lock');

        $this->assertSame('proceed', $this->ejecutar());
    }
}
