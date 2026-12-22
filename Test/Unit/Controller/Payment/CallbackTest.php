<?php
declare(strict_types=1);

namespace Khipu\Payment\Test\Unit\Controller\Payment;

use Khipu\Payment\Model\Credentials\CredentialState;
use Khipu\Payment\Controller\Payment\Callback;
use Khipu\Payment\Model\Notification\Rejection;
use Khipu\Payment\Model\PendingChargeDeleter;
use Khipu\Payment\Model\Refund\CaptureRegistrar;
use Khipu\Payment\Model\Refund\RefundException;
use Khipu\Payment\Model\Refund\Service as RefundService;
use Khipu\Payment\Model\Simplified;
use Magento\Backend\Model\UrlInterface as BackendUrl;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Notification\NotifierInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Config as OrderConfig;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class CallbackTest extends TestCase
{
    /** @var CredentialState&MockObject */
    private $credenciales;

    private Callback $callback;
    private RefundService&MockObject $service;
    private LoggerInterface&MockObject $logger;
    private NotifierInterface&MockObject $notifier;
    /** Valor guardado de «Estado del pago Exitoso». */
    private ?string $estadoConfigurado = 'complete';
    /** Código HTTP de la última respuesta de execute(). */
    private ?int $ultimoCodigo = null;
    private $respuesta = null;

    protected function setUp(): void
    {
        // En modo developer Magento convierte los warnings en excepciones: el test hace lo mismo.
        set_error_handler(static function (int $nivel, string $mensaje): bool {
            throw new \ErrorException($mensaje, 0, $nivel);
        }, E_WARNING | E_NOTICE);

        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(fn($path) => match ($path) {
            'payment/simplified/merchant_id' => '505127',
            'payment/simplified/payment_complete_status' => $this->estadoConfigurado,
            default => null,
        });

        $khipuPayment = $this->createMock(Simplified::class);
        $khipuPayment->method('getDecimalPlaces')->willReturn(2);

        $this->callback = (new \ReflectionClass(Callback::class))->newInstanceWithoutConstructor();
        $this->inyectar('scopeConfig', $scopeConfig);
        $this->inyectar('khipuPayment', $khipuPayment);
        $this->inyectar('captureRegistrar', $this->createMock(CaptureRegistrar::class));
        $this->inyectar('orderSender', $this->createMock(OrderSender::class));
        $this->service = $this->createMock(RefundService::class);
        $this->inyectar('refundService', $this->service);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->inyectar('khipuLogger', $this->logger);
        $this->inyectar('chargeDeleter', new PendingChargeDeleter($this->service, $this->logger));
        $this->notifier = $this->createMock(NotifierInterface::class);
        $this->inyectar('notifier', $this->notifier);
        $backendUrl = $this->createMock(BackendUrl::class);
        $backendUrl->method('getUrl')->willReturnCallback(
            static fn($ruta, $params) => 'https://tienda.test/admin/' . $ruta . '/order_id/' . $params['order_id'] . '/'
        );
        $this->inyectar('backendUrl', $backendUrl);
        $this->credenciales = $this->createMock(CredentialState::class);
        $this->inyectar('credentialState', $this->credenciales);
    }

    protected function tearDown(): void
    {
        restore_error_handler();
    }

    private function inyectar(string $propiedad, $valor): void
    {
        $prop = new \ReflectionProperty(Callback::class, $propiedad);
        $prop->setAccessible(true);
        $prop->setValue($this->callback, $valor);
    }

    /**
     * @param string|null $cobroYaRegistrado payment_id que el pedido ya tiene como pagado
     * @param string|null $cobroGuardado     khipu_payment_id guardado al crear el cobro
     * @param string|null $state            estado del pedido (null = pendiente)
     * @param string|null $notaYaDejada     payment_id de la nota de pago sobre pedido cancelado
     */
    private function orden(
        ?string $cobroYaRegistrado = null,
        ?string $cobroGuardado = 'q3prvfhnazc9',
        ?string $state = null,
        ?string $notaYaDejada = null,
        ?string $token = 'token-1',
        string $metodo = 'simplified'
    ): Order {
        $payment = $this->createMock(Payment::class);
        $payment->method('getAdditionalInformation')->willReturnCallback(
            static fn($key = null) => match ($key) {
                'khipu_order_token' => $token,
                'khipu_payment_id' => $cobroGuardado,
                Callback::PAID_AFTER_CANCEL, Callback::PAID_TWICE => $notaYaDejada,
                default => null,
            }
        );
        $payment->method('getLastTransId')->willReturn($cobroYaRegistrado);
        $payment->method('getMethod')->willReturn($metodo);

        // Como el core: cada state con sus status; `pending` es de `new`.
        $config = $this->createMock(OrderConfig::class);
        $config->method('getStateDefaultStatus')->willReturnCallback(static fn($state) => $state);
        $config->method('getStateStatuses')->willReturnCallback(static fn($state) => match ($state) {
            'new' => ['pending'],
            'processing' => ['processing', 'en_preparacion'],
            'complete' => ['complete'],
            default => [],
        });

        $order = $this->createMock(Order::class);
        $order->method('getIncrementId')->willReturn('000000088');
        $order->method('getId')->willReturn(88);
        $order->method('getGrandTotal')->willReturn(1.0);
        $order->method('getOrderCurrencyCode')->willReturn('PEN');
        $order->method('getPayment')->willReturn($payment);
        $order->method('getState')->willReturn($state ?? 'new');
        $order->method('prepareInvoice')->willReturn($this->createMock(Invoice::class));
        $order->method('getConfig')->willReturn($config);

        return $order;
    }

    /** Cobro tal como lo devuelve GET /v3/payments/{id}. */
    private function cobroEnKhipu(array $cambios = []): \stdClass
    {
        return (object) ($cambios + [
            'payment_id' => 'q3prvfhnazc9',
            'status' => 'done',
            'transaction_id' => '000000088',
            // Formato real de GET /v3/payments/{id} (Perú): "2.0000".
            'amount' => '1.0000',
            'currency' => 'PEN',
        ]);
    }

    /** Notificación real de un pago LigoPay (sin los campos de banco que trae una transferencia). */
    private function notificacionLigoPay(): array
    {
        return [
            'payment_id' => 'q3prvfhnazc9',
            'receiver_id' => 505127,
            'subject' => 'Main Website Carro #000000088',
            'amount' => '1.00',
            'discount' => '0.00',
            'currency' => 'PEN',
            'body' => '1 × Producto',
            'receipt_url' => 'https://khipu.com/receipt',
            'payer_name' => '',
            'payer_email' => 'cliente@example.com',
            'personal_identifier' => '',
            'bank_account_number' => '',
            'out_of_date_conciliation' => false,
            'transaction_id' => '000000088',
            'custom' => 'token-1',
            'responsible_user_email' => '',
            'payment_method' => 'ligopay',
            'conciliation_date' => '2026-10-22T19:18:00Z',
        ];
    }

    private const SECRET = 'secreto-de-prueba';

    /** Cabecera X-Khipu-Signature como la arma Khipu: t=<timestamp>,s=base64(hmac_sha256(t.cuerpo)). */
    private function firmar(string $cuerpo, string $t = '1792600000'): string
    {
        return 't=' . $t . ',s=' . base64_encode(hash_hmac('sha256', $t . '.' . $cuerpo, self::SECRET, true));
    }

    public function testFirmaCorrectaEsValida(): void
    {
        $cuerpo = json_encode($this->notificacionLigoPay());

        $this->assertTrue($this->callback->isValidSignature($cuerpo, $this->firmar($cuerpo), self::SECRET));
    }

    public function testCuerpoAlteradoEsInvalido(): void
    {
        $cuerpo = json_encode($this->notificacionLigoPay());
        $firma = $this->firmar($cuerpo);
        $alterado = str_replace('"amount":"1.00"', '"amount":"9999.00"', $cuerpo);

        $this->assertFalse($this->callback->isValidSignature($alterado, $firma, self::SECRET));
    }

    public function testOtroSecretEsInvalido(): void
    {
        $cuerpo = json_encode($this->notificacionLigoPay());

        $this->assertFalse($this->callback->isValidSignature($cuerpo, $this->firmar($cuerpo), 'otro-secret'));
    }

    /** Antes, explode() sobre una cabecera sin "=" daba un warning y el webhook respondía 500. */
    public function testCabeceraMalFormadaEsInvalidaSinErrores(): void
    {
        $cuerpo = json_encode($this->notificacionLigoPay());

        foreach (['basura', 't=1', 's=abc', ',,', 't=1,s', '=,='] as $cabecera) {
            $this->assertFalse($this->callback->isValidSignature($cuerpo, $cabecera, self::SECRET), $cabecera);
        }
    }

    /**
     * «Estado del pago Exitoso» guarda un status. Vale si es de un state de pedido
     * pagado; vacío o de otro state, el pedido queda en processing.
     *
     * @dataProvider estadosDelPagoExitoso
     */
    public function testElPedidoPagadoQuedaEnUnEstadoValido(?string $configurado, string $state, string $status): void
    {
        $this->estadoConfigurado = $configurado;
        $order = $this->orden();
        $order->expects($this->once())->method('setState')->with($state)->willReturnSelf();
        $order->expects($this->once())->method('setStatus')->with($status)->willReturnSelf();
        $order->expects($this->once())->method('addStatusToHistory')->with($status, $this->anything());

        $this->callback->validateKhipuCallback($order, $this->notificacionLigoPay(), '3.0');
    }

    public static function estadosDelPagoExitoso(): array
    {
        return [
            'complete' => ['complete', 'complete', 'complete'],
            'processing' => ['processing', 'processing', 'processing'],
            'status propio de processing' => ['en_preparacion', 'processing', 'en_preparacion'],
            'sin configurar' => [null, 'processing', 'processing'],
            'vacío' => ['', 'processing', 'processing'],
            'status de un pedido sin pagar' => ['pending', 'processing', 'processing'],
            'status que ya no existe' => ['borrado', 'processing', 'processing'],
        ];
    }

    public function testUnPagoLigoPaySinDatosDeBancoMarcaElPedidoComoPagado(): void
    {
        $order = $this->orden();
        $order->expects($this->once())->method('addStatusToHistory')
            ->with('complete', $this->stringContains('Pago Khipu Aceptado'));
        $order->expects($this->once())->method('save');

        $this->callback->validateKhipuCallback($order, $this->notificacionLigoPay(), '3.0');
    }

    /** Khipu reintenta si no recibió el 200 a tiempo: la segunda vez no se factura de nuevo. */
    public function testNotificacionRepetidaNoFacturaNiAvisaDeNuevo(): void
    {
        $order = $this->orden('q3prvfhnazc9');
        $order->expects($this->never())->method('prepareInvoice');
        $order->expects($this->never())->method('addStatusToHistory');
        $order->expects($this->never())->method('save');
        $sender = $this->createMock(OrderSender::class);
        $sender->expects($this->never())->method('send');
        $this->inyectar('orderSender', $sender);

        $this->callback->validateKhipuCallback($order, $this->notificacionLigoPay(), '3.0');
    }

    /**
     * El pedido ya está pagado con otro cobro (dos cobros pagados del mismo
     * pedido): no se factura de nuevo, queda una nota y se responde 200.
     */
    public function testPagoDePedidoYaPagadoNoFacturaYDejaNota(): void
    {
        $order = $this->orden('otro-cobro');
        $order->expects($this->never())->method('prepareInvoice');
        $order->expects($this->never())->method('setState');
        $order->expects($this->never())->method('addStatusToHistory');
        $order->expects($this->once())->method('addCommentToStatusHistory')->with($this->callback(
            static fn($nota) => (string) $nota === 'Khipu informó que el cobro q3prvfhnazc9 se pagó (1.00 PEN), '
                . 'pero este pedido ya estaba pagado con el cobro otro-cobro. No se facturó de nuevo. '
                . 'Revisa si el comprador pagó dos veces y, si es así, devuélvele el dinero de uno de los cobros.'
        ));
        $order->getPayment()->expects($this->once())->method('setAdditionalInformation')
            ->with(Callback::PAID_TWICE, 'q3prvfhnazc9');
        $order->expects($this->once())->method('save');
        $sender = $this->createMock(OrderSender::class);
        $sender->expects($this->never())->method('send');
        $this->inyectar('orderSender', $sender);
        $this->logger->expects($this->once())->method('warning')->with($this->stringContains('pedido ya pagado'));
        $this->notifier->expects($this->once())->method('addMajor')->with(
            'Khipu: el pedido #000000088 se pagó dos veces',
            'Khipu informó que el cobro q3prvfhnazc9 se pagó (1.00 PEN), pero el pedido #000000088 ya estaba pagado '
                . 'con el cobro otro-cobro. No se facturó de nuevo. Revisa si el comprador pagó dos veces y, si es así, '
                . 'devuélvele el dinero de uno de los cobros.',
            'https://tienda.test/admin/khipupayment/order/view/order_id/88/'
        );

        $this->callback->validateKhipuCallback($order, $this->notificacionLigoPay(), '3.0');
    }

    /** Facturado sin last_trans_id (p. ej. factura hecha a mano): tampoco se factura de nuevo. */
    public function testPedidoYaFacturadoNoSeFacturaDeNuevo(): void
    {
        $order = $this->orden();
        $order->method('getTotalInvoiced')->willReturn(1.0);
        $order->expects($this->never())->method('prepareInvoice');
        $order->expects($this->once())->method('addCommentToStatusHistory')
            ->with($this->callback(static fn($nota) => str_contains((string) $nota, 'ya estaba pagado con el cobro -.')));

        $this->callback->validateKhipuCallback($order, $this->notificacionLigoPay(), '3.0');
    }

    public function testPagoRepetidoDePedidoYaPagadoNoRepiteLaNota(): void
    {
        $order = $this->orden('otro-cobro', 'q3prvfhnazc9', null, 'q3prvfhnazc9');
        $order->expects($this->never())->method('addCommentToStatusHistory');
        $this->notifier->expects($this->never())->method('addMajor');
        $order->expects($this->never())->method('save');

        $this->callback->validateKhipuCallback($order, $this->notificacionLigoPay(), '3.0');
    }

    /** Minimización (Ley 21.719): el historial guarda el cobro, el medio y el banco; nunca datos del pagador, asunto ni cuerpo. */
    public function testElHistorialNoGuardaDatosDelPagador(): void
    {
        $order = $this->orden();
        $notificacion = $this->notificacionLigoPay() + [
            'bank' => 'Banco QA', 'bank_account_number' => '000123456', 'personal_identifier' => '12.345.678-9',
        ];
        $notificacion['payer_name'] = 'Nombre Pagador';
        $order->expects($this->once())->method('addStatusToHistory')->with('complete', $this->callback(
            static fn($txt) => str_contains($txt, 'PaymentId: q3prvfhnazc9')
                && str_contains($txt, 'Amount: 1.00 PEN')
                && str_contains($txt, 'Status: done')
                && str_contains($txt, 'Payment Method: ligopay')
                && str_contains($txt, 'Bank: Banco QA')
                && !str_contains($txt, 'Main Website Carro')
                && !str_contains($txt, '1 × Producto')
                && !str_contains($txt, 'cliente@example.com')
                && !str_contains($txt, '12.345.678-9')
                && !str_contains($txt, 'Nombre Pagador')
                && !str_contains($txt, '000123456')
        ));

        $this->callback->validateKhipuCallback($order, $notificacion, '3.0');
    }

    // ---- Pedido cancelado que recibe el pago ----

    public static function estadosCerrados(): array
    {
        return ['cancelado' => [Order::STATE_CANCELED], 'cerrado' => [Order::STATE_CLOSED]];
    }

    /**
     * Un pedido cancelado con el cobro vivo que después se paga quedaba
     * complete y facturado. Ahora no se factura, no cambia de estado, queda una nota y se responde OK (200).
     *
     * @dataProvider estadosCerrados
     */
    public function testPagoDePedidoCanceladoNoFacturaYDejaNota(string $state): void
    {
        $order = $this->orden(null, 'q3prvfhnazc9', $state);
        $order->expects($this->never())->method('prepareInvoice');
        $order->expects($this->never())->method('setState');
        $order->expects($this->never())->method('setStatus');
        $order->expects($this->never())->method('addStatusToHistory');
        $order->expects($this->once())->method('addCommentToStatusHistory')->with($this->callback(
            static fn($nota) => (string) $nota === 'Khipu informó que el cobro q3prvfhnazc9 se pagó (1.00 PEN), '
                . 'pero este pedido ya estaba cancelado. No se facturó, no cambió de estado y el stock no se tocó. '
                . 'Revisa el caso: entrega lo pagado con un pedido nuevo o devuelve el dinero al comprador.'
        ));
        $order->getPayment()->expects($this->once())->method('setAdditionalInformation')
            ->with(Callback::PAID_AFTER_CANCEL, 'q3prvfhnazc9');
        $order->expects($this->once())->method('save');
        $registrar = $this->createMock(CaptureRegistrar::class);
        $registrar->expects($this->never())->method('register');
        $this->inyectar('captureRegistrar', $registrar);
        $sender = $this->createMock(OrderSender::class);
        $sender->expects($this->never())->method('send');
        $this->inyectar('orderSender', $sender);
        $this->service->expects($this->never())->method('getPayment');
        $this->notifier->expects($this->once())->method('addMajor')->with(
            'Khipu: pago recibido en el pedido cancelado #000000088',
            'Khipu informó que el cobro q3prvfhnazc9 se pagó (1.00 PEN), pero el pedido #000000088 ya estaba cancelado. '
                . 'No se facturó. Revisa el caso: entrega lo pagado con un pedido nuevo o devuelve el dinero al comprador.',
            'https://tienda.test/admin/khipupayment/order/view/order_id/88/'
        );
        $this->logger->expects($this->once())->method('warning')->with(
            $this->stringContains('pedido cancelado'),
            $this->callback(static fn($ctx) => $ctx['payment_id'] === 'q3prvfhnazc9'
                && !array_key_exists('payer_email', $ctx) && !array_key_exists('payer_name', $ctx))
        );

        $this->callback->validateKhipuCallback($order, $this->notificacionLigoPay(), '3.0');
    }

    /** D5 sobre un pedido cancelado: Khipu reintenta y la nota no se repite. */
    public function testPagoRepetidoDePedidoCanceladoNoRepiteLaNota(): void
    {
        $order = $this->orden(null, 'q3prvfhnazc9', Order::STATE_CANCELED, 'q3prvfhnazc9');
        $order->expects($this->never())->method('addCommentToStatusHistory');
        $this->notifier->expects($this->never())->method('addMajor');
        $order->expects($this->never())->method('prepareInvoice');
        $order->expects($this->never())->method('save');
        $this->service->expects($this->never())->method('getPayment');

        $this->callback->validateKhipuCallback($order, $this->notificacionLigoPay(), '3.0');
    }

    /** Un pedido pendiente sigue el camino normal aunque tenga una nota vieja de otro cobro. */
    public function testPedidoPendienteSigueElCaminoNormal(): void
    {
        $order = $this->orden(null, 'q3prvfhnazc9', Order::STATE_NEW, 'otro-cobro');
        $order->expects($this->once())->method('prepareInvoice')->willReturn($this->createMock(Invoice::class));
        $order->expects($this->once())->method('addStatusToHistory')->with('complete', $this->anything());
        $order->expects($this->never())->method('addCommentToStatusHistory');
        $this->service->expects($this->never())->method('getPayment');

        $this->callback->validateKhipuCallback($order, $this->notificacionLigoPay(), '3.0');
    }

    // ---- G4: payment_id distinto al cobro guardado ----

    public function testCobroGuardadoNoSeConsultaAKhipu(): void
    {
        $this->service->expects($this->never())->method('getPayment');
        $order = $this->orden();
        $order->expects($this->once())->method('prepareInvoice')->willReturn($this->createMock(Invoice::class));

        $this->callback->validateKhipuCallback($order, $this->notificacionLigoPay(), '3.0');
    }

    /**
     * @param array<string,\stdClass|\Throwable> $porId respuesta de GET /v3/payments/{id} por id
     */
    private function khipuResponde(array $porId): void
    {
        $this->service->method('getPayment')->willReturnCallback(static function (string $id) use ($porId) {
            $r = $porId[$id] ?? new RefundException('no esperado: ' . $id, 0);
            if ($r instanceof \Throwable) {
                throw $r;
            }
            return $r;
        });
    }

    private function cobroGuardado(string $status): \stdClass
    {
        return (object) ['payment_id' => 'cobro-nuevo', 'status' => $status, 'expires_date' => '2099-01-01T00:00:00Z'];
    }

    /** Pagado con un cobro anterior: se acepta con nota y se borra el cobro guardado, que seguía pendiente. */
    public function testCobroAnteriorConfirmadoEnKhipuSeAceptaConNotaYBorraElGuardado(): void
    {
        $order = $this->orden(null, 'cobro-nuevo');
        $this->khipuResponde(['q3prvfhnazc9' => $this->cobroEnKhipu(), 'cobro-nuevo' => $this->cobroGuardado('pending')]);
        $this->service->expects($this->once())->method('deletePayment')->with('cobro-nuevo');
        $order->expects($this->once())->method('prepareInvoice')->willReturn($this->createMock(Invoice::class));
        $order->expects($this->once())->method('addCommentToStatusHistory')->with($this->callback(
            static fn($nota) => (string) $nota === 'Khipu: este pedido se pagó con un cobro anterior, q3prvfhnazc9 '
                . '(el cobro guardado era cobro-nuevo). Khipu confirmó que ese cobro está pagado y es de este pedido, por este monto.'
        ));
        $order->expects($this->once())->method('save');

        $this->callback->validateKhipuCallback($order, $this->notificacionLigoPay(), '3.0');
    }

    public static function cobrosGuardadosQueNoSeBorran(): array
    {
        return [
            'pagado' => ['done', 'también figura pagado o en verificación'],
            'en verificación' => ['verifying', 'también figura pagado o en verificación'],
            'no se sabe (503)' => [new RefundException('x', 503), 'no se pudo borrar el cobro guardado cobro-nuevo'],
            'sin respuesta' => [new RefundException('x', 0), 'no se pudo borrar el cobro guardado cobro-nuevo'],
        ];
    }

    /** @dataProvider cobrosGuardadosQueNoSeBorran */
    public function testCobroGuardadoQueNoSePuedeBorrarDejaNota(string|\Throwable $guardado, string $nota): void
    {
        $order = $this->orden(null, 'cobro-nuevo');
        $this->khipuResponde([
            'q3prvfhnazc9' => $this->cobroEnKhipu(),
            'cobro-nuevo' => is_string($guardado) ? $this->cobroGuardado($guardado) : $guardado,
        ]);
        $this->service->expects($this->never())->method('deletePayment');
        $order->expects($this->once())->method('prepareInvoice')->willReturn($this->createMock(Invoice::class));
        $notas = [];
        $order->expects($this->exactly(2))->method('addCommentToStatusHistory')
            ->willReturnCallback(static function ($n) use (&$notas) { $notas[] = (string) $n; return null; });
        $order->expects($this->exactly(2))->method('save');

        $this->callback->validateKhipuCallback($order, $this->notificacionLigoPay(), '3.0');
        $this->assertStringContainsString($nota, $notas[1]);
    }

    public function testCobroGuardadoQueSeNiegaABorrarDejaNota(): void
    {
        $order = $this->orden(null, 'cobro-nuevo');
        $this->khipuResponde(['q3prvfhnazc9' => $this->cobroEnKhipu(), 'cobro-nuevo' => $this->cobroGuardado('pending')]);
        $this->service->method('deletePayment')->willThrowException(new RefundException('x', 400));
        $order->expects($this->exactly(2))->method('addCommentToStatusHistory');

        $this->callback->validateKhipuCallback($order, $this->notificacionLigoPay(), '3.0');
    }

    /** El cobro guardado es de otra cuenta: no se puede pagar a esta tienda; ni nota ni se suelta nada. */
    public function testCobroGuardadoDeOtraCuentaNoDejaNota(): void
    {
        $order = $this->orden(null, 'cobro-nuevo');
        $this->khipuResponde(['q3prvfhnazc9' => $this->cobroEnKhipu(), 'cobro-nuevo' => new RefundException('x', 400)]);
        $this->service->expects($this->never())->method('deletePayment');
        $order->getPayment()->expects($this->never())->method('unsAdditionalInformation');
        $order->expects($this->once())->method('addCommentToStatusHistory');

        $this->callback->validateKhipuCallback($order, $this->notificacionLigoPay(), '3.0');
    }

    /** Cobro anterior confirmado, pero el pedido ya estaba pagado con otro: nota de pago doble, sin borrar nada. */
    public function testCobroAnteriorEnPedidoYaPagadoSoloDejaNota(): void
    {
        $order = $this->orden('cobro-nuevo', 'cobro-nuevo');
        $this->service->expects($this->once())->method('getPayment')->with('q3prvfhnazc9')->willReturn($this->cobroEnKhipu());
        $this->service->expects($this->never())->method('deletePayment');
        $order->expects($this->never())->method('prepareInvoice');
        $order->expects($this->once())->method('addCommentToStatusHistory')
            ->with($this->callback(static fn($nota) => str_contains((string) $nota, 'ya estaba pagado con el cobro cobro-nuevo')));

        $this->callback->validateKhipuCallback($order, $this->notificacionLigoPay(), '3.0');
    }

    /** Khipu reintenta un pago con cobro anterior ya registrado: ni se consulta ni se factura otra vez. */
    public function testCobroAnteriorYaRegistradoNoSeConsultaDeNuevo(): void
    {
        $order = $this->orden('q3prvfhnazc9', 'cobro-nuevo');
        $this->service->expects($this->never())->method('getPayment');
        $order->expects($this->never())->method('prepareInvoice');

        $this->callback->validateKhipuCallback($order, $this->notificacionLigoPay(), '3.0');
    }

    public static function cobrosAnterioresQueNoSeAceptan(): array
    {
        return [
            'otra cuenta o inexistente (400)' => [new RefundException('Error de validación', 400), null],
            'pendiente' => [null, ['status' => 'pending']],
            'de otro pedido' => [null, ['transaction_id' => '000000099']],
            'en verificación pero de otro pedido' => [null, ['status' => 'verifying', 'transaction_id' => '000000099']],
            'otro monto' => [null, ['amount' => '2.0000']],
            'sin monto' => [null, ['amount' => null]],
            'otra moneda' => [null, ['currency' => 'CLP']],
            'Khipu devuelve otro cobro' => [null, ['payment_id' => 'otro']],
        ];
    }

    /** Rechazo definitivo: 400, el pedido no cambia. @dataProvider cobrosAnterioresQueNoSeAceptan */
    public function testCobroAnteriorQueNoCalzaSeRechazaSinTocarElPedido(?\Throwable $error, ?array $cambios): void
    {
        $order = $this->orden(null, 'cobro-nuevo');
        if ($error) {
            $this->service->method('getPayment')->willThrowException($error);
        } else {
            $this->service->method('getPayment')->willReturn($this->cobroEnKhipu($cambios));
        }
        $order->expects($this->never())->method('prepareInvoice');
        $order->expects($this->never())->method('addCommentToStatusHistory');
        $order->expects($this->never())->method('save');
        $this->logger->expects($this->once())->method('warning')->with($this->stringContains('Notificación rechazada'));

        try {
            $this->callback->validateKhipuCallback($order, $this->notificacionLigoPay(), '3.0');
            $this->fail('debía rechazarse');
        } catch (\Exception $e) {
            $this->assertSame('Payment id mismatch', $e->getMessage());
            $this->assertNotSame(Callback::HTTP_RETRY, $e->getCode(), 'un rechazo definitivo no pide reintento');
        }
    }

    public static function cobrosAnterioresQueNoSeSabe(): array
    {
        return [
            'API key rechazada (403)' => [new RefundException('Forbidden', 403), null],
            '404' => [new RefundException('Not found', 404), null],
            '429' => [new RefundException('Too many', 429), null],
            '503' => [new RefundException('Unavailable', 503), null],
            'sin respuesta' => [new RefundException('timeout', 0), null],
            'error inesperado' => [new \RuntimeException('boom'), null],
            'en verificación' => [null, ['status' => 'verifying']],
        ];
    }

    /** No se puede decidir ahora: 503 para que Khipu reintente; el pedido no cambia. @dataProvider cobrosAnterioresQueNoSeSabe */
    public function testCobroAnteriorQueNoSePuedeConfirmarPideReintento(?\Throwable $error, ?array $cambios): void
    {
        $order = $this->orden(null, 'cobro-nuevo');
        if ($error) {
            $this->service->method('getPayment')->willThrowException($error);
        } else {
            $this->service->method('getPayment')->willReturn($this->cobroEnKhipu($cambios));
        }
        $order->expects($this->never())->method('prepareInvoice');
        $order->expects($this->never())->method('save');
        $this->logger->expects($this->once())->method('warning')->with($this->stringContains('se pide reintento'));

        $this->expectExceptionCode(Callback::HTTP_RETRY);
        $this->callback->validateKhipuCallback($order, $this->notificacionLigoPay(), '3.0');
    }

    /**
     * Cada cobro tiene su propio token en `custom`. La
     * notificación de un cobro anterior trae el token viejo y antes se rechazaba
     * con «Invalid transaction ID» sin llegar a consultar a Khipu.
     */
    public function testCobroAnteriorConElTokenViejoSeAcepta(): void
    {
        $order = $this->orden(null, 'cobro-nuevo');
        $this->khipuResponde(['q3prvfhnazc9' => $this->cobroEnKhipu(), 'cobro-nuevo' => $this->cobroGuardado('deleted')]);
        $order->expects($this->once())->method('prepareInvoice')->willReturn($this->createMock(Invoice::class));
        $notificacion = ['custom' => 'token-del-cobro-anterior'] + $this->notificacionLigoPay();

        $this->callback->validateKhipuCallback($order, $notificacion, '3.0');
    }

    /** Del cobro guardado, el token se sigue exigiendo. */
    public function testCobroGuardadoConOtroTokenSeRechaza(): void
    {
        $order = $this->orden();
        $this->service->expects($this->never())->method('getPayment');
        $order->expects($this->never())->method('prepareInvoice');
        $notificacion = ['custom' => 'token-ajeno'] + $this->notificacionLigoPay();

        $this->expectExceptionMessage('Invalid transaction ID');
        $this->callback->validateKhipuCallback($order, $notificacion, '3.0');
    }

    /** Sin cobro guardado también se exige la confirmación de Khipu. */
    public function testSinCobroGuardadoSeConsultaAKhipu(): void
    {
        $order = $this->orden(null, null);
        $this->service->expects($this->once())->method('getPayment')->willReturn($this->cobroEnKhipu(['status' => 'pending']));
        $order->expects($this->never())->method('prepareInvoice');

        $this->expectExceptionMessage('Payment id mismatch');
        $this->callback->validateKhipuCallback($order, $this->notificacionLigoPay(), '3.0');
    }

    /** G4 + regla del pedido cancelado: cobro anterior confirmado, pero el pedido está cancelado. */
    public function testCobroAnteriorConfirmadoEnPedidoCanceladoSoloDejaNota(): void
    {
        $order = $this->orden(null, 'cobro-nuevo', Order::STATE_CANCELED);
        $this->service->expects($this->once())->method('getPayment')->willReturn($this->cobroEnKhipu());
        $order->expects($this->never())->method('prepareInvoice');
        $order->expects($this->once())->method('addCommentToStatusHistory')
            ->with($this->callback(static fn($nota) => str_contains((string) $nota, 'ya estaba cancelado')));

        $this->callback->validateKhipuCallback($order, $this->notificacionLigoPay(), '3.0');
    }

    public function testCobroAnteriorQueNoCalzaEnPedidoCanceladoSeRechazaSinNota(): void
    {
        $order = $this->orden(null, 'cobro-nuevo', Order::STATE_CANCELED);
        $this->service->method('getPayment')->willThrowException(new RefundException('Error de validación', 400));
        $order->expects($this->never())->method('addCommentToStatusHistory');
        $order->expects($this->never())->method('save');

        $this->expectExceptionMessage('Payment id mismatch');
        $this->callback->validateKhipuCallback($order, $this->notificacionLigoPay(), '3.0');
    }

    /** La transacción de captura guarda la notificación sin datos del pagador, asunto ni cuerpo. */
    public function testLaTransaccionDeCapturaNoGuardaDatosDelPagador(): void
    {
        $order = $this->orden();
        $notificacion = $this->notificacionLigoPay() + ['bank' => 'Banco QA', 'personal_identifier' => '12.345.678-9'];
        $notificacion['payer_name'] = 'Nombre Pagador';
        $notificacion['bank_account_number'] = '000123456';
        $notificacion['responsible_user_email'] = 'responsable@example.com';
        // Un campo que Khipu agregue más adelante tampoco se guarda (lista permitida).
        $notificacion['payer_phone'] = '+51 999 999 999';
        $registrar = $this->createMock(CaptureRegistrar::class);
        $registrar->expects($this->once())->method('register')->with(
            $this->anything(),
            $this->anything(),
            'q3prvfhnazc9',
            $this->callback(static function (array $guardada): bool {
                $permitidos = array_flip(Callback::STORED_FIELDS);
                foreach (array_keys($guardada) as $campo) {
                    if (!isset($permitidos[$campo])) {
                        return false;
                    }
                }
                return !array_key_exists('receipt_url', $guardada)
                    && $guardada['payment_id'] === 'q3prvfhnazc9'
                    && $guardada['amount'] === '1.00'
                    && $guardada['currency'] === 'PEN'
                    && $guardada['payment_method'] === 'ligopay'
                    && $guardada['bank'] === 'Banco QA'
                    && $guardada['transaction_id'] === '000000088';
            })
        );
        $this->inyectar('captureRegistrar', $registrar);

        $this->callback->validateKhipuCallback($order, $notificacion, '3.0');
    }

    /** El pago normal no deja aviso en el panel: solo los casos que el comercio debe revisar. */
    public function testPagoNormalNoDejaAvisoEnElPanel(): void
    {
        $this->notifier->expects($this->never())->method('addMajor');

        $this->callback->validateKhipuCallback($this->orden(), $this->notificacionLigoPay(), '3.0');
    }

    /** Si el aviso falla, la nota ya quedó: se anota en el log y Khipu recibe su 200. */
    public function testAvisoQueFallaNoCambiaLaRespuesta(): void
    {
        $order = $this->orden(null, 'q3prvfhnazc9', Order::STATE_CANCELED);
        $order->expects($this->once())->method('save');
        $this->notifier->method('addMajor')->willThrowException(new \RuntimeException('tabla llena'));
        $this->logger->expects($this->once())->method('error')->with($this->stringContains('aviso en el panel'));

        $this->callback->validateKhipuCallback($order, $this->notificacionLigoPay(), '3.0');
    }

    /** El aviso no lleva datos del pagador aunque vengan en la notificación. */
    public function testElAvisoNoLlevaDatosDelPagador(): void
    {
        $order = $this->orden('otro-cobro');
        $notificacion = ['payer_name' => 'Nombre Pagador', 'personal_identifier' => '12.345.678-9']
            + $this->notificacionLigoPay();
        $this->notifier->expects($this->once())->method('addMajor')->with(
            $this->anything(),
            $this->callback(static fn($txt) => !str_contains($txt, 'cliente@example.com')
                && !str_contains($txt, 'Nombre Pagador') && !str_contains($txt, '12.345.678-9')),
            $this->anything()
        );

        $this->callback->validateKhipuCallback($order, $notificacion, '3.0');
    }

    public static function tokensQueNoCalzan(): array
    {
        return [
            'token guardado vacío y custom vacío' => ['', ''],
            'sin token guardado y sin custom' => [null, null],
            'sin token guardado y custom vacío' => [null, ''],
            'custom que falta' => ['token-1', null],
            'custom vacío' => ['token-1', ''],
            'custom que no es texto' => ['token-1', ['token-1']],
            'custom con otro token' => ['token-1', 'token-2'],
        ];
    }

    /**
     * Antes `null == null` pasaba: una notificación sin custom calzaba con un
     * pedido sin token. Ahora un token vacío nunca calza y se compara con hash_equals.
     *
     * @dataProvider tokensQueNoCalzan
     */
    public function testTokenVacioOQueNoCalzaSeRechaza(?string $guardado, $custom): void
    {
        $order = $this->orden(null, 'q3prvfhnazc9', null, null, $guardado);
        $order->expects($this->never())->method('prepareInvoice');
        $order->expects($this->never())->method('save');
        $notificacion = $this->notificacionLigoPay();
        if ($custom === null) {
            unset($notificacion['custom']);
        } else {
            $notificacion['custom'] = $custom;
        }

        $this->expectExceptionMessage('Invalid transaction ID');
        $this->callback->validateKhipuCallback($order, $notificacion, '3.0');
    }

    /** Callback con el cuerpo, la configuración y el candado que pide cada test de execute(). */
    private function callbackParaExecute(string $cuerpo, LockManagerInterface $candado, Order $order): Callback&MockObject
    {
        $callback = $this->getMockBuilder(Callback::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['leerCuerpo', 'validateKhipuCallback'])
            ->getMock();
        $callback->method('leerCuerpo')->willReturn($cuerpo);

        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(
            static fn($path) => $path === 'payment/simplified/merchant_secret' ? self::SECRET : null
        );
        $jsonFactory = $this->createMock(JsonFactory::class);
        $jsonFactory->method('create')->willReturnCallback(function () {
            $json = $this->getMockBuilder(Json::class)->disableOriginalConstructor()
                ->onlyMethods(['setData', 'setStatusHeader'])->getMock();
            $json->method('setData')->willReturnCallback(function ($datos) use ($json) {
                $this->respuesta = $datos;
                return $json;
            });
            $json->method('setStatusHeader')->willReturnCallback(function ($codigo) use ($json) {
                $this->ultimoCodigo = $codigo;
                return $json;
            });
            return $json;
        });
        $modelo = $this->createMock(Order::class);
        $modelo->method('loadByIncrementId')->willReturn($order);

        foreach ([
            'scopeConfig' => $scopeConfig,
            'resultJsonFactory' => $jsonFactory,
            'lockManager' => $candado,
            'order' => $modelo,
            'khipuLogger' => $this->logger,
            'credentialState' => $this->credenciales,
        ] as $prop => $valor) {
            $r = new \ReflectionProperty(Callback::class, $prop);
            $r->setAccessible(true);
            $r->setValue($callback, $valor);
        }

        return $callback;
    }

    private function ejecutar(Callback $callback, string $cuerpo): ?int
    {
        $_SERVER['HTTP_X_KHIPU_SIGNATURE'] = $this->firmar($cuerpo);
        try {
            $this->ultimoCodigo = null;
            $callback->execute();
            return $this->ultimoCodigo;
        } finally {
            unset($_SERVER['HTTP_X_KHIPU_SIGNATURE']);
        }
    }

    /** Otra notificación del mismo pedido tiene el candado: 503 sin cargar el pedido; Khipu reintenta. */
    public function testSinCandadoSeRespondeReintentoSinTocarElPedido(): void
    {
        $cuerpo = json_encode($this->notificacionLigoPay());
        $candado = $this->createMock(LockManagerInterface::class);
        $candado->expects($this->once())->method('lock')->with('khipu_order_000000088', Callback::LOCK_TIMEOUT)
            ->willReturn(false);
        $candado->expects($this->never())->method('unlock');
        $callback = $this->callbackParaExecute($cuerpo, $candado, $this->orden());
        $callback->expects($this->never())->method('validateKhipuCallback');
        $this->logger->expects($this->once())->method('warning')->with($this->stringContains('en curso'));

        $this->assertSame(Callback::HTTP_RETRY, $this->ejecutar($callback, $cuerpo));
    }

    /** El pedido se carga y se procesa con el candado tomado, y el candado se suelta después. */
    public function testElPedidoSeProcesaDentroDelCandadoYSeSuelta(): void
    {
        $cuerpo = json_encode($this->notificacionLigoPay());
        $tomado = false;
        $candado = $this->createMock(LockManagerInterface::class);
        $candado->method('lock')->willReturnCallback(function () use (&$tomado) {
            $tomado = true;
            return true;
        });
        $candado->expects($this->once())->method('unlock')->with('khipu_order_000000088')
            ->willReturnCallback(function () use (&$tomado) {
                $tomado = false;
                return true;
            });
        $callback = $this->callbackParaExecute($cuerpo, $candado, $this->orden());
        $callback->expects($this->once())->method('validateKhipuCallback')
            ->willReturnCallback(function () use (&$tomado) {
                $this->assertTrue($tomado, 'se procesa con el candado tomado');
            });

        $this->assertSame(200, $this->ejecutar($callback, $cuerpo));
        $this->assertFalse($tomado);
    }

    public static function salidasDelCallback(): array
    {
        return [
            'rechazo (400)' => [new Rejection('Amount mismatch'), 400],
            'reintento (503)' => [new Rejection('retry', Callback::HTTP_RETRY), Callback::HTTP_RETRY],
            'error inesperado (500)' => [new \RuntimeException('SQLSTATE: detalle interno'), Callback::HTTP_ERROR],
        ];
    }

    /** @dataProvider salidasDelCallback */
    public function testElCandadoSeSueltaTambienAlRechazar(\Exception $error, int $codigo): void
    {
        $cuerpo = json_encode($this->notificacionLigoPay());
        $candado = $this->createMock(LockManagerInterface::class);
        $candado->method('lock')->willReturn(true);
        $candado->expects($this->once())->method('unlock');
        $callback = $this->callbackParaExecute($cuerpo, $candado, $this->orden());
        $callback->method('validateKhipuCallback')->willThrowException($error);

        $this->assertSame($codigo, $this->ejecutar($callback, $cuerpo));
    }

    /**
     * Un error que no es Exception (p. ej. TypeError) también responde 500 para
     * que Khipu reintente: suelta el candado, deja el detalle en el log y no lo
     * manda en la respuesta.
     */
    public function testUnErrorInesperadoResponde500SinDetalle(): void
    {
        $cuerpo = json_encode($this->notificacionLigoPay());
        $candado = $this->createMock(LockManagerInterface::class);
        $candado->method('lock')->willReturn(true);
        $candado->expects($this->once())->method('unlock');
        $callback = $this->callbackParaExecute($cuerpo, $candado, $this->orden());
        $callback->method('validateKhipuCallback')->willThrowException(new \TypeError('boom interno'));
        $this->logger->expects($this->once())->method('error')->with(
            $this->stringContains('inesperado'),
            $this->callback(static fn(array $c) => $c['exception'] === \TypeError::class && $c['error'] === 'boom interno')
        );

        $this->assertSame(Callback::HTTP_ERROR, $this->ejecutar($callback, $cuerpo));
        $this->assertStringNotContainsString('boom', json_encode($this->respuesta));
    }

    /** La cabecera de la firma se lee igual con espacios y con campos que no se conocen. */
    public function testLaCabeceraDeLaFirmaToleraEspaciosYCamposExtra(): void
    {
        $callback = $this->callbackParaExecute('{}', $this->createMock(LockManagerInterface::class), $this->orden());
        $cuerpo = '{"payment_id":"abc"}';
        $t = '1792600000000';
        $s = base64_encode(hash_hmac('sha256', $t . '.' . $cuerpo, 'secreto', true));

        $this->assertTrue($callback->isValidSignature($cuerpo, "t=$t,s=$s", 'secreto'));
        $this->assertTrue($callback->isValidSignature($cuerpo, " t=$t , s=$s ", 'secreto'));
        $this->assertTrue($callback->isValidSignature($cuerpo, "v=1, t=$t, otro, s=$s, x=y", 'secreto'));
        $this->assertFalse($callback->isValidSignature($cuerpo, "t=$t, s=$s", 'otro-secreto'));
        $this->assertFalse($callback->isValidSignature($cuerpo, "t=$t", 'secreto'));
    }

    /** Pedido que no existe: 404, y el candado se suelta. */
    public function testPedidoInexistenteSueltaElCandado(): void
    {
        $cuerpo = json_encode($this->notificacionLigoPay());
        $candado = $this->createMock(LockManagerInterface::class);
        $candado->method('lock')->willReturn(true);
        $candado->expects($this->once())->method('unlock');
        $vacio = $this->createMock(Order::class);
        $vacio->method('getId')->willReturn(null);
        $callback = $this->callbackParaExecute($cuerpo, $candado, $vacio);
        $callback->expects($this->never())->method('validateKhipuCallback');

        $this->assertSame(404, $this->ejecutar($callback, $cuerpo));
    }

    /** Una firma con forma de Khipu que no calza con el Secret cuenta para el aviso y responde 401. */
    public function testFirmaQueNoCalzaCuentaParaElAvisoYResponde401(): void
    {
        $cuerpo = json_encode($this->notificacionLigoPay());
        $candado = $this->createMock(LockManagerInterface::class);
        $candado->expects($this->never())->method('lock');
        $callback = $this->callbackParaExecute($cuerpo, $candado, $this->orden());
        $t = '1792600000000';
        $s = base64_encode(hash_hmac('sha256', $t . '.' . $cuerpo, 'otro-secret', true));
        $this->credenciales->expects($this->once())->method('isWellFormedSignature')->with($t, $s)->willReturn(true);
        $this->credenciales->expects($this->once())->method('recordSignatureMismatch');
        $this->credenciales->expects($this->never())->method('recordSignatureMatch');

        $_SERVER['HTTP_X_KHIPU_SIGNATURE'] = 't=' . $t . ',s=' . $s;
        try {
            $callback->execute();
        } finally {
            unset($_SERVER['HTTP_X_KHIPU_SIGNATURE']);
        }
        $this->assertSame(401, $this->ultimoCodigo);
    }

    /**
     * Una firma inventada desde afuera no cuenta: solo cuenta si el cuerpo es de
     * un cobro pendiente de la tienda y trae su token.
     *
     * @dataProvider cuerposQueNoCuentan
     */
    public function testFirmaQueNoCalzaSinCobroPendienteNoCuenta(string $cuerpo, array $orden): void
    {
        $order = $this->orden(...$orden);
        $callback = $this->callbackParaExecute($cuerpo, $this->createMock(LockManagerInterface::class), $order);
        $t = '1792600000000';
        $s = base64_encode(hash_hmac('sha256', $t . '.' . $cuerpo, 'otro-secret', true));
        $this->credenciales->method('isWellFormedSignature')->willReturn(true);
        $this->credenciales->expects($this->never())->method('recordSignatureMismatch');

        $_SERVER['HTTP_X_KHIPU_SIGNATURE'] = 't=' . $t . ',s=' . $s;
        try {
            $callback->execute();
        } finally {
            unset($_SERVER['HTTP_X_KHIPU_SIGNATURE']);
        }
        $this->assertSame(401, $this->ultimoCodigo);
    }

    public static function cuerposQueNoCuentan(): array
    {
        $cuerpo = static fn(array $datos) => json_encode($datos + ['payment_id' => 'x', 'transaction_id' => '000000088']);

        return [
            'cuerpo que no es JSON' => ['hola', []],
            'JSON que no es objeto' => ['"hola"', []],
            'sin pedido' => [json_encode(['payment_id' => 'x', 'custom' => 'token-1']), []],
            'sin token' => [$cuerpo([]), []],
            'token que no es texto' => [$cuerpo(['custom' => ['token-1']]), []],
            'token de otro cobro' => [$cuerpo(['custom' => 'otro-token']), []],
            'pedido sin token guardado' => [$cuerpo(['custom' => '']), ['token' => '']],
            'pedido de otro medio' => [$cuerpo(['custom' => 'token-1']), ['metodo' => 'checkmo']],
            'pedido cancelado' => [$cuerpo(['custom' => 'token-1']), ['state' => 'canceled']],
            'pedido ya pagado' => [$cuerpo(['custom' => 'token-1']), ['state' => 'processing']],
        ];
    }

    public function testFirmaQueNoCalzaDeUnPedidoQueNoExisteNoCuenta(): void
    {
        $cuerpo = json_encode($this->notificacionLigoPay());
        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn(null);
        $order->expects($this->never())->method('getPayment');
        $callback = $this->callbackParaExecute($cuerpo, $this->createMock(LockManagerInterface::class), $order);
        $this->credenciales->method('isWellFormedSignature')->willReturn(true);
        $this->credenciales->expects($this->never())->method('recordSignatureMismatch');

        $_SERVER['HTTP_X_KHIPU_SIGNATURE'] = 't=1792600000000,s=' . base64_encode(str_repeat('a', 32));
        try {
            $callback->execute();
        } finally {
            unset($_SERVER['HTTP_X_KHIPU_SIGNATURE']);
        }
        $this->assertSame(401, $this->ultimoCodigo);
    }

    /** Lo que no tiene forma de firma de Khipu no cuenta, pero igual responde 401. */
    public function testFirmaSinFormaDeKhipuNoCuenta(): void
    {
        $cuerpo = json_encode($this->notificacionLigoPay());
        $callback = $this->callbackParaExecute($cuerpo, $this->createMock(LockManagerInterface::class), $this->orden());
        $this->credenciales->method('isWellFormedSignature')->willReturn(false);
        $this->credenciales->expects($this->never())->method('recordSignatureMismatch');

        $_SERVER['HTTP_X_KHIPU_SIGNATURE'] = 't=1,s=basura';
        try {
            $callback->execute();
        } finally {
            unset($_SERVER['HTTP_X_KHIPU_SIGNATURE']);
        }
        $this->assertSame(401, $this->ultimoCodigo);
    }

    /** Una firma correcta borra el conteo. */
    public function testFirmaCorrectaBorraElConteo(): void
    {
        $cuerpo = json_encode($this->notificacionLigoPay());
        $candado = $this->createMock(LockManagerInterface::class);
        $candado->method('lock')->willReturn(true);
        $callback = $this->callbackParaExecute($cuerpo, $candado, $this->orden());
        $this->credenciales->expects($this->once())->method('recordSignatureMatch');
        $this->credenciales->expects($this->never())->method('recordSignatureMismatch');

        $this->assertSame(200, $this->ejecutar($callback, $cuerpo));
    }

    /** Si el registro del conteo falla, la respuesta a Khipu no cambia. */
    public function testSiElConteoFallaLaRespuestaNoCambia(): void
    {
        $cuerpo = json_encode($this->notificacionLigoPay());
        $callback = $this->callbackParaExecute($cuerpo, $this->createMock(LockManagerInterface::class), $this->orden());
        $this->credenciales->method('isWellFormedSignature')->willReturn(true);
        $this->credenciales->method('recordSignatureMismatch')->willThrowException(new \RuntimeException('sin base'));

        $_SERVER['HTTP_X_KHIPU_SIGNATURE'] = 't=1792600000000,s=' . str_repeat('A', 43) . '=';
        try {
            $callback->execute();
        } finally {
            unset($_SERVER['HTTP_X_KHIPU_SIGNATURE']);
        }
        $this->assertSame(401, $this->ultimoCodigo);
    }
}
