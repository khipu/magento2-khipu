<?php
declare(strict_types=1);

namespace Khipu\Payment\Test\Unit\Block\Adminhtml\System\Config;

use Khipu\Payment\Block\Adminhtml\System\Config\PaymentMethodsTable;
use Khipu\Payment\Model\Config\Connector;
use Khipu\Payment\Model\Config\MethodsTable;
use Magento\Framework\App\Config\ScopeConfigInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * El panel muestra la tabla fusionada con la lista de la cuenta, pero los
 * avisos se calculan con la tabla guardada, que es la que usa el checkout.
 */
class PaymentMethodsTableTest extends TestCase
{
    private Connector&MockObject $connector;
    private MethodsTable&MockObject $guardada;

    private function bloque(string $merchantId = '505127'): PaymentMethodsTable
    {
        $this->connector = $this->createMock(Connector::class);
        $this->guardada = $this->createMock(MethodsTable::class);
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->method('getValue')->with('payment/simplified/merchant_id')->willReturn(' ' . $merchantId . ' ');

        $bloque = (new \ReflectionClass(PaymentMethodsTable::class))->newInstanceWithoutConstructor();
        foreach (['connector' => $this->connector, 'methodsTable' => $this->guardada, '_scopeConfig' => $config] as $prop => $valor) {
            $r = new \ReflectionProperty($bloque, $prop);
            $r->setAccessible(true);
            $r->setValue($bloque, $valor);
        }

        return $bloque;
    }

    public function testLasFilasSonLasFusionadasYLosAvisosUsanLaGuardada(): void
    {
        $bloque = $this->bloque();
        $fusionada = ['merchant_id' => '505127', 'methods' => [['id' => 'LIGOPAY'], ['id' => 'NAVE', 'new' => true]]];
        $guardada = ['merchant_id' => '505127', 'methods' => [['id' => 'LIGOPAY']]];
        $this->connector->expects($this->once())->method('preview')->with()->willReturn($fusionada);
        $this->guardada->method('get')->willReturn($guardada);

        $this->assertSame($fusionada, $bloque->getTabla());
        $this->assertSame($guardada, $bloque->getTablaGuardada());
        $this->assertFalse($bloque->tablaSinGuardar($fusionada, $guardada));
        $this->assertFalse($bloque->merchantCambio($guardada));
    }

    public static function sinGuardar(): array
    {
        $deAhora = ['merchant_id' => '505127', 'methods' => [['id' => 'LIGOPAY']]];
        $deOtra = ['merchant_id' => '111', 'methods' => [['id' => 'NAVE']]];

        return [
            'sin tabla guardada y con lista de la cuenta' => [$deAhora, null, true],
            'guardada de otro Merchant_ID y lista de la cuenta de ahora' => [$deAhora, $deOtra, true],
            'guardada de esta cuenta' => [$deAhora, $deAhora, false],
            'otro Merchant_ID y Khipu sin responder: se ve la guardada' => [$deOtra, $deOtra, false],
            'sin tabla ni lista' => [null, null, false],
        ];
    }

    /** @dataProvider sinGuardar */
    public function testAvisaCuandoLoQueSeVeNoEstaGuardado(?array $mostrada, ?array $guardada, bool $esperado): void
    {
        $this->assertSame($esperado, $this->bloque()->tablaSinGuardar($mostrada, $guardada));
    }

    /** Con otro Merchant_ID guardado y sin lista nueva, sigue el aviso de que el Merchant_ID cambió. */
    public function testElAvisoDeMerchantCambiadoSeCalculaConLaGuardada(): void
    {
        $bloque = $this->bloque();
        $deOtra = ['merchant_id' => '111', 'methods' => []];

        $this->assertTrue($bloque->merchantCambio($deOtra));
        $this->assertFalse($bloque->merchantCambio(null));
    }

    /** La plantilla calcula los avisos con la tabla guardada. */
    public function testLaPlantillaUsaLaGuardadaParaLosAvisos(): void
    {
        $plantilla = (string) file_get_contents(
            dirname(__DIR__, 6) . '/view/adminhtml/templates/system/config/payment-methods-table.phtml'
        );

        $this->assertStringContainsString('$block->tablaSinGuardar($tabla, $guardada)', $plantilla);
        $this->assertStringContainsString('$block->merchantCambio($guardada)', $plantilla);
        $this->assertStringNotContainsString('$block->merchantCambio($tabla)', $plantilla);
    }

    /** El aviso de «no se pudo consultar» sale de la consulta que hizo getTabla(). */
    public function testAvisaCuandoKhipuNoRespondioLaConsulta(): void
    {
        $bloque = $this->bloque();
        $this->connector->method('previewFailed')->willReturnOnConsecutiveCalls(false, true);

        $this->assertFalse($bloque->consultaFallida());
        $this->assertTrue($bloque->consultaFallida());
    }

    public function testSabeSiLaApiKeyEstaRechazada(): void
    {
        $bloque = $this->bloque();
        $this->connector->method('apiKeyRejected')->willReturnOnConsecutiveCalls(false, true);

        $this->assertFalse($bloque->apiKeyRechazada());
        $this->assertTrue($bloque->apiKeyRechazada());
    }

    public function testSabeSiHayUnRechazoAnotado(): void
    {
        $bloque = $this->bloque();
        $this->connector->method('apiKeyRejectionPending')->willReturnOnConsecutiveCalls(false, true);

        $this->assertFalse($bloque->rechazoAnotado());
        $this->assertTrue($bloque->rechazoAnotado());
    }

    /**
     * Orden de los avisos del panel: la marca gana, después el rechazo anotado
     * y solo al final «no se pudo consultar». Con un rechazo anotado no se
     * muestra el de consulta fallida, que daría a entender que Khipu no respondió.
     */
    public function testElRechazoAnotadoReemplazaAlAvisoDeConsultaFallida(): void
    {
        $phtml = (string) file_get_contents(
            dirname(__DIR__, 6) . '/view/adminhtml/templates/system/config/payment-methods-table.phtml'
        );
        $marca = strpos($phtml, "if (\$block->apiKeyRechazada())");
        $anotado = strpos($phtml, "elseif (\$block->rechazoAnotado())");
        $fallida = strpos($phtml, "elseif (\$block->consultaFallida())");

        $this->assertNotFalse($marca);
        $this->assertNotFalse($anotado);
        $this->assertNotFalse($fallida);
        $this->assertLessThan($anotado, $marca);
        $this->assertLessThan($fallida, $anotado);
        $this->assertStringContainsString('data-role="khipu-aviso-rechazo-anotado"', $phtml);
        $this->assertStringNotContainsString('no se consultaron los medios', $phtml);
    }
}
