<?php
declare(strict_types=1);

namespace Khipu\Payment\Test\Unit\Controller\Payment;

use Khipu\Payment\Controller\Payment\PlaceOrder;
use Khipu\Payment\Model\Simplified;
use Magento\Checkout\Model\Session;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Data\Form\FormKey\Validator as FormKeyValidator;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\OrderFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * El checkout pide aquí el cobro de Khipu del pedido recién hecho. Solo se
 * atiende por POST con el form key de la sesión, y solo para un pedido de Khipu
 * que espera el pago, con Khipu activo.
 */
class PlaceOrderTest extends TestCase
{
    private Simplified&MockObject $khipu;
    private FormKeyValidator&MockObject $formKey;
    private Order&MockObject $order;
    /** Lo último que el controlador respondió. */
    private ?array $respuesta = null;
    private LockManagerInterface&MockObject $candado;
    /** Si el candado del pedido se puede tomar. */
    private bool $candadoLibre = true;
    /** Lo que pasó con el candado, en orden. */
    private array $pasos = [];

    protected function setUp(): void
    {
        $this->khipu = $this->createMock(Simplified::class);
        $this->formKey = $this->createMock(FormKeyValidator::class);
        $this->order = $this->createMock(Order::class);
        $this->candado = $this->createMock(LockManagerInterface::class);
        $this->candado->method('lock')->willReturnCallback(function ($nombre, $espera) {
            $this->pasos[] = 'lock ' . $nombre . ' ' . $espera;
            return $this->candadoLibre;
        });
        $this->candado->method('unlock')->willReturnCallback(function ($nombre) {
            $this->pasos[] = 'unlock ' . $nombre;
            return true;
        });
        $this->khipu->method('cancelUrl')->willReturn(self::CANCEL_URL);
    }

    private const CANCEL_URL = 'https://tienda.test/checkout/onepage/failure/?khipu_cancel=abc';

    private function orden(
        string $metodo = 'simplified',
        string $state = 'new',
        float $facturado = 0.0,
        ?string $incrementId = '000000088'
    ): void {
        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn($metodo);
        $this->order->method('load')->willReturnSelf();
        $this->order->method('getIncrementId')->willReturn($incrementId);
        $this->order->method('getPayment')->willReturn($payment);
        $this->order->method('getState')->willReturn($state);
        $this->order->method('getTotalInvoiced')->willReturn($facturado);
        $this->order->method('getStoreId')->willReturn(1);
    }

    private function ejecutar(bool $formKeyValido = true, bool $khipuActivo = true): ?array
    {
        $this->formKey->method('validate')->willReturn($formKeyValido);
        $this->khipu->method('isActive')->with(1)->willReturn($khipuActivo);

        $factory = $this->createMock(OrderFactory::class);
        $factory->method('create')->willReturn($this->order);
        $session = $this->getMockBuilder(Session::class)->disableOriginalConstructor()
            ->addMethods(['getLastOrderId'])->getMock();
        $session->method('getLastOrderId')->willReturn(88);
        $jsonFactory = $this->createMock(JsonFactory::class);
        $jsonFactory->method('create')->willReturnCallback(function () {
            $json = $this->getMockBuilder(Json::class)->disableOriginalConstructor()
                ->onlyMethods(['setData'])->getMock();
            $json->method('setData')->willReturnCallback(function ($datos) use ($json) {
                $this->respuesta = $datos;
                return $json;
            });
            return $json;
        });

        $controller = (new \ReflectionClass(PlaceOrder::class))->newInstanceWithoutConstructor();
        foreach ([
            'orderFactory' => $factory,
            'khipuPayment' => $this->khipu,
            'checkoutSession' => $session,
            'logger' => $this->createMock(LoggerInterface::class),
            'formKeyValidator' => $this->formKey,
            'resultJsonFactory' => $jsonFactory,
            'lockManager' => $this->candado,
            '_request' => $this->createMock(RequestInterface::class),
        ] as $prop => $valor) {
            $r = new \ReflectionProperty($controller, $prop);
            $r->setAccessible(true);
            $r->setValue($controller, $valor);
        }
        $this->respuesta = null;
        $controller->execute();

        return $this->respuesta;
    }

    /** Magento responde 404 a todo lo que no sea POST. */
    public function testSoloAtiendePost(): void
    {
        $this->assertTrue(is_subclass_of(PlaceOrder::class, HttpPostActionInterface::class));
    }

    public function testPedidoDeKhipuPendienteCreaElCobro(): void
    {
        $this->orden();
        $cobro = ['status' => true, 'mode' => 'redirect', 'payment_url' => 'https://khipu.com/payment/info/abc'];
        $this->khipu->expects($this->once())->method('getKhipuRequest')->with($this->order)->willReturn($cobro);

        $this->assertSame($cobro + ['cancel_url' => self::CANCEL_URL], $this->ejecutar());
    }

    public function testPendingPaymentTambienSeAtiende(): void
    {
        $this->orden('simplified', 'pending_payment');
        $this->khipu->expects($this->once())->method('getKhipuRequest')->willReturn(['status' => true]);

        $this->assertSame(['status' => true, 'cancel_url' => self::CANCEL_URL], $this->ejecutar());
    }

    public function testSinFormKeyValidoNoCreaElCobro(): void
    {
        $this->orden();
        $this->khipu->expects($this->never())->method('getKhipuRequest');
        $this->order->expects($this->never())->method('load');

        $respuesta = $this->ejecutar(false);

        $this->assertFalse($respuesta['status']);
        $this->assertStringContainsString('sesión expiró', $respuesta['reason']);
    }

    /** @dataProvider pedidosQueNoSeCobran */
    public function testNoCreaElCobro(string $metodo, string $state, float $facturado, bool $khipuActivo): void
    {
        $this->orden($metodo, $state, $facturado);
        $this->khipu->expects($this->never())->method('getKhipuRequest');

        $respuesta = $this->ejecutar(true, $khipuActivo);

        $this->assertSame(['status' => false, 'reason' => 'Este pedido no se puede pagar con Khipu.'], $respuesta);
    }

    public static function pedidosQueNoSeCobran(): array
    {
        return [
            'pedido de otro medio' => ['checkmo', 'new', 0.0, true],
            'pedido cancelado' => ['simplified', 'canceled', 0.0, true],
            'pedido ya pagado' => ['simplified', 'processing', 1.0, true],
            'pedido completo' => ['simplified', 'complete', 1.0, true],
            'pedido nuevo con factura' => ['simplified', 'new', 1.0, true],
            'pedido cerrado' => ['simplified', 'closed', 0.0, true],
            'Khipu apagado' => ['simplified', 'new', 0.0, false],
        ];
    }

    public function testSinPedidoEnLaSesionNoCreaElCobro(): void
    {
        $this->orden('simplified', 'new', 0.0, null);
        $this->khipu->expects($this->never())->method('getKhipuRequest');

        $this->assertSame(['status' => false, 'reason' => 'Order Not Found'], $this->ejecutar());
    }

    /** Si Khipu no pudo crear el cobro, la respuesta igual dice a dónde ir para cancelar el pedido. */
    public function testUnCobroFallidoTambienLlevaLaUrlDeCancelacion(): void
    {
        $this->orden();
        $this->khipu->method('getKhipuRequest')->willReturn(['status' => false, 'reason' => 'Error']);

        $this->assertSame(['status' => false, 'reason' => 'Error', 'cancel_url' => self::CANCEL_URL], $this->ejecutar());
    }

    /** El cobro se crea con el candado del pedido tomado, y el pedido se carga dentro. */
    public function testElCobroSeCreaDentroDelCandadoDelPedido(): void
    {
        $this->orden();
        $this->order->method('load')->willReturnCallback(function () {
            $this->pasos[] = 'load';
            return $this->order;
        });
        $this->khipu->method('getKhipuRequest')->willReturnCallback(function () {
            $this->pasos[] = 'cobro';
            return ['status' => true];
        });

        $this->ejecutar();

        $this->assertSame(
            ['lock khipu_charge_88 ' . PlaceOrder::LOCK_TIMEOUT, 'load', 'cobro', 'unlock khipu_charge_88'],
            $this->pasos
        );
    }

    /** Otra solicitud del mismo pedido tiene el candado: no se crea un segundo cobro. */
    public function testSinCandadoNoCreaElCobro(): void
    {
        $this->orden();
        $this->candadoLibre = false;
        $this->khipu->expects($this->never())->method('getKhipuRequest');
        $this->order->expects($this->never())->method('load');

        $respuesta = $this->ejecutar();

        $this->assertFalse($respuesta['status']);
        $this->assertStringContainsString('intenta de nuevo', $respuesta['reason']);
        $this->assertSame(['lock khipu_charge_88 ' . PlaceOrder::LOCK_TIMEOUT], $this->pasos);
    }

    /** El candado se suelta aunque la creación del cobro falle con un error. */
    public function testElCandadoSeSueltaSiElCobroFalla(): void
    {
        $this->orden();
        $this->khipu->method('getKhipuRequest')->willThrowException(new \RuntimeException('boom'));

        try {
            $this->ejecutar();
            $this->fail('Se esperaba la excepción');
        } catch (\RuntimeException $e) {
            $this->assertSame('unlock khipu_charge_88', end($this->pasos));
        }
    }

    /** Un pedido rechazado también suelta el candado. */
    public function testElCandadoSeSueltaAlRechazar(): void
    {
        $this->orden('checkmo');

        $this->ejecutar();

        $this->assertSame('unlock khipu_charge_88', end($this->pasos));
    }
}
