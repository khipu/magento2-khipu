<?php
declare(strict_types=1);

namespace Khipu\Payment\Test\Unit\Model\System\Message;

use Khipu\Payment\Model\Credentials\CredentialState;
use Khipu\Payment\Model\System\Message\ApiKeyRejected;
use Khipu\Payment\Model\System\Message\SecretMismatch;
use Magento\Framework\Escaper;
use Magento\Framework\Notification\MessageInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Framework\UrlInterface;
use PHPUnit\Framework\TestCase;

class CredentialMessagesTest extends TestCase
{
    private function dobles(): array
    {
        $url = $this->createMock(UrlInterface::class);
        $url->method('getUrl')->willReturn('https://tienda.test/admin/system_config/edit/section/payment/');
        $escaper = $this->createMock(Escaper::class);
        $escaper->method('escapeHtml')->willReturnCallback(static fn($t) => htmlspecialchars((string) $t));
        $escaper->method('escapeUrl')->willReturnCallback(static fn($t) => htmlspecialchars((string) $t));

        return [$url, $escaper];
    }

    /**
     * El mock de TimezoneInterface usa intl, que Magento exige.
     *
     * @requires extension intl
     */
    public function testApiKeyRechazadaSeMuestraConCodigoYEnlaceSinCredenciales(): void
    {
        [$url, $escaper] = $this->dobles();
        $estado = $this->createMock(CredentialState::class);
        $estado->expects($this->once())->method('apiKeyRejection')
            ->willReturn(['ts' => 1792600000, 'code' => 403, 'fp' => 'abc', 'endpoint' => 'POST /v3/payments']);
        $tz = $this->createMock(TimezoneInterface::class);
        $tz->method('formatDateTime')->willReturn('18 dic 2026 10:00');

        $mensaje = new ApiKeyRejected($estado, $url, $escaper, $tz);

        $this->assertTrue($mensaje->isDisplayed());
        $this->assertSame(MessageInterface::SEVERITY_CRITICAL, $mensaje->getSeverity());
        $texto = $mensaje->getText();
        $this->assertStringContainsString('HTTP 403', $texto);
        $this->assertStringContainsString('18 dic 2026 10:00', $texto);
        $this->assertStringContainsString('API Key', $texto);
        $this->assertStringContainsString('section/payment', $texto);
        $this->assertStringNotContainsString('abc', $texto);
    }

    /**
     * El mock de TimezoneInterface usa intl, que Magento exige.
     *
     * @requires extension intl
     */
    public function testSinMarcaNoSeMuestra(): void
    {
        [$url, $escaper] = $this->dobles();
        $estado = $this->createMock(CredentialState::class);
        $estado->method('apiKeyRejection')->willReturn(null);

        $this->assertFalse((new ApiKeyRejected($estado, $url, $escaper, $this->createMock(TimezoneInterface::class)))->isDisplayed());
    }

    public function testSecretQueNoCalzaHablaDelSecretYNoDeLaApiKeyComoCausa(): void
    {
        [$url, $escaper] = $this->dobles();
        $estado = $this->createMock(CredentialState::class);
        $estado->method('signatureWarning')->willReturn(['count' => 3, 'ts' => 1792600000]);

        $mensaje = new SecretMismatch($estado, $url, $escaper);

        $this->assertTrue($mensaje->isDisplayed());
        $this->assertSame(MessageInterface::SEVERITY_MAJOR, $mensaje->getSeverity());
        $this->assertStringContainsString('Revisa el Secret', $mensaje->getText());
        $this->assertStringContainsString('últimas 3 notificaciones', $mensaje->getText());
        $this->assertStringContainsString('(no la API Key)', $mensaje->getText());
    }

    public function testLosMensajesEstanRegistradosEnElAdmin(): void
    {
        $xml = simplexml_load_file(dirname(__DIR__, 5) . '/etc/adminhtml/di.xml');
        $items = array_map('strval', $xml->xpath('//type[@name="Magento\Framework\Notification\MessageList"]//item'));
        $this->assertSame([ApiKeyRejected::class, SecretMismatch::class], $items);
    }
}
