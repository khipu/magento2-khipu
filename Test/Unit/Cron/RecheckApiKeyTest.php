<?php
declare(strict_types=1);

namespace Khipu\Payment\Test\Unit\Cron;

use Khipu\Payment\Cron\RecheckApiKey;
use Khipu\Payment\Model\Credentials\CredentialState;
use Khipu\Payment\Model\Refund\RefundException;
use Khipu\Payment\Model\Refund\Service;
use Magento\Framework\App\Config\ScopeConfigInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class RecheckApiKeyTest extends TestCase
{
    private CredentialState&MockObject $credenciales;
    private Service&MockObject $service;
    private array $config = ['payment/simplified/merchant_id' => '505127', 'payment/simplified/api_key' => 'KEY-1'];

    protected function setUp(): void
    {
        $this->credenciales = $this->createMock(CredentialState::class);
        $this->service = $this->createMock(Service::class);
    }

    private function cron(): RecheckApiKey
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->method('getValue')->willReturnCallback(fn($p) => $this->config[$p] ?? null);

        return new RecheckApiKey($this->credenciales, $this->service, $config);
    }

    public function testSiNoTocaNoConsultaAKhipu(): void
    {
        $this->credenciales->method('isRecheckDue')->willReturn(false);
        $this->service->expects($this->never())->method('getPaymentMethods');

        $this->cron()->execute();
    }

    public function testSiKhipuAceptaLaApiKeySeBorraLaMarca(): void
    {
        $this->credenciales->method('isRecheckDue')->willReturn(true);
        $this->service->expects($this->once())->method('getPaymentMethods')->with('505127', 10)->willReturn([]);
        $this->credenciales->expects($this->once())->method('clearApiKeyRejection');
        $this->credenciales->expects($this->once())->method('clearPendingRejection');
        $this->credenciales->expects($this->never())->method('scheduleNextRecheck');

        $this->cron()->execute();
    }

    /**
     * Con la marca, un rechazo se vuelve a probar cuando diga el calendario
     * (CredentialState::recheckDelay); un fallo que no dice nada de la API Key
     * (Khipu caído, sin red), en 5 minutos.
     *
     * @dataProvider fallos
     */
    public function testSiKhipuRechazaOFallaSeAgendaLaProximaPrueba(int $codigo, string $cuerpo, int $segundos): void
    {
        $this->credenciales->method('isRecheckDue')->willReturn(true);
        $this->credenciales->method('apiKeyRejection')->willReturn(['ts' => 1792600000, 'fp' => 'x']);
        $this->credenciales->method('recheckDelay')->with(1792600000)->willReturn(1234);
        $this->service->method('getPaymentMethods')->willThrowException(new RefundException('x', $codigo, $cuerpo));
        $this->credenciales->expects($this->never())->method('clearApiKeyRejection');
        $this->credenciales->expects($this->once())->method('scheduleNextRecheck')->with($segundos);

        $this->cron()->execute();
    }

    public static function fallos(): array
    {
        return [
            'rechazo' => [403, '', 1234],
            'rechazo Forbidden' => [403, 'Forbidden', 1234],
            'Khipu caído' => [503, '', 300],
            'sin red' => [0, '', 300],
            '403 de otra capa' => [403, '<html>blocked</html>', 300],
        ];
    }

    public function testSinCredencialesSeBorraLaMarca(): void
    {
        $this->config['payment/simplified/api_key'] = '';
        $this->credenciales->method('isRecheckDue')->willReturn(true);
        $this->service->expects($this->never())->method('getPaymentMethods');
        $this->credenciales->expects($this->once())->method('clearApiKeyRejection');

        $this->cron()->execute();
    }

    public function testElCronEstaAgendadoCadaCincoMinutos(): void
    {
        $xml = simplexml_load_file(dirname(__DIR__, 3) . '/etc/crontab.xml');
        $job = $xml->xpath('//job[@name="khipu_recheck_api_key"]')[0];
        $this->assertSame(RecheckApiKey::class, (string) $job['instance']);
        $this->assertSame('*/5 * * * *', (string) $job->schedule);
    }

    /**
     * Con un primer rechazo anotado y sin marca, el cron consulta y no agenda
     * nada: si la API volvió a rechazar, la marca la deja Service; si no
     * respondió, lo anotado se consulta de nuevo en la próxima corrida.
     */
    public function testConUnRechazoAnotadoConsultaYNoAgenda(): void
    {
        $this->credenciales->method('isRecheckDue')->willReturn(true);
        $this->credenciales->method('apiKeyRejection')->willReturn(null);
        $this->service->expects($this->once())->method('getPaymentMethods')
            ->willThrowException(new RefundException('x', 503, ''));
        $this->credenciales->expects($this->never())->method('scheduleNextRecheck');
        $this->credenciales->expects($this->never())->method('clearPendingRejection');

        $this->cron()->execute();
    }

    /** El rechazo anotado que el cron confirma pasa a ser la marca, y queda agendada su prueba. */
    public function testElRechazoAnotadoQueSeConfirmaQuedaAgendado(): void
    {
        $this->credenciales->method('isRecheckDue')->willReturn(true);
        $this->credenciales->method('apiKeyRejection')->willReturn(['ts' => 1792600000, 'fp' => 'x']);
        $this->credenciales->method('recheckDelay')->willReturn(300);
        $this->service->method('getPaymentMethods')->willThrowException(new RefundException('x', 403, ''));
        $this->credenciales->expects($this->once())->method('scheduleNextRecheck')->with(300);

        $this->cron()->execute();
    }
}
