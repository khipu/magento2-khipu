<?php
declare(strict_types=1);

namespace Khipu\Payment\Test\Unit\Model;

use Khipu\Payment\Model\Credentials\CredentialState;
use Khipu\Payment\Model\Config\MethodsTable;
use Khipu\Payment\Model\PaymentMethods;
use Khipu\Payment\Model\Refund\ErrorTranslator;
use Khipu\Payment\Model\Refund\NoticeBuilder;
use Khipu\Payment\Model\Refund\RefundException;
use Khipu\Payment\Model\Refund\Service as RefundService;
use Khipu\Payment\Model\Simplified;
use Magento\Framework\DataObject;
use Magento\Framework\Event\ManagerInterface as EventManagerInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Quote\Api\Data\PaymentInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SimplifiedTest extends TestCase
{
    /** @var CredentialState&\PHPUnit\Framework\MockObject\MockObject */
    private $credentialState;

    private Simplified $method;

    private RefundService&MockObject $refundService;
    private LoggerInterface&MockObject $khipuLogger;
    private ManagerInterface&MockObject $messageManager;
    private PaymentMethods&MockObject $paymentMethods;
    private MethodsTable&MockObject $methodsTable;

    protected function setUp(): void
    {
        $this->refundService = $this->createMock(RefundService::class);
        $this->khipuLogger = $this->createMock(LoggerInterface::class);
        $this->messageManager = $this->createMock(ManagerInterface::class);

        // Sin constructor: AbstractMethod pide media docena de colaboradores que
        // refund() no toca. Se inyectan por reflexión solo los que usa.
        $this->method = (new \ReflectionClass(Simplified::class))->newInstanceWithoutConstructor();

        $this->inyectar('refundService', $this->refundService);
        $this->inyectar('errorTranslator', new ErrorTranslator());
        $this->inyectar('noticeBuilder', new NoticeBuilder());
        $this->inyectar('khipuLogger', $this->khipuLogger);
        $this->inyectar('messageManager', $this->messageManager);
        $this->paymentMethods = $this->createMock(PaymentMethods::class);
        $this->inyectar('paymentMethods', $this->paymentMethods);
        $this->methodsTable = $this->createMock(MethodsTable::class);
        $this->inyectar('methodsTable', $this->methodsTable);
        $this->credentialState = $this->createMock(CredentialState::class);
        $this->inyectar('credentialState', $this->credentialState);
    }

    private function inyectar(string $propiedad, $valor): void
    {
        $prop = new \ReflectionProperty(Simplified::class, $propiedad);
        $prop->setAccessible(true);
        $prop->setValue($this->method, $valor);
    }

    // ------------------------------------------------------------------
    // getDecimalPlaces / flags
    // ------------------------------------------------------------------

    public function testMonedasSinDecimales(): void
    {
        $this->assertSame(0, $this->method->getDecimalPlaces('CLP'));
        $this->assertSame(0, $this->method->getDecimalPlaces('COP'));
    }

    public function testUnidadDeFomentoUsaCuatroDecimales(): void
    {
        $this->assertSame(4, $this->method->getDecimalPlaces('CLF'));
    }

    public function testElRestoUsaDosDecimales(): void
    {
        $this->assertSame(2, $this->method->getDecimalPlaces('USD'));
        $this->assertSame(2, $this->method->getDecimalPlaces('EUR'));
    }

    public function testNoSePuedeUsarDesdeElAdminInterno(): void
    {
        $this->assertFalse($this->method->canUseInternal());
    }

    public function testDeclaraQuePuedeReembolsarTotalYParcialmente(): void
    {
        $this->assertTrue($this->method->canRefund());
        $this->assertTrue($this->method->canRefundPartialPerInvoice());
    }

    // ------------------------------------------------------------------
    // Andamiaje de refund()
    // ------------------------------------------------------------------

    private function respuestaDeKhipu(array $override = []): \stdClass
    {
        return (object) ($override + [
            'id' => 'b31bd9aa-273b-4aed-9516-85866d47a931',
            'payment_id' => 'bdrxk4mn9wqz',
            'refunded_amount' => '205.0000',
            'total_refunded' => '205.0000',
            'remaining' => '0.0000',
            'currency' => 'CLP',
            'message' => 'La reversa está en proceso.',
        ]);
    }

    /**
     * @return array{0: Payment&MockObject, 1: Order&MockObject, 2: Creditmemo&MockObject}
     */
    private function pago(
        ?string $khipuPaymentId = 'bdrxk4mn9wqz',
        float $grandTotal = 205.0,
        string $currency = 'CLP'
    ): array {
        $creditmemo = $this->createMock(Creditmemo::class);
        $creditmemo->method('getGrandTotal')->willReturn($grandTotal);

        $order = $this->createMock(Order::class);
        $order->method('getOrderCurrencyCode')->willReturn($currency);
        $order->method('getIncrementId')->willReturn('000000123');

        $payment = $this->createMock(Payment::class);
        $payment->method('getOrder')->willReturn($order);
        $payment->method('getCreditmemo')->willReturn($creditmemo);
        $payment->method('getAdditionalInformation')->willReturnCallback(
            static fn($key = null) => $key === 'khipu_payment_id' ? $khipuPaymentId : null
        );
        $payment->method('getLastTransId')->willReturn(null);

        return [$payment, $order, $creditmemo];
    }

    private function billeteraDevuelve(?float $saldo, ?string $url = null): void
    {
        if ($saldo === null) {
            $this->refundService->method('getWalletBalance')
                ->willThrowException(new RefundException('Connection timed out', 0));
            return;
        }

        $this->refundService->method('getWalletBalance')->willReturn((object) [
            'balance' => (string) $saldo,
            'currency' => 'CLP',
            'add_funds_url' => $url,
        ]);
    }

    // ------------------------------------------------------------------
    // refund() — camino feliz
    // ------------------------------------------------------------------

    public function testReversaPendienteDejaTransaccionNotaYAvisoVerde(): void
    {
        [$payment, $order] = $this->pago();
        $this->refundService->method('refund')->willReturn($this->respuestaDeKhipu());
        $this->billeteraDevuelve(12000.0);

        $payment->expects($this->once())
            ->method('setTransactionId')
            ->with('b31bd9aa-273b-4aed-9516-85866d47a931');
        $payment->expects($this->once())
            ->method('setTransactionAdditionalInfo')
            ->with('khipu_refund', $this->arrayHasKey('remaining'));

        $order->expects($this->once())
            ->method('addCommentToStatusHistory')
            ->with($this->stringContains('queda pendiente'));

        $this->messageManager->expects($this->once())
            ->method('addSuccessMessage')
            ->with($this->callback(
                static fn($m) => str_contains((string) $m, 'se concretará en el próximo ciclo')
            ));
        $this->messageManager->expects($this->never())->method('addWarningMessage');

        $this->assertSame($this->method, $this->method->refund($payment, 999.0));
    }

    public function testReversaConcretadaSinMessageDaElAvisoDeExitoInmediato(): void
    {
        [$payment, $order] = $this->pago();
        $respuesta = $this->respuestaDeKhipu();
        unset($respuesta->message);
        $this->refundService->method('refund')->willReturn($respuesta);
        $this->billeteraDevuelve(12000.0);

        $order->expects($this->once())
            ->method('addCommentToStatusHistory')
            ->with($this->stringContains('Reversa Khipu concretada'));

        $this->messageManager->expects($this->once())
            ->method('addSuccessMessage')
            ->with($this->callback(
                static fn($m) => (string) $m === 'Reversa realizada con éxito.'
            ));

        $this->method->refund($payment, 999.0);
    }

    /**
     * El punto entero de la §7 del spec: Magento pasa el monto en moneda BASE y
     * hay que ignorarlo, porque el cobro se creó con la moneda del pedido.
     * Además siempre se manda `partial` con el monto exacto, nunca `full`.
     */
    public function testUsaElGrandTotalDelCreditMemoYNoElAmountQueMagentoPasa(): void
    {
        [$payment] = $this->pago('bdrxk4mn9wqz', 205.0, 'CLP');
        $this->billeteraDevuelve(12000.0);

        $this->refundService->expects($this->once())
            ->method('refund')
            ->with('bdrxk4mn9wqz', 'partial', '205')
            ->willReturn($this->respuestaDeKhipu());

        $this->method->refund($payment, 187654.0);
    }

    public function testElMontoSeFormateaConLosDecimalesDeLaMonedaDelPedido(): void
    {
        [$payment] = $this->pago('bdrxk4mn9wqz', 205.5, 'USD');
        $this->billeteraDevuelve(12000.0);

        $this->refundService->expects($this->once())
            ->method('refund')
            ->with('bdrxk4mn9wqz', 'partial', '205.50')
            ->willReturn($this->respuestaDeKhipu(['refunded_amount' => '205.5000', 'currency' => 'USD']));

        $this->method->refund($payment, 1.0);
    }

    // ------------------------------------------------------------------
    // C-1 — evidencia de la reversa fuera de la transacción de BD
    // ------------------------------------------------------------------

    public function testLogueaLaReversaExitosaApenasKhipuResponde(): void
    {
        [$payment] = $this->pago();
        $this->refundService->method('refund')->willReturn($this->respuestaDeKhipu());
        $this->billeteraDevuelve(12000.0);

        $capturado = null;
        $this->khipuLogger->expects($this->once())
            ->method('info')
            ->willReturnCallback(function ($mensaje, $contexto) use (&$capturado) {
                $capturado = $contexto;
                return null;
            });

        $this->method->refund($payment, 205.0);

        // Si Magento hace rollback después, esto es lo único que queda.
        $this->assertSame('bdrxk4mn9wqz', $capturado['payment_id']);
        $this->assertSame('b31bd9aa-273b-4aed-9516-85866d47a931', $capturado['refund_id']);
        $this->assertSame('205', $capturado['amount']);
        $this->assertSame('CLP', $capturado['currency']);
        $this->assertSame('000000123', $capturado['order']);
        $this->assertSame('0.0000', $capturado['remaining']);
    }

    /** El log tiene que salir ANTES de mutar el pago o el pedido. */
    public function testElLogSaleAntesDeTocarNadaDeMagento(): void
    {
        [$payment, $order] = $this->pago();
        $this->refundService->method('refund')->willReturn($this->respuestaDeKhipu());
        $this->billeteraDevuelve(12000.0);

        $orden = [];
        $this->khipuLogger->method('info')->willReturnCallback(function () use (&$orden) {
            $orden[] = 'log';
            return null;
        });
        $payment->method('setTransactionId')->willReturnCallback(function () use (&$orden, $payment) {
            $orden[] = 'setTransactionId';
            return $payment;
        });
        $order->method('addCommentToStatusHistory')->willReturnCallback(function () use (&$orden) {
            $orden[] = 'nota';
            return null;
        });

        $this->method->refund($payment, 205.0);

        $this->assertSame(['log', 'setTransactionId', 'nota'], $orden);
    }

    // ------------------------------------------------------------------
    // refund() — errores
    // ------------------------------------------------------------------

    public function testUnErrorDeKhipuNoMutaNadaYDaElMensajeTraducido(): void
    {
        [$payment, $order] = $this->pago();
        $this->refundService->method('refund')->willThrowException(
            new RefundException('El pago con ID bdrxk4mn9wqz no es reembolsable', 400, '{"errors":[]}')
        );

        $payment->expects($this->never())->method('setTransactionId');
        $payment->expects($this->never())->method('setTransactionAdditionalInfo');
        $order->expects($this->never())->method('addCommentToStatusHistory');
        $this->messageManager->expects($this->never())->method('addSuccessMessage');
        $this->messageManager->expects($this->never())->method('addWarningMessage');
        $this->khipuLogger->expects($this->never())->method('info');
        $this->khipuLogger->expects($this->once())->method('error');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Khipu no permite reversar este pago');

        $this->method->refund($payment, 205.0);
    }

    public function testTimeoutDaUnMensajeQueNoAfirmaQueLaReversaNoOcurrio(): void
    {
        [$payment] = $this->pago();
        $this->refundService->method('refund')->willThrowException(
            new RefundException('Connection timed out', 0)
        );

        try {
            $this->method->refund($payment, 205.0);
            $this->fail('Se esperaba una LocalizedException');
        } catch (LocalizedException $e) {
            $this->assertStringNotContainsString('La reversa no se realizó', $e->getMessage());
            $this->assertStringContainsString('PUEDE haberse realizado', $e->getMessage());
            $this->assertStringContainsString('var/log/khipu.log', $e->getMessage());
        }
    }

    public function testPedidoSinPaymentIdDeKhipuNiSiquieraLlamaAKhipu(): void
    {
        [$payment] = $this->pago(null);

        $this->refundService->expects($this->never())->method('refund');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('no tiene un pago de Khipu asociado');

        $this->method->refund($payment, 205.0);
    }

    public function testSinPaymentIdEnAdditionalInformationCaeAlLastTransId(): void
    {
        $creditmemo = $this->createMock(Creditmemo::class);
        $creditmemo->method('getGrandTotal')->willReturn(205.0);

        $order = $this->createMock(Order::class);
        $order->method('getOrderCurrencyCode')->willReturn('CLP');
        $order->method('getIncrementId')->willReturn('000000123');

        $payment = $this->createMock(Payment::class);
        $payment->method('getOrder')->willReturn($order);
        $payment->method('getCreditmemo')->willReturn($creditmemo);
        $payment->method('getAdditionalInformation')->willReturn(null);
        $payment->method('getLastTransId')->willReturn('bdrxk4mn9wqz');

        $this->billeteraDevuelve(12000.0);
        $this->refundService->expects($this->once())
            ->method('refund')
            ->with('bdrxk4mn9wqz', 'partial', '205')
            ->willReturn($this->respuestaDeKhipu());

        $this->method->refund($payment, 205.0);
    }

    // ------------------------------------------------------------------
    // I-6 — contrastar la respuesta contra lo que se pidió
    // ------------------------------------------------------------------

    public function testRespuestaDeOtroPagoAbortaLaReversa(): void
    {
        [$payment, $order] = $this->pago();
        $this->refundService->method('refund')->willReturn(
            $this->respuestaDeKhipu(['payment_id' => 'OTRO12345678'])
        );

        // La evidencia de que la plata pudo haberse movido igual queda escrita.
        $this->khipuLogger->expects($this->once())->method('info');
        $this->khipuLogger->expects($this->once())->method('error');

        $payment->expects($this->never())->method('setTransactionId');
        $order->expects($this->never())->method('addCommentToStatusHistory');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('OTRO12345678');

        $this->method->refund($payment, 205.0);
    }

    public function testMontoReversadoDistintoDelPedidoAbortaLaReversa(): void
    {
        [$payment, $order] = $this->pago();
        $this->refundService->method('refund')->willReturn(
            $this->respuestaDeKhipu(['refunded_amount' => '100.0000'])
        );

        $this->khipuLogger->expects($this->once())->method('error');
        $payment->expects($this->never())->method('setTransactionId');
        $order->expects($this->never())->method('addCommentToStatusHistory');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('se pidió reversar 205 CLP y Khipu informa 100.0000');

        $this->method->refund($payment, 205.0);
    }

    /** Khipu devuelve 4 decimales fijos: "205.0000" y "205" son el mismo monto. */
    public function testLosCuatroDecimalesFijosDeKhipuNoCuentanComoDesajuste(): void
    {
        [$payment] = $this->pago();
        $this->refundService->method('refund')->willReturn($this->respuestaDeKhipu());
        $this->billeteraDevuelve(12000.0);

        $this->messageManager->expects($this->once())->method('addSuccessMessage');

        $this->method->refund($payment, 205.0);
    }

    // ------------------------------------------------------------------
    // I-5 / §8 — avisos
    // ------------------------------------------------------------------

    public function testSaldoInsuficienteDaAvisoAmarilloConLaUrlEnTextoPlano(): void
    {
        [$payment] = $this->pago();
        $this->refundService->method('refund')->willReturn($this->respuestaDeKhipu());
        $this->billeteraDevuelve(10.0, 'https://khipu.com/dashboard/bills');

        $this->messageManager->expects($this->never())->method('addSuccessMessage');
        $this->messageManager->expects($this->once())
            ->method('addWarningMessage')
            ->with($this->callback(static function ($m) {
                $texto = (string) $m;
                // Si saliera como <a href>, el renderer por defecto lo escaparía
                // y el admin vería el markup literal.
                return str_contains($texto, 'podría no alcanzar')
                    && str_contains($texto, 'https://khipu.com/dashboard/bills')
                    && !str_contains($texto, '<a ');
            }));

        $this->method->refund($payment, 205.0);
    }

    /** La plata ya se movió: un fallo consultando el saldo no puede revertirla. */
    public function testFalloConsultandoElSaldoNoPropagaYSeAsumeElAvisoVerde(): void
    {
        [$payment] = $this->pago();
        $this->refundService->method('refund')->willReturn($this->respuestaDeKhipu());
        $this->billeteraDevuelve(null);

        $this->khipuLogger->expects($this->once())->method('warning');
        $this->messageManager->expects($this->once())->method('addSuccessMessage');

        $this->method->refund($payment, 205.0);
    }

    // ------------------------------------------------------------------
    // Modo y medio obligatorio según la tabla de medios
    // ------------------------------------------------------------------

    private function fila(string $id, string $mode, string $title = 'Título'): array
    {
        return ['id' => $id, 'name' => $id, 'logo_url' => '', 'active' => true, 'title' => $title, 'mode' => $mode];
    }

    /** Deja activa solo esta fila: findActive() la devuelve si piden su id. */
    private function tablaCon(array $fila): void
    {
        $this->methodsTable->method('activeMethods')->willReturn([$fila]);
        $this->methodsTable->method('findActive')->willReturnCallback(
            static fn(string $id) => $id === $fila['id'] ? $fila : null
        );
    }

    public function testSimplificadaEmbebidaConLaCuentaQueLaTieneEsEmbebido(): void
    {
        $this->tablaCon($this->fila(PaymentMethods::SIMPLIFIED_TRANSFER, Simplified::MODE_EMBEDDED));
        $this->paymentMethods->method('hasMethod')->with('SIMPLIFIED_TRANSFER')->willReturn(true);

        $modo = $this->method->resolveMode('SIMPLIFIED_TRANSFER');

        $this->assertSame(Simplified::MODE_EMBEDDED, $modo);
        // Con el medio obligatorio el modal va directo a los bancos, sin «Pagar con QR».
        $this->assertSame(
            'SIMPLIFIED_TRANSFER',
            $this->method->mandatoryPaymentMethod('SIMPLIFIED_TRANSFER', Simplified::MODE_EMBEDDED)
        );
    }

    /** @dataProvider mediosQr */
    public function testQrEmbebidoConLaCuentaQueLoTieneAbreElModalConSuMedio(string $id): void
    {
        $this->tablaCon($this->fila($id, Simplified::MODE_EMBEDDED));
        $this->paymentMethods->expects($this->once())->method('hasMethod')->with($id)->willReturn(true);

        $modo = $this->method->resolveMode($id);

        $this->assertSame(Simplified::MODE_EMBEDDED, $modo);
        $this->assertSame($id, $this->method->mandatoryPaymentMethod($id, $modo));
    }

    /** @dataProvider mediosQr */
    public function testQrEmbebidoSinElMedioEnLaCuentaRedirigeSinRestriccion(string $id): void
    {
        $this->tablaCon($this->fila($id, Simplified::MODE_EMBEDDED));
        $this->paymentMethods->method('hasMethod')->willReturn(false);

        $modo = $this->method->resolveMode($id);

        $this->assertSame(Simplified::MODE_REDIRECT, $modo);
        $this->assertNull($this->method->mandatoryPaymentMethod($id, $modo));
    }

    /** @dataProvider mediosQr */
    public function testQrEnRedireccionRestringeYNoConsultaMedios(string $id): void
    {
        $this->tablaCon($this->fila($id, Simplified::MODE_REDIRECT));
        $this->paymentMethods->expects($this->never())->method('hasMethod');

        $modo = $this->method->resolveMode($id);

        $this->assertSame(Simplified::MODE_REDIRECT, $modo);
        $this->assertSame($id, $this->method->mandatoryPaymentMethod($id, $modo));
    }

    public static function mediosQr(): array
    {
        return ['LigoPay' => ['LIGOPAY'], 'NAVE' => ['NAVE']];
    }

    /**
     * La transferencia normal no está en Khipu Web (confirmado por Khipu):
     * redirige siempre, aunque la tabla guardada diga "embedded" (una tabla
     * guardada mientras esa fila tuvo switch), sin consultar la cuenta. Y el
     * cobro va sin medio obligatorio: con él, Khipu deja sin medios un cobro de
     * 500 PEN o menos.
     *
     * @dataProvider transferenciaNormal
     */
    public function testTransferenciaNormalSiempreRedirigeYNoRestringe(string $id, string $modoGuardado): void
    {
        $this->tablaCon($this->fila($id, $modoGuardado));
        $this->paymentMethods->expects($this->never())->method('hasMethod');

        $modo = $this->method->resolveMode($id);

        $this->assertSame(Simplified::MODE_REDIRECT, $modo);
        $this->assertNull($this->method->mandatoryPaymentMethod($id, $modo));
    }

    public static function transferenciaNormal(): array
    {
        return [
            'REGULAR_TRANSFER en redirección' => ['REGULAR_TRANSFER', Simplified::MODE_REDIRECT],
            'REGULAR_TRANSFER guardada como embedded' => ['REGULAR_TRANSFER', Simplified::MODE_EMBEDDED],
            'REGULAR en redirección' => ['REGULAR', Simplified::MODE_REDIRECT],
            'REGULAR guardada como embedded' => ['REGULAR', Simplified::MODE_EMBEDDED],
        ];
    }

    /** Como en 2.7.0: si la cuenta perdió la simplificada, redirige y no restringe. */
    public function testEmbebidaSinSimplificadaRedirigeSinRestriccion(): void
    {
        $this->tablaCon($this->fila(PaymentMethods::SIMPLIFIED_TRANSFER, Simplified::MODE_EMBEDDED));
        $this->paymentMethods->method('hasMethod')->willReturn(false);

        $this->assertSame(Simplified::MODE_REDIRECT, $this->method->resolveMode('SIMPLIFIED_TRANSFER'));
        $this->assertNull($this->method->mandatoryPaymentMethod('SIMPLIFIED_TRANSFER', Simplified::MODE_REDIRECT));
    }

    public function testSimplificadaEnRedireccionRestringeYNoConsultaMedios(): void
    {
        $this->tablaCon($this->fila(PaymentMethods::SIMPLIFIED_TRANSFER, Simplified::MODE_REDIRECT));
        $this->paymentMethods->expects($this->never())->method('hasMethod');

        $modo = $this->method->resolveMode('SIMPLIFIED_TRANSFER');

        $this->assertSame(Simplified::MODE_REDIRECT, $modo);
        $this->assertSame(
            'SIMPLIFIED_TRANSFER',
            $this->method->mandatoryPaymentMethod('SIMPLIFIED_TRANSFER', $modo)
        );
    }

    /**
     * Un medio que el plugin no conoce redirige con su id, diga lo que diga su
     * fila: no se sabe si Khipu Web lo atiende.
     *
     * @dataProvider modos
     */
    public function testMedioDesconocidoRedirigeRestringido(string $modoGuardado): void
    {
        $this->tablaCon($this->fila('YAPE', $modoGuardado, 'Yape'));
        $this->paymentMethods->expects($this->never())->method('hasMethod');

        $modo = $this->method->resolveMode('YAPE');

        $this->assertSame(Simplified::MODE_REDIRECT, $modo);
        $this->assertSame('YAPE', $this->method->mandatoryPaymentMethod('YAPE', $modo));
    }

    public static function modos(): array
    {
        return ['redirect' => [Simplified::MODE_REDIRECT], 'embedded' => [Simplified::MODE_EMBEDDED]];
    }

    private function embebidoDe270(?string $valor): void
    {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(
            static fn($path) => $path === 'payment/simplified/embedded_payment' ? $valor : null
        );
        $this->inyectar('_scopeConfig', $scopeConfig);
    }

    /** Pedido creado con 2.7.x o botón único sin tabla: simplificada sin restricción. */
    public function testSinMedioElegidoRedirigeSinRestriccion(): void
    {
        $this->embebidoDe270(null);
        $this->paymentMethods->expects($this->never())->method('hasSimplifiedTransfer');

        $modo = $this->method->resolveMode(null);

        $this->assertSame(Simplified::MODE_REDIRECT, $modo);
        $this->assertNull($this->method->mandatoryPaymentMethod(null, $modo));
    }

    /** Botón único: si en 2.7.x tenía el pago embebido encendido, lo conserva. */
    public function testSinTablaYEmbebidoEncendidoEn270AbreElModal(): void
    {
        $this->methodsTable->method('isConfigured')->willReturn(false);
        $this->embebidoDe270('1');
        $this->paymentMethods->method('hasSimplifiedTransfer')->willReturn(true);

        $modo = $this->method->resolveMode(null);

        $this->assertSame(Simplified::MODE_EMBEDDED, $modo);
        $this->assertNull($this->method->mandatoryPaymentMethod(null, $modo));
    }

    public function testSinTablaYEmbebidoEncendidoPeroSinSimplificadaRedirige(): void
    {
        $this->methodsTable->method('isConfigured')->willReturn(false);
        $this->embebidoDe270('1');
        $this->paymentMethods->method('hasSimplifiedTransfer')->willReturn(false);

        $this->assertSame(Simplified::MODE_REDIRECT, $this->method->resolveMode(null));
    }

    /** Con la tabla conectada, el switch viejo ya no manda: sin medio elegido se redirige. */
    public function testConTablaYSinMedioElegidoIgnoraElEmbebidoDe270(): void
    {
        $this->methodsTable->method('isConfigured')->willReturn(true);
        $this->embebidoDe270('1');
        $this->paymentMethods->expects($this->never())->method('hasSimplifiedTransfer');

        $this->assertSame(Simplified::MODE_REDIRECT, $this->method->resolveMode(null));
    }

    public function testMedioQueYaNoEstaActivoRedirigeSinRestriccion(): void
    {
        $this->methodsTable->method('activeMethods')->willReturn([]);
        $this->methodsTable->method('findActive')->willReturn(null);
        $this->paymentMethods->expects($this->never())->method('hasMethod');

        $modo = $this->method->resolveMode('LIGOPAY');

        $this->assertSame(Simplified::MODE_REDIRECT, $modo);
        $this->assertNull($this->method->mandatoryPaymentMethod('LIGOPAY', $modo));
    }

    // ------------------------------------------------------------------
    // buildPaymentResponse()
    // ------------------------------------------------------------------

    /**
     * @return array{0: Order&MockObject, 1: Payment&MockObject}
     */
    private function ordenConPago(): array
    {
        $payment = $this->createMock(Payment::class);
        $order = $this->createMock(Order::class);
        $order->method('getPayment')->willReturn($payment);

        return [$order, $payment];
    }

    // ------------------------------------------------------------------
    // Reutilizar el cobro existente (doble clic, recarga, reintento)
    // ------------------------------------------------------------------

    /** Pedido que ya tiene un cobro en Khipu. */
    private function ordenConCobroPrevio(?string $paymentId = 'hwfx0sgbgcbt'): array
    {
        [$order, $payment] = $this->ordenConPago();
        $payment->method('getAdditionalInformation')->willReturnCallback(
            static fn($key) => $key === 'khipu_payment_id' ? $paymentId : null
        );
        $urlBuilder = $this->createMock(\Magento\Framework\UrlInterface::class);
        $urlBuilder->method('getUrl')->willReturnCallback(static fn($ruta) => 'https://tienda/' . $ruta);
        $this->inyectar('urlBuilder', $urlBuilder);

        return [$order, $payment];
    }

    private function cobroEnKhipu(string $status, string $expira = '2099-01-01T00:00:00Z'): \stdClass
    {
        return (object) [
            'payment_id' => 'hwfx0sgbgcbt',
            'status' => $status,
            'expires_date' => $expira,
            'payment_url' => 'https://khipu.com/payment/info/hwfx0sgbgcbt',
            'transfer_url' => 'https://khipu.com/payment/manual/hwfx0sgbgcbt',
        ];
    }

    public function testSinCobroPrevioSeCreaUnoNuevo(): void
    {
        [$order] = $this->ordenConCobroPrevio(null);
        $this->refundService->expects($this->never())->method('getPayment');

        $this->assertNull($this->method->existingPaymentResponse($order, Simplified::MODE_REDIRECT));
    }

    public function testCobroPendienteVigenteSeReutilizaSinCrearOtro(): void
    {
        [$order, $payment] = $this->ordenConCobroPrevio();
        $this->refundService->expects($this->once())->method('getPayment')
            ->with('hwfx0sgbgcbt')->willReturn($this->cobroEnKhipu('pending'));
        // No se genera un token nuevo: solo se vuelve a guardar el mismo id de cobro.
        $payment->expects($this->once())->method('setAdditionalInformation')
            ->with('khipu_payment_id', 'hwfx0sgbgcbt');

        $this->assertSame([
            'status' => true,
            'payment_url' => 'https://khipu.com/payment/info/hwfx0sgbgcbt',
            'payment_id' => 'hwfx0sgbgcbt',
            'mode' => Simplified::MODE_EMBEDDED,
        ], $this->method->existingPaymentResponse($order, Simplified::MODE_EMBEDDED));
    }

    public function testCobroPendienteVencidoSeReemplaza(): void
    {
        [$order] = $this->ordenConCobroPrevio();
        $this->refundService->method('getPayment')
            ->willReturn($this->cobroEnKhipu('pending', '2020-01-01T00:00:00Z'));

        $this->assertNull($this->method->existingPaymentResponse($order, Simplified::MODE_REDIRECT));
    }

    /**
     * @dataProvider estadosPagados
     */
    public function testCobroYaPagadoVaALaPaginaDeExitoSinCrearOtro(string $status): void
    {
        [$order] = $this->ordenConCobroPrevio();
        $this->refundService->method('getPayment')->willReturn($this->cobroEnKhipu($status));

        $this->assertSame([
            'status' => true,
            'payment_url' => 'https://tienda/checkout/onepage/success',
            'payment_id' => 'hwfx0sgbgcbt',
            'mode' => Simplified::MODE_REDIRECT,
        ], $this->method->existingPaymentResponse($order, Simplified::MODE_EMBEDDED));
    }

    public static function estadosPagados(): array
    {
        return ['verificando' => ['verifying'], 'pagado' => ['done']];
    }

    /**
     * Un cobro borrado sigue respondiendo 200, con status "deleted" (no está en
     * la documentación de la API; visto en Khipu real el 2026-10-23).
     */
    public function testCobroBorradoSeReemplaza(): void
    {
        [$order] = $this->ordenConCobroPrevio();
        $this->refundService->method('getPayment')->willReturn($this->cobroEnKhipu('deleted'));

        $this->assertNull($this->method->existingPaymentResponse($order, Simplified::MODE_REDIRECT));
    }

    /**
     * No se sabe si el cobro sigue vivo: crear otro podría duplicar. El 429 antes
     * caía en "crear otro". El 403 es API key rechazada (confirmado por Khipu), no
     * cobro ajeno; Khipu no responde 401, se prueba igual por si acaso.
     *
     * @dataProvider respuestasQueNoDicenNada
     */
    public function testSiNoSeSabeElEstadoDelCobroNoSeCreaOtro(int $codigo): void
    {
        [$order, $payment] = $this->ordenConCobroPrevio();
        $this->refundService->method('getPayment')->willThrowException(
            new RefundException('error', $codigo, '{"status":' . $codigo . ',"message":"error"}')
        );
        $order->expects($this->never())->method('addCommentToStatusHistory');
        $payment->expects($this->never())->method('unsAdditionalInformation');
        $payment->expects($this->never())->method('setAdditionalInformation');

        $respuesta = $this->method->existingPaymentResponse($order, Simplified::MODE_REDIRECT);

        $this->assertSame([
            'reason' => 'No pudimos confirmar el estado de tu pago en Khipu. Intenta nuevamente en unos segundos.',
            'status' => false,
        ], $respuesta);
    }

    public static function respuestasQueNoDicenNada(): array
    {
        return [
            '401' => [401],
            '403' => [403],
            '404: no dice nada del cobro (antes se leía como inexistente)' => [404],
            '429' => [429],
            '500' => [500],
            '503' => [503],
            'sin respuesta' => [0],
            '200 sin los campos de un cobro' => [200],
        ];
    }

    /** Sin respuesta de Khipu no se sabe si el cobro sigue vivo: crear otro podría duplicar. */
    public function testSiKhipuNoRespondeNoSeCreaOtroYSePideReintentar(): void
    {
        [$order] = $this->ordenConCobroPrevio();
        $this->refundService->method('getPayment')
            ->willThrowException(new RefundException('timeout', 0));
        $this->khipuLogger->expects($this->once())->method('warning');

        $respuesta = $this->method->existingPaymentResponse($order, Simplified::MODE_REDIRECT);

        $this->assertFalse($respuesta['status']);
        $this->assertSame(
            'No pudimos confirmar el estado de tu pago en Khipu. Intenta nuevamente en unos segundos.',
            $respuesta['reason']
        );
    }

    public function testBuildPaymentResponseGuardaElIdDelPagoYDevuelveElModo(): void
    {
        [$order, $payment] = $this->ordenConPago();

        $payment->expects($this->once())
            ->method('setAdditionalInformation')
            ->with('khipu_payment_id', 'cqnt0m9cj1io');
        $payment->expects($this->once())->method('save');

        $respuesta = $this->method->buildPaymentResponse($order, [
            'payment_id' => 'cqnt0m9cj1io',
            'payment_url' => 'https://khipu.com/payment/info/cqnt0m9cj1io',
            'simplified_transfer_url' => 'https://app.khipu.com/payment/simplified/cqnt0m9cj1io',
        ], Simplified::MODE_EMBEDDED);

        $this->assertSame([
            'status' => true,
            'payment_url' => 'https://khipu.com/payment/info/cqnt0m9cj1io',
            'payment_id' => 'cqnt0m9cj1io',
            'mode' => Simplified::MODE_EMBEDDED,
        ], $respuesta);
    }

    public function testBuildPaymentResponseSinPaymentUrlUsaLaSiguienteUrl(): void
    {
        [$order] = $this->ordenConPago();

        $respuesta = $this->method->buildPaymentResponse($order, [
            'payment_id' => 'cqnt0m9cj1io',
            'transfer_url' => 'https://khipu.com/payment/manual/cqnt0m9cj1io',
        ], Simplified::MODE_REDIRECT);

        $this->assertTrue($respuesta['status']);
        $this->assertSame('https://khipu.com/payment/manual/cqnt0m9cj1io', $respuesta['payment_url']);
        $this->assertSame(Simplified::MODE_REDIRECT, $respuesta['mode']);
    }

    /** La transferencia normal se crea sin medio obligatorio: va a su URL propia. */
    public function testBuildPaymentResponseDeLaTransferenciaNormalUsaTransferUrl(): void
    {
        [$order, $payment] = $this->ordenConPago();
        $payment->method('getAdditionalInformation')->willReturnCallback(
            static fn($key) => $key === Simplified::INFO_METHOD ? 'REGULAR_TRANSFER' : null
        );

        $respuesta = $this->method->buildPaymentResponse($order, [
            'payment_id' => 'cqnt0m9cj1io',
            'payment_url' => 'https://khipu.com/payment/info/cqnt0m9cj1io',
            'transfer_url' => 'https://khipu.com/payment/manual/cqnt0m9cj1io',
            'ligopay_url' => 'https://khipu.com/payment/ligopay/cqnt0m9cj1io',
        ], Simplified::MODE_REDIRECT);

        $this->assertSame('https://khipu.com/payment/manual/cqnt0m9cj1io', $respuesta['payment_url']);
    }

    /** En embebido esa URL es el respaldo si el modal no puede atender el pago. */
    public function testBuildPaymentResponseEmbebidoLlevaLaUrlDelMedioComoRespaldo(): void
    {
        [$order, $payment] = $this->ordenConPago();
        $payment->method('getAdditionalInformation')->willReturnCallback(
            static fn($key) => $key === Simplified::INFO_METHOD ? 'LIGOPAY' : null
        );

        $respuesta = $this->method->buildPaymentResponse($order, [
            'payment_id' => 'cqnt0m9cj1io',
            'payment_url' => 'https://khipu.com/payment/info/cqnt0m9cj1io',
            'ligopay_url' => 'https://khipu.com/payment/ligopay/cqnt0m9cj1io',
            'transfer_url' => 'https://khipu.com/payment/manual/cqnt0m9cj1io',
        ], Simplified::MODE_EMBEDDED);

        $this->assertSame([
            'status' => true,
            'payment_url' => 'https://khipu.com/payment/info/cqnt0m9cj1io',
            'payment_id' => 'cqnt0m9cj1io',
            'mode' => Simplified::MODE_EMBEDDED,
        ], $respuesta);
    }

    public function testBuildPaymentResponseDeLaTransferenciaNormalSinTransferUrlUsaPaymentUrl(): void
    {
        [$order, $payment] = $this->ordenConPago();
        $payment->method('getAdditionalInformation')->willReturnCallback(
            static fn($key) => $key === Simplified::INFO_METHOD ? 'REGULAR_TRANSFER' : null
        );

        $respuesta = $this->method->buildPaymentResponse($order, [
            'payment_id' => 'cqnt0m9cj1io',
            'payment_url' => 'https://khipu.com/payment/info/cqnt0m9cj1io',
        ], Simplified::MODE_REDIRECT);

        $this->assertSame('https://khipu.com/payment/info/cqnt0m9cj1io', $respuesta['payment_url']);
    }

    /** Los demás medios siguen yendo a payment_url, que con el medio obligatorio muestra solo ese medio. */
    public function testBuildPaymentResponseDeLigoPayUsaPaymentUrlAunqueVengaTransferUrl(): void
    {
        [$order, $payment] = $this->ordenConPago();
        $payment->method('getAdditionalInformation')->willReturnCallback(
            static fn($key) => $key === Simplified::INFO_METHOD ? 'LIGOPAY' : null
        );

        $respuesta = $this->method->buildPaymentResponse($order, [
            'payment_id' => 'cqnt0m9cj1io',
            'payment_url' => 'https://khipu.com/payment/info/cqnt0m9cj1io',
            'transfer_url' => 'https://khipu.com/payment/manual/cqnt0m9cj1io',
            'ligopay_url' => 'https://khipu.com/payment/ligopay/cqnt0m9cj1io',
        ], Simplified::MODE_REDIRECT);

        $this->assertSame('https://khipu.com/payment/info/cqnt0m9cj1io', $respuesta['payment_url']);
    }

    public function testBuildPaymentResponseSinNingunaUrlEsError(): void
    {
        [$order, $payment] = $this->ordenConPago();

        // El cobro existe en Khipu aunque no haya URL: se guarda igual para poder borrarlo.
        $payment->expects($this->once())
            ->method('setAdditionalInformation')
            ->with('khipu_payment_id', 'cqnt0m9cj1io');

        $respuesta = $this->method->buildPaymentResponse(
            $order,
            ['payment_id' => 'cqnt0m9cj1io'],
            Simplified::MODE_EMBEDDED
        );

        $this->assertSame(
            ['reason' => 'Khipu no devolvió una URL de pago.', 'status' => false],
            $respuesta
        );
    }

    // ------------------------------------------------------------------
    // assignData() / isAvailable() / código
    // ------------------------------------------------------------------

    private function infoInstance(): Payment&MockObject
    {
        $this->inyectar('_eventManager', $this->createMock(EventManagerInterface::class));
        $info = $this->createMock(Payment::class);
        $this->method->setInfoInstance($info);

        return $info;
    }

    private function datosDelCheckout(array $additionalData): DataObject
    {
        return new DataObject([PaymentInterface::KEY_ADDITIONAL_DATA => $additionalData]);
    }

    public function testAssignDataGuardaMedioYTitulo(): void
    {
        $this->tablaCon($this->fila('LIGOPAY', Simplified::MODE_REDIRECT, 'QR'));
        $info = $this->infoInstance();

        $guardado = [];
        $info->method('setAdditionalInformation')->willReturnCallback(
            function ($clave, $valor) use (&$guardado, $info) {
                $guardado[$clave] = $valor;
                return $info;
            }
        );

        $this->method->assignData($this->datosDelCheckout(['khipu_payment_method' => 'LIGOPAY']));

        $this->assertSame(
            ['khipu_payment_method' => 'LIGOPAY', 'khipu_payment_method_title' => 'QR'],
            $guardado
        );
    }

    public function testAssignDataRechazaUnMedioNoActivo(): void
    {
        $this->methodsTable->method('findActive')->willReturn(null);
        $info = $this->infoInstance();
        $info->expects($this->never())->method('setAdditionalInformation');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage(
            'El medio de pago de Khipu elegido ya no está disponible. Recarga la página e intenta de nuevo.'
        );

        $this->method->assignData($this->datosDelCheckout(['khipu_payment_method' => 'LIGOPAY']));
    }

    /** Checkouts por REST o GraphQL que no mandan el medio: cobro sin restricción, como en 2.7.0. */
    public function testAssignDataSinMedioNoFallaYNoRestringe(): void
    {
        $this->tablaCon($this->fila('LIGOPAY', Simplified::MODE_REDIRECT, 'QR'));
        $info = $this->infoInstance();
        $info->expects($this->never())->method('setAdditionalInformation');

        $this->method->assignData($this->datosDelCheckout([]));
    }

    /** Recién actualizado, sin traer los medios de la cuenta: botón único como en 2.7.0. */
    public function testSinTablaConectadaKhipuSigueEnElCheckout(): void
    {
        $this->methodsTable->method('isConfigured')->willReturn(false);
        $this->methodsTable->method('activeMethods')->willReturn([]);

        $this->assertTrue($this->method->isOfferedInCheckout());
    }

    public function testConTablaYTodosLosMediosApagadosNoSeMuestra(): void
    {
        $this->methodsTable->method('isConfigured')->willReturn(true);
        $this->methodsTable->method('activeMethods')->willReturn([]);

        $this->assertFalse($this->method->isOfferedInCheckout());
    }

    public function testConTablaYUnMedioActivoSeMuestra(): void
    {
        $this->methodsTable->method('isConfigured')->willReturn(true);
        $this->tablaCon($this->fila('LIGOPAY', Simplified::MODE_REDIRECT));

        $this->assertTrue($this->method->isOfferedInCheckout());
    }

    // ------------------------------------------------------------------
    // Rangos en soles: LigoPay hasta 500, transferencia normal sobre 500
    // (PaymentMethods::limitOf)
    // ------------------------------------------------------------------

    /** scopeConfig que responde $valores por ruta (y null al resto). */
    private function configuracion(array $valores = []): void
    {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(
            static fn($path) => $valores[$path] ?? null
        );
        $this->inyectar('_scopeConfig', $scopeConfig);
    }

    private function direccionDePeru(): \Magento\Sales\Model\Order\Address&MockObject
    {
        $direccion = $this->createMock(\Magento\Sales\Model\Order\Address::class);
        $direccion->method('getCountryId')->willReturn('PE');

        return $direccion;
    }

    /** Pago de un pedido: validate() corre así al crear el pedido. */
    private function pagoDePedido(?string $medio, string $moneda, float $total, ?string $titulo = 'LigoPay'): void
    {
        $this->configuracion();

        $order = $this->createMock(Order::class);
        $order->method('getBillingAddress')->willReturn($this->direccionDePeru());
        $order->method('getOrderCurrencyCode')->willReturn($moneda);
        $order->method('getGrandTotal')->willReturn($total);

        $info = $this->createMock(Payment::class);
        $info->method('getOrder')->willReturn($order);
        $info->method('getAdditionalInformation')->willReturnCallback(
            static fn($key = null) => [
                Simplified::INFO_METHOD => $medio,
                Simplified::INFO_METHOD_TITLE => $titulo,
            ][$key] ?? null
        );
        $this->method->setInfoInstance($info);
    }

    /** @dataProvider totalesQuePasan */
    public function testValidateAceptaElMedioDentroDeSuTope(?string $medio, string $moneda, float $total): void
    {
        $this->pagoDePedido($medio, $moneda, $total);

        $this->assertSame($this->method, $this->method->validate());
    }

    public static function totalesQuePasan(): array
    {
        return [
            'LigoPay con 500,00 PEN exactos' => ['LIGOPAY', 'PEN', 500.00],
            'LigoPay con 499,99 PEN' => ['LIGOPAY', 'PEN', 499.99],
            'LigoPay bajo el tope' => ['LIGOPAY', 'PEN', 1.00],
            'LigoPay en otra moneda no tiene tope' => ['LIGOPAY', 'USD', 900.00],
            'transferencia normal sobre 500 PEN' => ['REGULAR_TRANSFER', 'PEN', 900.00],
            'transferencia normal con 500,01 PEN' => ['REGULAR_TRANSFER', 'PEN', 500.01],
            'transferencia normal en CLP a cualquier monto' => ['REGULAR_TRANSFER', 'CLP', 300.00],
            'transferencia normal en ARS a cualquier monto' => ['REGULAR_TRANSFER', 'ARS', 300.00],
            'simplificada bajo 500 PEN' => ['SIMPLIFIED_TRANSFER', 'PEN', 300.00],
            'simplificada sobre 500 PEN' => ['SIMPLIFIED_TRANSFER', 'PEN', 900.00],
            'NAVE no tiene tope' => ['NAVE', 'ARS', 900000.00],
            'sin medio elegido y sin tabla (botón único)' => [null, 'PEN', 900.00],
        ];
    }

    /**
     * Con tabla y sin medio (REST o GraphQL que no lo mandan): antes el cobro iba
     * sin restricción y se podía pagar con un medio que el comercio apagó. Si
     * un solo medio activo sirve para el total, se usa ese.
     */
    public function testValidateSinMedioConTablaUsaElUnicoMedioQueSirve(): void
    {
        $this->pagoDePedido(null, 'PEN', 100.00);
        $this->methodsTable->method('isConfigured')->willReturn(true);
        $this->methodsTable->method('activeMethods')->willReturn([
            $this->fila('LIGOPAY', Simplified::MODE_EMBEDDED, 'QR'),
            $this->fila('REGULAR_TRANSFER', Simplified::MODE_REDIRECT, 'Transferencia'),
        ]);
        $guardado = [];
        $this->method->getInfoInstance()->method('setAdditionalInformation')->willReturnCallback(
            function ($clave, $valor) use (&$guardado) {
                $guardado[$clave] = $valor;
            }
        );

        $this->method->validate();

        $this->assertSame([Simplified::INFO_METHOD => 'LIGOPAY', Simplified::INFO_METHOD_TITLE => 'QR'], $guardado);
    }

    public static function sinMedioConTablaQueNoSePuedeElegir(): array
    {
        return [
            'dos medios sirven' => [['SIMPLIFIED_TRANSFER', 'LIGOPAY'], 100.00],
            'ninguno sirve para el total' => [['LIGOPAY'], 900.00],
            'todos apagados' => [[], 100.00],
        ];
    }

    /** @dataProvider sinMedioConTablaQueNoSePuedeElegir */
    public function testValidateSinMedioConTablaPideElegir(array $activos, float $total): void
    {
        $this->pagoDePedido(null, 'PEN', $total);
        $this->methodsTable->method('isConfigured')->willReturn(true);
        $this->methodsTable->method('activeMethods')->willReturn(
            array_map(fn($id) => $this->fila($id, Simplified::MODE_EMBEDDED), $activos)
        );
        $this->method->getInfoInstance()->expects($this->never())->method('setAdditionalInformation');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Elige un medio de pago de Khipu.');

        $this->method->validate();
    }

    public function testValidateRechazaLigoPaySobreElTope(): void
    {
        $this->pagoDePedido('LIGOPAY', 'PEN', 500.01);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('LigoPay solo permite pagos de hasta 500 PEN. Elige otro medio de pago.');

        $this->method->validate();
    }

    /** @dataProvider normalCon500OMenos */
    public function testValidateRechazaLaTransferenciaNormalCon500OMenos(float $total): void
    {
        $this->pagoDePedido('REGULAR_TRANSFER', 'PEN', $total, 'Transferencia normal');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Transferencia normal solo permite pagos de más de 500 PEN. Elige otro medio de pago.');

        $this->method->validate();
    }

    public static function normalCon500OMenos(): array
    {
        return ['500,00 exactos' => [500.00], '499,99' => [499.99], '300' => [300.00]];
    }

    /**
     * Borde confirmado por Khipu (LigoPay ≤ 500, normal > 500). Si alguna vez cambia a
     * «manual ≥ 500, Ligo < 500», los mensajes tienen que seguir diciendo la verdad.
     *
     * @dataProvider mensajesPorBorde
     */
    public function testElMensajeNombraElBordeQueNoSeCumplio(array $rango, float $total, string $esperado): void
    {
        $metodo = new \ReflectionMethod(Simplified::class, 'fueraDeRango');
        $metodo->setAccessible(true);

        $this->assertSame($esperado, (string) $metodo->invoke($this->method, 'Medio', $rango, $total));
    }

    public static function mensajesPorBorde(): array
    {
        $min = fn(bool $inclusivo) => ['currency' => 'PEN', 'min' => 500, 'min_inclusive' => $inclusivo, 'max' => null, 'max_inclusive' => true];
        $max = fn(bool $inclusivo) => ['currency' => 'PEN', 'min' => null, 'min_inclusive' => true, 'max' => 500, 'max_inclusive' => $inclusivo];
        $fin = ' 500 PEN. Elige otro medio de pago.';

        return [
            'mínimo exclusivo (hoy)' => [$min(false), 500.00, 'Medio solo permite pagos de más de' . $fin],
            'mínimo inclusivo (borde alternativo)' => [$min(true), 499.99, 'Medio solo permite pagos desde' . $fin],
            'máximo inclusivo (hoy)' => [$max(true), 500.01, 'Medio solo permite pagos de hasta' . $fin],
            'máximo exclusivo (borde alternativo)' => [$max(false), 500.00, 'Medio solo permite pagos de menos de' . $fin],
        ];
    }

    public function testValidateSinTituloGuardadoNombraElMedioPorSuId(): void
    {
        $this->pagoDePedido('LIGOPAY', 'PEN', 800.00, null);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('LIGOPAY solo permite pagos de hasta 500 PEN. Elige otro medio de pago.');

        $this->method->validate();
    }

    /** Carro con ese total y moneda (getGrandTotal y getQuoteCurrencyCode son métodos mágicos de Quote). */
    private function carro(string $moneda, float $total): \Magento\Quote\Model\Quote&MockObject
    {
        $direccion = $this->createMock(\Magento\Quote\Model\Quote\Address::class);
        $direccion->method('getCountryId')->willReturn('PE');

        $quote = $this->getMockBuilder(\Magento\Quote\Model\Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getBillingAddress', 'getStoreId'])
            ->addMethods(['getQuoteCurrencyCode', 'getGrandTotal'])
            ->getMock();
        $quote->method('getBillingAddress')->willReturn($direccion);
        $quote->method('getStoreId')->willReturn(1);
        $quote->method('getQuoteCurrencyCode')->willReturn($moneda);
        $quote->method('getGrandTotal')->willReturn($total);

        return $quote;
    }

    /** Al fijar el medio en el carro (antes de que exista el pedido) la regla es la misma. */
    public function testValidateEnElCarroRechazaLigoPaySobreElTope(): void
    {
        $this->configuracion();
        $info = $this->createMock(\Magento\Quote\Model\Quote\Payment::class);
        $info->method('getQuote')->willReturn($this->carro('PEN', 620.50));
        $info->method('getAdditionalInformation')->willReturnCallback(
            static fn($key = null) => $key === Simplified::INFO_METHOD ? 'LIGOPAY' : null
        );
        $this->method->setInfoInstance($info);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('LIGOPAY solo permite pagos de hasta 500 PEN. Elige otro medio de pago.');

        $this->method->validate();
    }

    /** Deja el método activo y con estas filas activas en la tabla conectada. */
    private function checkoutCon(array $filas): void
    {
        $this->configuracion(['payment/simplified/active' => '1']);
        $this->inyectar('_eventManager', $this->createMock(EventManagerInterface::class));
        $this->methodsTable->method('isConfigured')->willReturn(true);
        $this->methodsTable->method('activeMethods')->willReturn($filas);
    }

    public function testSoloLigoPayActivoYCarroSobreElTopeOcultaKhipu(): void
    {
        $this->checkoutCon([$this->fila('LIGOPAY', Simplified::MODE_REDIRECT)]);

        $this->assertFalse($this->method->isAvailable($this->carro('PEN', 500.01)));
    }

    public function testSoloLigoPayActivoYCarroEnElTopeMuestraKhipu(): void
    {
        $this->checkoutCon([$this->fila('LIGOPAY', Simplified::MODE_REDIRECT)]);

        $this->assertTrue($this->method->isAvailable($this->carro('PEN', 500.00)));
    }

    public function testSoloTransferenciaNormalYCarroDe500OMenosOcultaKhipu(): void
    {
        $this->checkoutCon([$this->fila('REGULAR_TRANSFER', Simplified::MODE_REDIRECT)]);

        $this->assertFalse($this->method->isAvailable($this->carro('PEN', 500.00)));
    }

    public function testSoloTransferenciaNormalYCarroSobre500MuestraKhipu(): void
    {
        $this->checkoutCon([$this->fila('REGULAR_TRANSFER', Simplified::MODE_REDIRECT)]);

        $this->assertTrue($this->method->isAvailable($this->carro('PEN', 500.01)));
    }

    public function testSoloTransferenciaNormalEnClpNoTieneCorte(): void
    {
        $this->checkoutCon([$this->fila('REGULAR_TRANSFER', Simplified::MODE_REDIRECT)]);

        $this->assertTrue($this->method->isAvailable($this->carro('CLP', 300.00)));
    }

    /** Cuenta simplificada + manual (sin LigoPay), con 300 PEN queda la simplificada. */
    public function testSimplificadaYNormalCon300PenMuestraKhipu(): void
    {
        $this->checkoutCon([
            $this->fila('SIMPLIFIED_TRANSFER', Simplified::MODE_EMBEDDED),
            $this->fila('REGULAR_TRANSFER', Simplified::MODE_REDIRECT),
        ]);

        $this->assertTrue($this->method->isAvailable($this->carro('PEN', 300.00)));
    }

    public function testCarroSobreElTopeConOtroMedioActivoMuestraKhipu(): void
    {
        $this->checkoutCon([
            $this->fila('LIGOPAY', Simplified::MODE_REDIRECT),
            $this->fila('REGULAR_TRANSFER', Simplified::MODE_REDIRECT),
        ]);

        $this->assertTrue($this->method->isAvailable($this->carro('PEN', 900.00)));
    }

    /** Botón único de 2.7.x: no hay medio elegido ni tope que aplicar. */
    public function testSinTablaElTopeNoOcultaKhipu(): void
    {
        $this->configuracion(['payment/simplified/active' => '1']);
        $this->inyectar('_eventManager', $this->createMock(EventManagerInterface::class));
        $this->methodsTable->method('isConfigured')->willReturn(false);
        $this->methodsTable->method('activeMethods')->willReturn([]);

        $this->assertTrue($this->method->isAvailable($this->carro('PEN', 900.00)));
    }

    public function testElCodigoDelMetodoSigueSiendoSimplified(): void
    {
        $this->assertSame('simplified', $this->method->getCode());
    }

    public function testLaInformacionDelPagoSeMuestraConElBloqueDeKhipu(): void
    {
        $this->assertSame(\Khipu\Payment\Block\Info::class, $this->method->getInfoBlockType());
    }

    /** Token del cobro: mismo formato de siempre (32 hex en minúscula), de random_bytes. */
    public function testNuevoTokenTiene32HexYNoSeRepite(): void
    {
        $tokens = [];
        for ($i = 0; $i < 1000; $i++) {
            $token = Simplified::nuevoToken();
            $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $token);
            $tokens[$token] = true;
        }

        $this->assertCount(1000, $tokens);
    }

    /** Cuerpo de un método de Simplified, tal como está en el archivo. */
    private function cuerpoDe(string $metodo): string
    {
        $r = new \ReflectionMethod(Simplified::class, $metodo);
        $lineas = file((string) $r->getFileName());

        return implode('', array_slice($lineas, $r->getStartLine() - 1, $r->getEndLine() - $r->getStartLine() + 1));
    }

    /**
     * El token sale de random_bytes (el formato no distingue un generador débil,
     * así que se revisa el código), y getKhipuRequest lo usa en vez de uno propio.
     */
    public function testElTokenUsaUnGeneradorCriptografico(): void
    {
        $this->assertStringContainsString('random_bytes(16)', $this->cuerpoDe('nuevoToken'));
        $cobro = $this->cuerpoDe('getKhipuRequest');
        $this->assertStringContainsString('$token = self::nuevoToken();', $cobro);
        $this->assertDoesNotMatchRegularExpression('/\\b(mt_)?rand\\(|md5\\(|uniqid\\(/', $cobro);
    }

    /** API Key rechazada: Khipu no se ofrece, aunque haya medios activos que sirvan. */
    public function testConLaApiKeyRechazadaKhipuNoSeOfrece(): void
    {
        $this->checkoutCon([$this->fila('SIMPLIFIED_TRANSFER', Simplified::MODE_EMBEDDED)]);
        $this->credentialState->method('isApiKeyRejected')->willReturn(true);

        $this->assertFalse($this->method->isAvailable($this->carro('PEN', 100)));
    }

    /**
     * La marca es de las credenciales del alcance por defecto: una tienda que
     * cobra con otra API Key (la de su sitio web) sigue ofreciendo Khipu, y
     * una que cobra con la marcada, no.
     *
     * @dataProvider tiendasConApiKeyPropia
     */
    public function testLaMarcaSoloApagaALaTiendaQueCobraConEsaApiKey(bool $esLaMarcada, bool $seOfrece): void
    {
        $this->checkoutCon([$this->fila('SIMPLIFIED_TRANSFER', Simplified::MODE_EMBEDDED)]);
        $this->configuracion([
            'payment/simplified/active' => '1',
            'payment/simplified/api_key' => 'KEY-DEL-SITIO',
            'payment/simplified/merchant_id' => '505127',
        ]);
        $this->credentialState->method('isApiKeyRejected')->willReturn(true);
        $this->credentialState->expects($this->once())->method('isApiKeyRejectedFor')
            ->with('505127', 'KEY-DEL-SITIO')->willReturn($esLaMarcada);

        $this->assertSame($seOfrece, $this->method->isAvailable($this->carro('PEN', 100)));
    }

    public static function tiendasConApiKeyPropia(): array
    {
        return ['cobra con otra API Key' => [false, true], 'cobra con la marcada' => [true, false]];
    }

    /**
     * Lo mismo con la huella real, sin simular la comparación: la marca es del
     * par Merchant_ID + API Key del alcance por defecto, y cada tienda se
     * compara con el par con que cobra.
     *
     * @dataProvider paresConQueCobraLaTienda
     */
    public function testLaMarcaSeComparaConElParConQueCobraLaTienda(
        string $merchantId,
        string $apiKey,
        bool $seOfrece
    ): void {
        $this->checkoutCon([$this->fila('SIMPLIFIED_TRANSFER', Simplified::MODE_EMBEDDED)]);
        $this->configuracion([
            'payment/simplified/active' => '1',
            'payment/simplified/api_key' => $apiKey,
            'payment/simplified/merchant_id' => $merchantId,
        ]);
        $this->inyectar('credentialState', $this->estadoConElParPorDefectoMarcado('505127', 'KEY-DEFAULT'));

        $this->assertSame($seOfrece, $this->method->isAvailable($this->carro('PEN', 100)));
    }

    public static function paresConQueCobraLaTienda(): array
    {
        return [
            'hereda el par por defecto: se apaga' => ['505127', 'KEY-DEFAULT', false],
            'API Key propia: sigue ofreciendo' => ['505127', 'KEY-DEL-SITIO', true],
            // Comportamiento actual: con otro Merchant_ID la huella no calza,
            // aunque la API Key sea la marcada.
            'solo cambia el Merchant_ID: sigue ofreciendo' => ['999999', 'KEY-DEFAULT', true],
        ];
    }

    /** CredentialState real, con la marca puesta para el par del alcance por defecto. */
    private function estadoConElParPorDefectoMarcado(string $merchantId, string $apiKey): CredentialState
    {
        $marca = ['ts' => 1, 'code' => 403, 'endpoint' => 'POST /v3/payments',
            'fp' => CredentialState::fingerprint($merchantId, $apiKey)];
        $flags = $this->createMock(\Magento\Framework\FlagManager::class);
        $flags->method('getFlagData')->willReturnCallback(
            static fn($codigo) => $codigo === CredentialState::API_KEY_FLAG ? $marca : null
        );
        $flags->expects($this->never())->method('deleteFlag');
        $porDefecto = $this->createMock(ScopeConfigInterface::class);
        $porDefecto->method('getValue')->willReturnCallback(static fn($path) => [
            'payment/simplified/merchant_id' => $merchantId,
            'payment/simplified/api_key' => $apiKey,
        ][$path] ?? null);

        return new CredentialState(
            $flags,
            $porDefecto,
            $this->createMock(\Magento\Framework\Notification\NotifierInterface::class),
            $this->createMock(\Magento\Framework\Lock\LockManagerInterface::class),
            $this->createMock(\Khipu\Payment\Model\Credentials\RejectionMailer::class),
            $this->createMock(LoggerInterface::class)
        );
    }

    /** Sin tabla (botón único) también se oculta. */
    public function testConLaApiKeyRechazadaYSinTablaKhipuNoSeOfrece(): void
    {
        $this->configuracion(['payment/simplified/active' => '1']);
        $this->inyectar('_eventManager', $this->createMock(EventManagerInterface::class));
        $this->methodsTable->method('isConfigured')->willReturn(false);
        $this->credentialState->method('isApiKeyRejected')->willReturn(true);

        $this->assertFalse($this->method->isAvailable($this->carro('CLP', 1000)));
    }

    /** @dataProvider codigosAlCrearElCobro */
    public function testUn401O403AlCrearElCobroSeConfirma(int $codigo, bool $confirma): void
    {
        $this->refundService->expects($confirma ? $this->once() : $this->never())
            ->method('confirmApiKeyRejection')->with('POST /v3/payments', $codigo);

        $r = new \ReflectionMethod(Simplified::class, 'revisarRechazoDeApiKey');
        $r->setAccessible(true);
        $r->invoke($this->method, $codigo);
    }

    public static function codigosAlCrearElCobro(): array
    {
        return [
            '403' => [403, true],
            '401' => [401, true],
            '400' => [400, false],
            '500' => [500, false],
            'sin respuesta' => [0, false],
            '200' => [200, false],
        ];
    }

    // ------------------------------------------------------------------
    // Largo de subject y body
    // ------------------------------------------------------------------

    public function testRecortarDejaIgualUnTextoQueCabe(): void
    {
        $this->assertSame('Tienda Carro #000000088', Simplified::recortar('Tienda Carro #000000088', Simplified::SUBJECT_MAX));
        $this->assertSame('', Simplified::recortar('', 10));
    }

    public function testRecortarCuentaCaracteresYNoBytes(): void
    {
        $texto = str_repeat('ñ', 300);

        $recortado = Simplified::recortar($texto, Simplified::SUBJECT_MAX);

        $this->assertSame(255, mb_strlen($recortado, 'UTF-8'));
        $this->assertSame(str_repeat('ñ', 255), $recortado);
        $this->assertTrue(mb_check_encoding($recortado, 'UTF-8'));
    }

    public function testLosLimitesSonLosDeLaApi(): void
    {
        $this->assertSame(255, Simplified::SUBJECT_MAX);
        $this->assertSame(5120, Simplified::BODY_MAX);
        $this->assertSame(5120, mb_strlen(Simplified::recortar(str_repeat('1 × Producto, ', 1000), Simplified::BODY_MAX)));
    }

    /** getKhipuRequest recorta subject y body con esos límites (crea el cobro con curl, así que se revisa el código). */
    public function testElCobroSeCreaConSubjectYBodyRecortados(): void
    {
        $cobro = $this->cuerpoDe('getKhipuRequest');

        $this->assertMatchesRegularExpression("/'subject' => self::recortar\\(.*?self::SUBJECT_MAX\\s*\\)/s", $cobro);
        $this->assertStringContainsString("'body' => self::recortar(join(', ', \$description), self::BODY_MAX)", $cobro);
    }

    // ------------------------------------------------------------------
    // URL de cancelación
    // ------------------------------------------------------------------

    private function ordenConTokenDeCancelacion(?string $token): Order&MockObject
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('getAdditionalInformation')->willReturnCallback(
            static fn($key = null) => $key === Simplified::INFO_CANCEL_TOKEN ? $token : null
        );
        $order = $this->createMock(Order::class);
        $order->method('getPayment')->willReturn($payment);

        return $order;
    }

    public function testLaUrlDeCancelacionLlevaElTokenDelPedido(): void
    {
        $url = $this->createMock(\Magento\Framework\UrlInterface::class);
        $url->expects($this->once())->method('getUrl')
            ->with('checkout/onepage/failure', ['_query' => ['khipu_cancel' => 'a3f1c0de']])
            ->willReturn('https://tienda.test/checkout/onepage/failure/?khipu_cancel=a3f1c0de');
        $this->inyectar('urlBuilder', $url);

        $this->assertSame(
            'https://tienda.test/checkout/onepage/failure/?khipu_cancel=a3f1c0de',
            $this->method->cancelUrl($this->ordenConTokenDeCancelacion('a3f1c0de'))
        );
    }

    /** Un pedido cuyo cobro se creó con una versión anterior no tiene token: URL sin parámetros. */
    public function testLaUrlDeCancelacionDeUnPedidoSinTokenNoLlevaParametros(): void
    {
        $url = $this->createMock(\Magento\Framework\UrlInterface::class);
        $url->expects($this->once())->method('getUrl')->with('checkout/onepage/failure')
            ->willReturn('https://tienda.test/checkout/onepage/failure/');
        $this->inyectar('urlBuilder', $url);

        $this->assertSame(
            'https://tienda.test/checkout/onepage/failure/',
            $this->method->cancelUrl($this->ordenConTokenDeCancelacion(null))
        );
    }

    /** El cobro nuevo guarda el token antes de armar la cancel_url, y no reemplaza uno que ya existe. */
    public function testElCobroNuevoGuardaElTokenDeCancelacionYLoMandaEnLaCancelUrl(): void
    {
        $cobro = $this->cuerpoDe('getKhipuRequest');

        $this->assertStringContainsString("'cancel_url' => \$this->cancelUrl(\$order)", $cobro);
        $this->assertStringContainsString(
            "if ((string) \$payment->getAdditionalInformation(self::INFO_CANCEL_TOKEN) === '')",
            $cobro
        );
        $this->assertLessThan(
            strpos($cobro, "'cancel_url' =>"),
            strpos($cobro, 'setAdditionalInformation(self::INFO_CANCEL_TOKEN, self::nuevoToken())')
        );
    }

    /**
     * PHP 8.4: un parámetro con tipo y valor por defecto null declara el tipo
     * como nullable (la reflexión no distingue el caso implícito, así que se
     * revisa el código).
     */
    public function testNoHayParametrosNulosImplicitos(): void
    {
        $codigo = (string) file_get_contents((new \ReflectionClass(Simplified::class))->getFileName());

        $this->assertSame(
            0,
            preg_match('/[(,]\s*(?!\?)[A-Za-z_\\\\][A-Za-z0-9_\\\\|]*\s+\$\w+\s*=\s*null\b/', $codigo, $m),
            'Parámetro nulo implícito: ' . ($m[0] ?? '')
        );
        $this->assertStringNotContainsString('curl_close(', $codigo);
    }
}
