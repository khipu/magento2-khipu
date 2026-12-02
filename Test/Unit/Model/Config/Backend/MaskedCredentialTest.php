<?php
declare(strict_types=1);

namespace Khipu\Payment\Test\Unit\Model\Config\Backend;

use Khipu\Payment\Block\Adminhtml\System\Config\Form\Element\MaskedCredential as CampoEnmascarado;
use Khipu\Payment\Model\Config\Backend\MaskedCredential;
use Magento\Framework\Event\ManagerInterface;
use PHPUnit\Framework\TestCase;

class MaskedCredentialTest extends TestCase
{
    private function guardar(string $valor): MaskedCredential
    {
        $campo = (new \ReflectionClass(MaskedCredential::class))->newInstanceWithoutConstructor();
        $eventos = new \ReflectionProperty($campo, '_eventManager');
        $eventos->setAccessible(true);
        $eventos->setValue($campo, $this->createMock(ManagerInterface::class));
        $campo->setValue($valor);

        $campo->beforeSave();

        return $campo;
    }

    public static function enmascarados(): array
    {
        return ['como lo pinta el panel' => ['******'], 'un asterisco' => ['*'], 'más asteriscos' => ['**********']];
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
            'con asteriscos y algo más' => ['abc***'],
            'asteriscos con espacio' => ['****** '],
        ];
    }

    /** Un valor nuevo se guarda tal cual, en plano (sin cifrar). @dataProvider nuevos */
    public function testValorNuevoSeGuardaTalCual(string $valor): void
    {
        $campo = $this->guardar($valor);

        $this->assertTrue($campo->isSaveAllowed());
        $this->assertSame($valor, $campo->getValue());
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
