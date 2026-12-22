<?php
declare(strict_types=1);

namespace Khipu\Payment\Test\Unit\Model\Credentials;

use Khipu\Payment\Model\Credentials\RejectionMailer;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Mail\TransportInterface;
use Magento\Framework\Translate\Inline\StateInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RejectionMailerTest extends TestCase
{
    private TransportBuilder&MockObject $builder;
    private TransportInterface&MockObject $transport;
    private LoggerInterface&MockObject $logger;
    private StateInterface&MockObject $traduccion;
    private array $config = [
        'trans_email/ident_general/email' => 'tienda@example.test',
        'trans_email/ident_general/name' => 'Tienda',
    ];

    protected function setUp(): void
    {
        $this->transport = $this->createMock(TransportInterface::class);
        $this->builder = $this->createMock(TransportBuilder::class);
        foreach (['setTemplateIdentifier', 'setTemplateOptions', 'setTemplateVars', 'setFromByScope', 'addTo'] as $m) {
            $this->builder->method($m)->willReturnSelf();
        }
        $this->builder->method('getTransport')->willReturn($this->transport);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->traduccion = $this->createMock(StateInterface::class);
    }

    private function mailer(): RejectionMailer
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->method('getValue')->willReturnCallback(fn($p) => $this->config[$p] ?? null);
        $tienda = $this->createMock(Store::class);
        $tienda->method('getId')->willReturn(1);
        $tienda->method('getFrontendName')->willReturn('Mi tienda');
        $tiendas = $this->createMock(StoreManagerInterface::class);
        $tiendas->method('getDefaultStoreView')->willReturn($tienda);

        return new RejectionMailer($this->builder, $this->traduccion, $config, $tiendas, $this->logger);
    }

    public function testMandaLaPlantillaAlContactoGeneralSoloConElCodigoYLaTienda(): void
    {
        $this->builder->expects($this->once())->method('setTemplateIdentifier')->with('khipu_api_key_rejected');
        $this->builder->expects($this->once())->method('setTemplateVars')
            ->with(['code' => 403, 'store_name' => 'Mi tienda']);
        $this->builder->expects($this->once())->method('setFromByScope')->with('general', 1);
        $this->builder->expects($this->once())->method('addTo')->with('tienda@example.test', 'Tienda');
        $this->transport->expects($this->once())->method('sendMessage');
        $this->traduccion->expects($this->once())->method('suspend');
        $this->traduccion->expects($this->once())->method('resume');

        $this->mailer()->send(403);
    }

    public function testSinContactoGeneralNoMandaYDejaLog(): void
    {
        $this->config['trans_email/ident_general/email'] = '';
        $this->transport->expects($this->never())->method('sendMessage');
        $this->logger->expects($this->once())->method('warning');

        $this->mailer()->send(403);
    }

    public function testSiElEnvioFallaSoloQuedaEnElLog(): void
    {
        $this->transport->method('sendMessage')->willThrowException(new \RuntimeException('SMTP caído'));
        $this->logger->expects($this->once())->method('warning')
            ->with($this->stringContains('no se pudo enviar'), ['error' => 'SMTP caído']);
        $this->traduccion->expects($this->once())->method('resume');

        $this->mailer()->send(403);
    }

    public function testLaPlantillaNoPideDatosSensibles(): void
    {
        $html = (string) file_get_contents(dirname(__DIR__, 4) . '/view/frontend/email/api_key_rejected.html');
        preg_match_all('/\$(\w+)/', $html, $m);
        $this->assertSame(['code', 'store_name'], array_values(array_unique(array_diff($m[1], ['store_name', 'code']) ?: ['code', 'store_name'])));
        $this->assertStringNotContainsStringIgnoringCase('merchant_id', $html);
        $this->assertStringNotContainsStringIgnoringCase('api_key', $html);
    }
}
