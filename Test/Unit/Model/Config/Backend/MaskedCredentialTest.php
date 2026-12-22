<?php
declare(strict_types=1);

namespace Khipu\Payment\Test\Unit\Model\Config\Backend;

use Khipu\Payment\Block\Adminhtml\System\Config\Form\Element\MaskedCredential as CampoEnmascarado;
use Khipu\Payment\Model\Config\Backend\MaskedCredential;
use Khipu\Payment\Model\Config\CredentialChanges;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Event\ManagerInterface;
use PHPUnit\Framework\TestCase;

class MaskedCredentialTest extends TestCase
{
    /** Rutas que el campo anotó como cambiadas al guardar. */
    private array $anotados = [];

    private function guardar(string $valor, ?string $anterior = 'key-anterior', string $path = 'payment/simplified/api_key'): MaskedCredential
    {
        $this->anotados = [];
        $cambios = $this->createMock(CredentialChanges::class);
        $cambios->method('note')->willReturnCallback(function (string $ruta) {
            $this->anotados[] = $ruta;
        });
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->method('getValue')->willReturn($anterior);

        $campo = (new \ReflectionClass(MaskedCredential::class))->newInstanceWithoutConstructor();
        foreach (['_eventManager' => $this->createMock(ManagerInterface::class), '_config' => $config, 'changes' => $cambios] as $prop => $v) {
            $r = new \ReflectionProperty($campo, $prop);
            $r->setAccessible(true);
            $r->setValue($campo, $v);
        }
        $campo->setPath($path);
        $campo->setValue($valor);

        $campo->beforeSave();

        return $campo;
    }

    public static function enmascarados(): array
    {
        return [
            'como lo pinta el panel' => ['******'],
            'un asterisco' => ['*'],
            'más asteriscos' => ['**********'],
            'con espacios alrededor' => [' ****** '],
        ];
    }

    /**
     * El comercio guardó el formulario sin tocar la credencial: llega "******" y
     * no se guarda nada, así que queda el valor que había (no "******" literal).
     *
     * @dataProvider enmascarados
     */
    public function testSoloAsteriscosNoSeGuardaYQuedaElValorAnterior(string $valor): void
    {
        $this->assertFalse($this->guardar($valor)->isSaveAllowed());
    }

    public static function nuevos(): array
    {
        return [
            'API key nueva' => ['8b6e2c1a-0f3d-4e5b-9a7c-1d2e3f4a5b6c'],
            'con asteriscos al final' => ['abc***'],
        ];
    }

    public static function pegadosSobreLaMascara(): array
    {
        return [
            'valor después de la máscara' => ['******8b6e2c1a-0f3d', '8b6e2c1a-0f3d'],
            'con espacios' => ["  ******8b6e2c1a-0f3d \n", '8b6e2c1a-0f3d'],
            'un asterisco delante' => ['*abc', 'abc'],
            'solo espacios alrededor' => [' key-nueva ', 'key-nueva'],
        ];
    }

    /**
     * Se pegó la credencial sin borrar los asteriscos del campo: se guarda solo
     * la credencial. @dataProvider pegadosSobreLaMascara
     */
    public function testAsteriscosDelanteNoSeGuardan(string $enviado, string $guardado): void
    {
        $campo = $this->guardar($enviado);

        $this->assertTrue($campo->isSaveAllowed());
        $this->assertSame($guardado, $campo->getValue());
    }

    /** Un valor nuevo reemplaza al guardado. @dataProvider nuevos */
    public function testValorNuevoSeGuardaTalCual(string $valor): void
    {
        $campo = $this->guardar($valor);

        $this->assertTrue($campo->isSaveAllowed());
        $this->assertSame($valor, $campo->getValue());
    }

    /** Un valor nuevo queda anotado como cambio, con la ruta del campo. */
    public function testUnValorNuevoSeAnotaComoCambio(): void
    {
        $this->guardar('key-nueva', 'key-anterior', 'payment/simplified/merchant_secret');

        $this->assertSame(['payment/simplified/merchant_secret'], $this->anotados);
    }

    public static function sinCambio(): array
    {
        return [
            'enmascarado' => ['******'],
            'el mismo valor' => ['key-anterior'],
            'el mismo valor con espacios' => [' key-anterior '],
            'el mismo valor pegado sobre la máscara' => ['******key-anterior'],
        ];
    }

    /** Sin tocar el campo, o con el mismo valor, no hay cambio que anotar. @dataProvider sinCambio */
    public function testSinValorNuevoNoSeAnotaCambio(string $enviado): void
    {
        $this->guardar($enviado, 'key-anterior');

        $this->assertSame([], $this->anotados);
    }

    /** Borrar la credencial también es un cambio; guardar vacío sobre vacío, no. */
    public function testBorrarLaCredencialEsUnCambio(): void
    {
        $this->guardar('', 'key-anterior');
        $this->assertSame(['payment/simplified/api_key'], $this->anotados);

        $this->guardar('', null);
        $this->assertSame([], $this->anotados);
    }

    /** Vacío borra la credencial, como el campo cifrado de Magento. */
    public function testVacioSeGuardaVacio(): void
    {
        $campo = $this->guardar('');

        $this->assertTrue($campo->isSaveAllowed());
        $this->assertSame('', $campo->getValue());
    }

    /** API Key y Secret enmascarados en el panel, con este backend; el Merchant_ID sigue visible. */
    public function testSystemXmlEnmascaraSoloApiKeyYSecret(): void
    {
        $xml = simplexml_load_file(__DIR__ . '/../../../../../etc/adminhtml/system.xml');
        $campo = static fn(string $id) => $xml->xpath("//group[@id='simplified']/field[@id='$id']")[0];

        foreach (['api_key', 'merchant_secret'] as $id) {
            $this->assertSame(CampoEnmascarado::class, (string) $campo($id)['type'], $id);
            $this->assertSame(MaskedCredential::class, (string) $campo($id)->backend_model, $id);
        }
        $this->assertSame('text', (string) $campo('merchant_id')['type']);
    }

    /**
     * El campo (el "obscure" de Magento) no lleva la credencial real al HTML: ni en value ni en
     * otro atributo (Magento solo pinta "******").
     */
    public function testElCampoObscureNoLlevaLaCredencialAlHtml(): void
    {
        // AbstractElement pide SecureHtmlRenderer y Random al ObjectManager.
        $om = $this->createMock(\Magento\Framework\ObjectManagerInterface::class);
        $om->method('get')->willReturnCallback(fn($clase) => $this->createMock($clase));
        $instancia = new \ReflectionProperty(\Magento\Framework\App\ObjectManager::class, '_instance');
        $instancia->setAccessible(true);
        $antes = $instancia->getValue();
        \Magento\Framework\App\ObjectManager::setInstance($om);
        try {
            $html = $this->htmlDelCampo();
        } finally {
            $instancia->setValue(null, $antes);
        }

        $this->assertStringContainsString('value="******"', $html);
        $this->assertStringContainsString('type="password"', $html);
        // Sin esto, un navegador con la clave del admin guardada ofrece meterla aquí.
        $this->assertStringContainsString('autocomplete="new-password"', $html);
        $this->assertStringNotContainsString('secreto-real-123', $html);
    }

    private function htmlDelCampo(): string
    {
        $escaper = $this->createMock(\Magento\Framework\Escaper::class);
        $escaper->method('escapeHtml')->willReturnCallback(static fn($v) => htmlspecialchars((string) $v));
        $campo = new CampoEnmascarado(
            $this->createMock(\Magento\Framework\Data\Form\Element\Factory::class),
            $this->createMock(\Magento\Framework\Data\Form\Element\CollectionFactory::class),
            $escaper,
            ['name' => 'groups[simplified][fields][merchant_secret][value]', 'html_id' => 'payment_simplified_merchant_secret',
                'value' => 'secreto-real-123', 'data-secret' => 'secreto-real-123', 'title' => 'Secret']
        );
        $campo->setForm($this->createMock(\Magento\Framework\Data\Form::class));

        return $campo->getElementHtml();
    }
}
