<?php
declare(strict_types=1);

namespace Khipu\Payment\Test\Unit\Observer;

use Khipu\Payment\Model\Config\Connector;
use Khipu\Payment\Model\Config\CredentialChanges;
use Khipu\Payment\Model\Config\MethodsTable;
use Khipu\Payment\Model\Credentials\CredentialState;
use Khipu\Payment\Observer\SyncMethodsOnConfigSave;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Framework\Message\ManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Guardar la configuración de medios de pago trae los medios de la cuenta de
 * Khipu cuando hace falta, y le dice al comercio cómo le fue.
 */
class SyncMethodsOnConfigSaveTest extends TestCase
{
    private Connector&MockObject $connector;
    private CredentialChanges&MockObject $changes;
    private MethodsTable&MockObject $tabla;
    private CredentialState&MockObject $credentials;
    private ManagerInterface&MockObject $messages;
    private LoggerInterface&MockObject $logger;
    /** @var list<array{0:string,1:string}> */
    private array $mensajes = [];

    protected function setUp(): void
    {
        $this->connector = $this->createMock(Connector::class);
        $this->changes = $this->createMock(CredentialChanges::class);
        $this->tabla = $this->createMock(MethodsTable::class);
        $this->credentials = $this->createMock(CredentialState::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->messages = $this->createMock(ManagerInterface::class);
        foreach (['Success' => 'ok', 'Error' => 'error', 'Warning' => 'aviso'] as $tipo => $nombre) {
            $this->messages->method('add' . $tipo . 'Message')->willReturnCallback(function ($texto) use ($nombre) {
                $this->mensajes[] = [$nombre, (string) $texto];
                return $this->messages;
            });
        }
    }

    /** Estado de la tienda antes de guardar; por defecto, nada que hacer. */
    private function estado(bool $cambio = false, bool $pendiente = false, bool $conTabla = true, bool $rechazada = false, bool $secret = false): void
    {
        $this->changes->method('any')->willReturn($cambio);
        $this->changes->method('secretChanged')->willReturn($secret);
        $this->changes->method('isPending')->willReturn($pendiente);
        $this->tabla->method('isConfigured')->willReturn($conTabla);
        $this->credentials->method('isApiKeyRejected')->willReturn($rechazada);
    }

    private function guardar(array $datos = []): void
    {
        $observer = new Observer(['event' => new Event($datos + ['website' => '', 'store' => '', 'changed_paths' => []])]);
        (new SyncMethodsOnConfigSave(
            $this->connector,
            $this->changes,
            $this->tabla,
            $this->credentials,
            $this->messages,
            $this->logger
        ))->execute($observer);
    }

    /** Guardar sin cambios, con la tabla al día: no se llama a Khipu ni se muestra nada. */
    public function testSinNadaQueHacerNoSeLlamaAKhipu(): void
    {
        $this->estado();
        $this->connector->expects($this->never())->method('sync');
        $this->changes->expects($this->never())->method('setPending');

        $this->guardar(['changed_paths' => ['payment/checkmo/active', 'payment/simplified/active']]);

        $this->assertSame([], $this->mensajes);
    }

    public static function motivos(): array
    {
        return [
            'cambió la API Key o el Secret' => [['cambio' => true], []],
            'cambió el Merchant_ID' => [[], ['payment/simplified/merchant_id']],
            'todavía no hay tabla' => [['conTabla' => false], []],
            'la consulta anterior quedó pendiente' => [['pendiente' => true], []],
            'la API Key está marcada como rechazada' => [['rechazada' => true], []],
        ];
    }

    /** @dataProvider motivos */
    public function testSeConsultaAKhipuCuandoHaceFalta(array $estado, array $cambiados): void
    {
        $this->estado(...$estado);
        $this->connector->expects($this->once())->method('sync')->willReturn(Connector::ACCEPTED);
        $this->changes->expects($this->once())->method('setPending')->with(false);

        $this->guardar(['changed_paths' => $cambiados]);

        $this->assertCount(1, $this->mensajes);
        $this->assertSame('ok', $this->mensajes[0][0]);
        $this->assertStringContainsString('aceptó la API Key y el Merchant_ID', $this->mensajes[0][1]);
        $this->assertStringContainsString('El Secret se comprueba', $this->mensajes[0][1]);
    }

    public function testRechazoAvisaQueLasCredencialesQuedaronGuardadasYDejaPendiente(): void
    {
        $this->estado(cambio: true);
        $this->connector->method('sync')->willReturn(Connector::REJECTED);
        $this->changes->expects($this->once())->method('setPending')->with(true);
        // La marca la pone Service tras confirmar; aquí no se marca.
        $this->credentials->expects($this->never())->method('markApiKeyRejected');

        $this->guardar();

        $this->assertSame('error', $this->mensajes[0][0]);
        $this->assertStringContainsString('quedaron guardadas', $this->mensajes[0][1]);
        $this->assertStringContainsString('rechazó la API Key', $this->mensajes[0][1]);
    }

    /** Rechazo anotado, todavía sin marca: avisa que se vuelve a comprobar y deja pendiente. */
    public function testRechazoAnotadoAvisaQueSeVuelveAComprobarYDejaPendiente(): void
    {
        $this->estado(cambio: true);
        $this->connector->method('sync')->willReturn(Connector::REJECTED_PENDING);
        $this->changes->expects($this->once())->method('setPending')->with(true);
        $this->credentials->expects($this->never())->method('markApiKeyRejected');

        $this->guardar();

        $this->assertCount(1, $this->mensajes);
        $this->assertSame('error', $this->mensajes[0][0]);
        $this->assertStringContainsString('quedaron guardadas', $this->mensajes[0][1]);
        $this->assertStringContainsString('rechazó la API Key', $this->mensajes[0][1]);
        $this->assertStringContainsString('volveremos a comprobar', $this->mensajes[0][1]);
        $this->assertStringContainsString('dejará de ofrecerse', $this->mensajes[0][1]);
    }

    public function testSiKhipuNoRespondeAvisaQueLaTablaSeConservaYDejaPendiente(): void
    {
        $this->estado(cambio: true);
        $this->connector->method('sync')->willReturn(Connector::UNAVAILABLE);
        $this->changes->expects($this->once())->method('setPending')->with(true);

        $this->guardar();

        $this->assertSame('aviso', $this->mensajes[0][0]);
        $this->assertStringContainsString('quedaron guardadas', $this->mensajes[0][1]);
        $this->assertStringContainsString('no respondió', $this->mensajes[0][1]);
        $this->assertStringContainsString('queda como estaba', $this->mensajes[0][1]);
    }

    public function testCredencialesIncompletasAvisanSoloSiElComercioLasCambio(): void
    {
        $this->estado(cambio: true);
        $this->connector->method('sync')->willReturn(Connector::INCOMPLETE);

        $this->guardar();

        $this->assertSame('aviso', $this->mensajes[0][0]);
        $this->assertStringContainsString('ingresa la API Key', $this->mensajes[0][1]);
    }

    public static function silencios(): array
    {
        return ['incompletas sin cambio' => [Connector::INCOMPLETE], 'Khipu sin configurar' => [Connector::NOT_CONFIGURED]];
    }

    /** Una tienda que no usa Khipu guarda otros medios de pago sin ver mensajes de Khipu. @dataProvider silencios */
    public function testSinKhipuConfiguradoNoSeMuestraNada(string $resultado): void
    {
        $this->estado(conTabla: false);
        $this->connector->method('sync')->willReturn($resultado);
        $this->changes->expects($this->once())->method('setPending')->with(false);

        $this->guardar();

        $this->assertSame([], $this->mensajes);
    }

    public static function otrosAlcances(): array
    {
        return ['sitio web' => [['website' => 'base']], 'vista de tienda' => [['store' => 'default']]];
    }

    /** La tabla de medios es del alcance por defecto: guardar en otro alcance no consulta. @dataProvider otrosAlcances */
    public function testGuardarEnOtroAlcanceNoConsulta(array $alcance): void
    {
        $this->estado(cambio: true, conTabla: false, secret: true);
        $this->connector->expects($this->never())->method('sync');
        $this->credentials->expects($this->never())->method('recordSignatureMatch');

        $this->guardar($alcance);

        $this->assertSame([], $this->mensajes);
    }

    /** Un Secret nuevo borra el conteo de firmas que no calzan, responda lo que responda Khipu. */
    public function testUnSecretNuevoBorraElConteoDeFirmas(): void
    {
        $this->estado(cambio: true, secret: true);
        $this->connector->method('sync')->willReturn(Connector::UNAVAILABLE);
        $this->credentials->expects($this->once())->method('recordSignatureMatch');

        $this->guardar();
    }

    public function testSinSecretNuevoElConteoDeFirmasNoSeToca(): void
    {
        $this->estado(cambio: true);
        $this->connector->method('sync')->willReturn(Connector::ACCEPTED);
        $this->credentials->expects($this->never())->method('recordSignatureMatch');

        $this->guardar();
    }

    /** Un error inesperado no impide guardar: queda en el log, sin credenciales, y se avisa. */
    public function testUnErrorInesperadoNoImpideGuardar(): void
    {
        $this->estado(cambio: true);
        $this->connector->method('sync')->willThrowException(new \TypeError('boom'));
        $this->logger->expects($this->once())->method('error')->with(
            $this->anything(),
            ['exception' => \TypeError::class, 'error' => 'boom']
        );

        $this->guardar();

        $this->assertSame('aviso', $this->mensajes[0][0]);
        $this->assertStringContainsString('quedó guardada', $this->mensajes[0][1]);
    }

    public function testEstaRegistradoSoloEnElAdminParaLaSeccionDePago(): void
    {
        $raiz = dirname(__DIR__, 3);
        $xml = simplexml_load_file($raiz . '/etc/adminhtml/events.xml');
        $evento = $xml->xpath("//event[@name='admin_system_config_changed_section_payment']/observer")[0];

        $this->assertSame(SyncMethodsOnConfigSave::class, (string) $evento['instance']);
        $this->assertStringNotContainsString('SyncMethodsOnConfigSave', (string) file_get_contents($raiz . '/etc/events.xml'));
    }

    /** El botón «Conectar» ya no existe: ni campo, ni bloque, ni plantilla, ni controlador. */
    public function testElBotonConectarFueRetirado(): void
    {
        $raiz = dirname(__DIR__, 3);
        $xml = simplexml_load_file($raiz . '/etc/adminhtml/system.xml');

        $this->assertSame([], $xml->xpath("//group[@id='simplified']/field[@id='connect']"));
        $this->assertFileDoesNotExist($raiz . '/Block/Adminhtml/System/Config/ConnectButton.php');
        $this->assertFileDoesNotExist($raiz . '/view/adminhtml/templates/system/config/connect-button.phtml');
        $this->assertFileDoesNotExist($raiz . '/Controller/Adminhtml/Config/Connect.php');
    }

    /** Khipu va primero en la lista de medios de pago de la configuración. */
    public function testKhipuVaPrimeroEnLaConfiguracionDeMediosDePago(): void
    {
        $xml = simplexml_load_file(dirname(__DIR__, 3) . '/etc/adminhtml/system.xml');

        $this->assertSame('1', (string) $xml->xpath("//group[@id='simplified']")[0]['sortOrder']);
    }
}
