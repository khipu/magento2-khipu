<?php
declare(strict_types=1);

namespace Khipu\Payment\Test\Unit\Model;

use Khipu\Payment\Model\PaymentMethods;
use Khipu\Payment\Model\Refund\RefundException;
use Khipu\Payment\Model\Refund\Service;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class PaymentMethodsTest extends TestCase
{
    private Service&MockObject $service;
    private CacheInterface&MockObject $cache;
    private LoggerInterface&MockObject $logger;

    protected function setUp(): void
    {
        $this->service = $this->createMock(Service::class);
        $this->cache = $this->createMock(CacheInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    private function crear(string $merchantId = '505127'): PaymentMethods
    {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(
            static fn($path) => $path === 'payment/simplified/merchant_id' ? $merchantId : null
        );

        return new PaymentMethods($this->service, $this->cache, $scopeConfig, $this->logger);
    }

    public function testConTransferenciaSimplificadaDevuelveTrue(): void
    {
        $this->cache->method('load')->willReturn(false);
        $this->service->method('getPaymentMethodIds')
            ->with('505127', 5)
            ->willReturn(['LIGOPAY', 'SIMPLIFIED_TRANSFER']);

        $this->assertTrue($this->crear()->hasSimplifiedTransfer());
    }

    public function testSinTransferenciaSimplificadaDevuelveFalse(): void
    {
        $this->cache->method('load')->willReturn(false);
        $this->service->method('getPaymentMethodIds')->willReturn(['LIGOPAY', 'REGULAR_TRANSFER']);

        $this->assertFalse($this->crear()->hasSimplifiedTransfer());
    }

    /** @dataProvider mediosDeLaCuenta */
    public function testHasMethodRespondePorElMedioPedido(string $medio, bool $esperado): void
    {
        $this->cache->method('load')->willReturn(false);
        $this->service->method('getPaymentMethodIds')->willReturn(['LIGOPAY', 'REGULAR_TRANSFER']);

        $this->assertSame($esperado, $this->crear()->hasMethod($medio));
    }

    public static function mediosDeLaCuenta(): array
    {
        return [
            'LigoPay está' => ['LIGOPAY', true],
            'NAVE no está' => ['NAVE', false],
            'simplificada no está' => ['SIMPLIFIED_TRANSFER', false],
        ];
    }

    public function testHasMethodLeeDeLaMismaCache(): void
    {
        $this->cache->method('load')->willReturn('["NAVE","SIMPLIFIED_TRANSFER"]');
        $this->service->expects($this->never())->method('getPaymentMethodIds');

        $this->assertTrue($this->crear()->hasMethod('NAVE'));
    }

    public function testHasMethodSiKhipuFallaDevuelveFalseYDejaLog(): void
    {
        $this->cache->method('load')->willReturn(false);
        $this->service->method('getPaymentMethodIds')
            ->willThrowException(new RefundException('timeout', 0, null));
        $this->logger->expects($this->once())->method('warning');

        $this->assertFalse($this->crear()->hasMethod('LIGOPAY'));
    }

    public function testSoloLaSimplificadaYElQrSeAbrenEnKhipuWeb(): void
    {
        $this->assertTrue(PaymentMethods::opensInKhipuWeb('SIMPLIFIED_TRANSFER'));
        $this->assertTrue(PaymentMethods::opensInKhipuWeb('LIGOPAY'));
        $this->assertTrue(PaymentMethods::opensInKhipuWeb('NAVE'));
        $this->assertFalse(PaymentMethods::opensInKhipuWeb('REGULAR_TRANSFER'));
        $this->assertFalse(PaymentMethods::opensInKhipuWeb('REGULAR'));
        $this->assertFalse(PaymentMethods::opensInKhipuWeb('DIRECT_DEBIT'));
        $this->assertFalse(PaymentMethods::opensInKhipuWeb(''));
        $this->assertFalse(PaymentMethods::opensInKhipuWeb(null));
    }

    public function testReconoceLaTransferenciaNormalPorSusDosIds(): void
    {
        $this->assertTrue(PaymentMethods::isRegularTransfer('REGULAR_TRANSFER'));
        $this->assertTrue(PaymentMethods::isRegularTransfer('REGULAR'));
        $this->assertFalse(PaymentMethods::isRegularTransfer('SIMPLIFIED_TRANSFER'));
        $this->assertFalse(PaymentMethods::isRegularTransfer(null));
    }

    public function testLigoPayYLaTransferenciaNormalTienenRangoEnSoles(): void
    {
        $this->assertSame(
            ['currency' => 'PEN', 'min' => null, 'min_inclusive' => true, 'max' => 500, 'max_inclusive' => true],
            PaymentMethods::limitOf('LIGOPAY')
        );
        $normal = ['currency' => 'PEN', 'min' => 500, 'min_inclusive' => false, 'max' => null, 'max_inclusive' => true];
        $this->assertSame($normal, PaymentMethods::limitOf('REGULAR_TRANSFER'));
        $this->assertSame($normal, PaymentMethods::limitOf('REGULAR'));
        $this->assertNull(PaymentMethods::limitOf('NAVE'));
        $this->assertNull(PaymentMethods::limitOf('SIMPLIFIED_TRANSFER'));
        $this->assertNull(PaymentMethods::limitOf(null));
    }

    /**
     * Borde confirmado por Khipu (LigoPay ≤ 500, normal > 500): los dos medios comparten
     * el valor y se reparten el borde, así que ningún total queda sin uno de los
     * dos ni con ambos.
     */
    public function testLosDosRangosSeRepartenElBordeSinHuecoNiCruce(): void
    {
        $this->assertSame(PaymentMethods::LIGOPAY_MAX_PEN['amount'], PaymentMethods::REGULAR_TRANSFER_MIN_PEN['amount']);
        $this->assertNotSame(PaymentMethods::LIGOPAY_MAX_PEN['inclusive'], PaymentMethods::REGULAR_TRANSFER_MIN_PEN['inclusive']);
        foreach ([0.01, 499.99, 500.00, 500.01, 9000] as $total) {
            $this->assertNotSame(
                PaymentMethods::outOfRange('LIGOPAY', 'PEN', $total),
                PaymentMethods::outOfRange('REGULAR_TRANSFER', 'PEN', $total),
                "con {$total} PEN debe quedar exactamente uno de los dos"
            );
        }
    }

    /**
     * @dataProvider totalesContraElRango
     * @param mixed $total
     */
    public function testRangoDeMonto(?string $medio, ?string $moneda, $total, bool $fuera): void
    {
        $this->assertSame($fuera, PaymentMethods::outOfRange($medio, $moneda, $total));
    }

    public static function totalesContraElRango(): array
    {
        return [
            // LigoPay: hasta 500 PEN inclusive.
            'LigoPay 499,99' => ['LIGOPAY', 'PEN', 499.99, false],
            'LigoPay 500,00 exactos se permite' => ['LIGOPAY', 'PEN', 500.00, false],
            'LigoPay 500,00 como texto' => ['LIGOPAY', 'PEN', '500.0000', false],
            'LigoPay 500,01 supera' => ['LIGOPAY', 'PEN', 500.01, true],
            'LigoPay 500,004 se redondea a 500,00' => ['LIGOPAY', 'PEN', 500.004, false],
            'LigoPay muy sobre el tope' => ['LIGOPAY', 'PEN', 1200, true],
            'LigoPay bajo el tope' => ['LIGOPAY', 'PEN', 0.5, false],
            // Transferencia normal: solo sobre 500 PEN.
            'normal 499,99 no' => ['REGULAR_TRANSFER', 'PEN', 499.99, true],
            'normal 500,00 exactos no' => ['REGULAR_TRANSFER', 'PEN', 500.00, true],
            'normal 500,00 como texto no' => ['REGULAR_TRANSFER', 'PEN', '500.0000', true],
            'normal 500,004 se redondea a 500,00 y no' => ['REGULAR_TRANSFER', 'PEN', 500.004, true],
            'normal 500,01 sí' => ['REGULAR_TRANSFER', 'PEN', 500.01, false],
            'normal muy sobre 500 sí' => ['REGULAR_TRANSFER', 'PEN', 9000, false],
            'normal con su otro id' => ['REGULAR', 'PEN', 100, true],
            // Otras monedas: sin cambios.
            'LigoPay en otra moneda no se convierte' => ['LIGOPAY', 'USD', 9000, false],
            'normal en CLP a cualquier monto' => ['REGULAR_TRANSFER', 'CLP', 100, false],
            'normal en CLP a 500' => ['REGULAR_TRANSFER', 'CLP', 500, false],
            'normal en ARS a cualquier monto' => ['REGULAR_TRANSFER', 'ARS', 100, false],
            'normal en USD' => ['REGULAR_TRANSFER', 'USD', 10, false],
            // Datos que faltan: ante la duda se ofrece.
            'sin moneda' => ['LIGOPAY', null, 9000, false],
            'normal sin moneda' => ['REGULAR_TRANSFER', null, 1, false],
            'total que no es número' => ['LIGOPAY', 'PEN', 'abc', false],
            'total nulo' => ['LIGOPAY', 'PEN', null, false],
            'normal con total nulo' => ['REGULAR_TRANSFER', 'PEN', null, false],
            // Medios sin rango.
            'simplificada no tiene rango' => ['SIMPLIFIED_TRANSFER', 'PEN', 1, false],
            'NAVE no tiene rango' => ['NAVE', 'ARS', 900000, false],
            'sin medio' => [null, 'PEN', 9000, false],
        ];
    }

    public function testGuardaLaRespuestaEnCachePorTreintaSegundosConEtiquetaDeConfiguracion(): void
    {
        $this->cache->method('load')->willReturn(false);
        $this->service->method('getPaymentMethodIds')->willReturn(['LIGOPAY']);
        $this->cache->expects($this->once())
            ->method('save')
            ->with('["LIGOPAY"]', 'khipu_payment_methods_505127', ['CONFIG'], 30);

        $this->crear()->hasSimplifiedTransfer();
    }

    public function testConCacheNoLlamaAKhipu(): void
    {
        $this->cache->method('load')
            ->with('khipu_payment_methods_505127')
            ->willReturn('["SIMPLIFIED_TRANSFER"]');
        $this->service->expects($this->never())->method('getPaymentMethodIds');

        $this->assertTrue($this->crear()->hasSimplifiedTransfer());
    }

    public function testCacheCorruptaVuelveAConsultar(): void
    {
        $this->cache->method('load')->willReturn('esto no es json');
        $this->service->expects($this->once())
            ->method('getPaymentMethodIds')
            ->willReturn(['SIMPLIFIED_TRANSFER']);

        $this->assertTrue($this->crear()->hasSimplifiedTransfer());
    }

    public function testSiKhipuFallaDevuelveFalseDejaLogYNoGuardaCache(): void
    {
        $this->cache->method('load')->willReturn(false);
        $this->service->method('getPaymentMethodIds')
            ->willThrowException(new RefundException('Connection timed out', 0));
        $this->logger->expects($this->once())->method('warning');
        $this->cache->expects($this->never())->method('save');

        $this->assertFalse($this->crear()->hasSimplifiedTransfer());
    }

    public function testSiLaCacheFallaDevuelveFalseYDejaLog(): void
    {
        $this->cache->method('load')->willThrowException(new \RuntimeException('redis caído'));
        $this->service->expects($this->never())->method('getPaymentMethodIds');
        $this->logger->expects($this->once())->method('warning');

        $this->assertFalse($this->crear()->hasSimplifiedTransfer());
    }

    public function testSiServiceLanzaOtroErrorDevuelveFalse(): void
    {
        $this->cache->method('load')->willReturn(false);
        $this->service->method('getPaymentMethodIds')
            ->willThrowException(new \TypeError('respuesta inesperada'));
        $this->logger->expects($this->once())->method('warning');
        $this->cache->expects($this->never())->method('save');

        $this->assertFalse($this->crear()->hasSimplifiedTransfer());
    }

    public function testSinMerchantIdNoLlamaAKhipu(): void
    {
        $this->service->expects($this->never())->method('getPaymentMethodIds');
        $this->logger->expects($this->once())->method('warning');

        $this->assertFalse($this->crear('')->hasSimplifiedTransfer());
    }
}
