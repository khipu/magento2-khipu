<?php
declare(strict_types=1);

namespace Khipu\Payment\Test\Unit\Model\Credentials;

use Khipu\Payment\Model\Credentials\CredentialState;
use Khipu\Payment\Model\Credentials\RejectionMailer;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\FlagManager;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Notification\NotifierInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class CredentialStateTest extends TestCase
{
    private const AHORA = 1792600000;

    /** Contenido de la tabla `flag`. */
    private array $flags = [];
    private array $config = ['payment/simplified/merchant_id' => '505127', 'payment/simplified/api_key' => 'KEY-1'];
    private int $ahora = self::AHORA;
    private bool $candadoLibre = true;

    private NotifierInterface&MockObject $notifier;
    private RejectionMailer&MockObject $mailer;
    private LoggerInterface&MockObject $logger;

    protected function setUp(): void
    {
        $this->notifier = $this->createMock(NotifierInterface::class);
        $this->mailer = $this->createMock(RejectionMailer::class);
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    private function estado(): CredentialState
    {
        $flags = $this->createMock(FlagManager::class);
        $flags->method('getFlagData')->willReturnCallback(fn($c) => $this->flags[$c] ?? null);
        $flags->method('saveFlag')->willReturnCallback(function ($c, $v) {
            $this->flags[$c] = $v;
            return true;
        });
        $flags->method('deleteFlag')->willReturnCallback(function ($c) {
            unset($this->flags[$c]);
            return true;
        });
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->method('getValue')->willReturnCallback(fn($p) => $this->config[$p] ?? null);
        $candado = $this->createMock(LockManagerInterface::class);
        $candado->method('lock')->willReturnCallback(fn() => $this->candadoLibre);

        $estado = $this->getMockBuilder(CredentialState::class)
            ->setConstructorArgs([$flags, $config, $this->notifier, $candado, $this->mailer, $this->logger])
            ->onlyMethods(['now'])
            ->getMock();
        $estado->method('now')->willReturnCallback(fn() => $this->ahora);

        return $estado;
    }

    private function huellaActual(): string
    {
        return CredentialState::fingerprint('505127', 'KEY-1');
    }

    /** @dataProvider respuestas */
    public function testQueRespuestaRechazaLaApiKey(int $codigo, ?string $cuerpo, bool $rechaza): void
    {
        $this->assertSame($rechaza, CredentialState::isRejection($codigo, $cuerpo));
    }

    public static function respuestas(): array
    {
        return [
            '403 vacío (key falsa, revocada o expirada)' => [403, '', true],
            '403 con espacios' => [403, " \n", true],
            '403 sin cuerpo' => [403, null, true],
            '403 «Forbidden»' => [403, 'Forbidden', true],
            '403 «forbidden» con salto de línea' => [403, "forbidden\n", true],
            '403 con otro texto no cuenta' => [403, 'Forbidden: payment method', false],
            '403 con cuerpo es otro motivo' => [403, '{"message":"Forbidden payment method"}', false],
            '401 vacío' => [401, '', true],
            '401 con JSON' => [401, '{"message":"Unauthorized"}', true],
            '401 con HTML no cuenta' => [401, '<html>login</html>', false],
            '400 con JSON (key vigente, otra cuenta)' => [400, '{"message":"x"}', false],
            '500' => [500, '', false],
            'sin respuesta' => [0, '', false],
            '200' => [200, '{}', false],
        ];
    }

    public function testLaHuellaNoContieneLaApiKeyYCambiaConLasCredenciales(): void
    {
        $huella = CredentialState::fingerprint('505127', 'KEY-1');
        $this->assertSame(16, strlen($huella));
        $this->assertStringNotContainsString('KEY-1', $huella);
        $this->assertNotSame($huella, CredentialState::fingerprint('505127', 'KEY-2'));
        $this->assertNotSame($huella, CredentialState::fingerprint('505128', 'KEY-1'));
        $this->assertSame($huella, CredentialState::fingerprint(' 505127 ', 'KEY-1'));
    }

    public function testMarcarDejaLaMarcaYAgendaLaPrimeraPruebaACincoMinutos(): void
    {
        $estado = $this->estado();
        $estado->markApiKeyRejected(403, 'POST /v3/payments', $this->huellaActual());

        $marca = $estado->apiKeyRejection();
        $this->assertSame(403, $marca['code']);
        $this->assertSame('POST /v3/payments', $marca['endpoint']);
        $this->assertSame(self::AHORA, $marca['ts']);
        $this->assertSame(self::AHORA + 300, $marca['next_check']);
        $this->assertTrue($estado->isApiKeyRejected());
    }

    public function testLaPrimeraMarcaAvisaPorCampanaYCorreoUnaSolaVez(): void
    {
        $this->notifier->expects($this->once())->method('addCritical');
        $this->mailer->expects($this->once())->method('send')->with(403);

        $estado = $this->estado();
        $estado->markApiKeyRejected(403, 'POST /v3/payments', $this->huellaActual());
        $this->ahora += 600;
        $estado->markApiKeyRejected(403, 'GET /v3/merchants/{id}/paymentMethods', $this->huellaActual());
    }

    public function testRemarcarConservaLaFechaDelPrimerRechazoYLaProximaPrueba(): void
    {
        $estado = $this->estado();
        $estado->markApiKeyRejected(403, 'POST /v3/payments', $this->huellaActual());
        $this->ahora += 120;
        $estado->markApiKeyRejected(401, 'GET /v3/payments/{id}', $this->huellaActual());

        $marca = $estado->apiKeyRejection();
        $this->assertSame(self::AHORA, $marca['ts']);
        $this->assertSame(self::AHORA + 120, $marca['last_ts']);
        $this->assertSame(401, $marca['code']);
        $this->assertSame(self::AHORA + 300, $marca['next_check']);
    }

    public function testUnaRespuestaDeCredencialesQueYaCambiaronNoMarca(): void
    {
        $this->notifier->expects($this->never())->method('addCritical');
        $estado = $this->estado();
        $estado->markApiKeyRejected(403, 'POST /v3/payments', CredentialState::fingerprint('505127', 'KEY-VIEJA'));

        $this->assertFalse($estado->isApiKeyRejected());
        $this->assertSame([], $this->flags);
    }

    public function testSiCambianLasCredencialesLaMarcaDejaDeContarYSeBorra(): void
    {
        $estado = $this->estado();
        $estado->markApiKeyRejected(403, 'POST /v3/payments', $this->huellaActual());
        $this->config['payment/simplified/api_key'] = 'KEY-NUEVA';

        $this->assertFalse($estado->isApiKeyRejected());
        $this->assertArrayNotHasKey(CredentialState::API_KEY_FLAG, $this->flags);
    }

    public function testCredencialesNuevasRechazadasAvisanDeNuevo(): void
    {
        $this->mailer->expects($this->exactly(2))->method('send');
        $estado = $this->estado();
        $estado->markApiKeyRejected(403, 'POST /v3/payments', $this->huellaActual());
        $this->config['payment/simplified/api_key'] = 'KEY-2';
        $estado->markApiKeyRejected(403, 'POST /v3/payments', CredentialState::fingerprint('505127', 'KEY-2'));
    }

    public function testSinCandadoMarcaPeroNoAvisa(): void
    {
        $this->candadoLibre = false;
        $this->mailer->expects($this->never())->method('send');
        $this->notifier->expects($this->never())->method('addCritical');

        $estado = $this->estado();
        $estado->markApiKeyRejected(403, 'POST /v3/payments', $this->huellaActual());

        $this->assertTrue($estado->isApiKeyRejected());
    }

    public function testSiNoSePudoAvisarSinCandadoAvisaElRechazoSiguiente(): void
    {
        $this->mailer->expects($this->once())->method('send');
        $estado = $this->estado();
        $this->candadoLibre = false;
        $estado->markApiKeyRejected(403, 'POST /v3/payments', $this->huellaActual());
        $this->candadoLibre = true;
        $estado->markApiKeyRejected(403, 'POST /v3/payments', $this->huellaActual());
        $estado->markApiKeyRejected(403, 'POST /v3/payments', $this->huellaActual());
    }

    public function testSiLaCampanaFallaIgualMandaElCorreo(): void
    {
        $this->notifier->method('addCritical')->willThrowException(new \RuntimeException('sin tabla'));
        $this->mailer->expects($this->once())->method('send');

        $this->estado()->markApiKeyRejected(403, 'POST /v3/payments', $this->huellaActual());
    }

    public function testElAvisoDeLaCampanaNoLlevaCredenciales(): void
    {
        $this->notifier->expects($this->once())->method('addCritical')->with(
            $this->anything(),
            $this->logicalAnd(
                $this->stringContains('HTTP 403'),
                $this->logicalNot($this->stringContains('KEY-1')),
                $this->logicalNot($this->stringContains('505127'))
            )
        );

        $this->estado()->markApiKeyRejected(403, 'POST /v3/payments', $this->huellaActual());
    }

    public function testLaPruebaTocaALosCincoMinutosYDespuesCadaHora(): void
    {
        $estado = $this->estado();
        $estado->markApiKeyRejected(403, 'POST /v3/payments', $this->huellaActual());

        $this->ahora = self::AHORA + 299;
        $this->assertFalse($estado->isRecheckDue());
        $this->ahora = self::AHORA + 300;
        $this->assertTrue($estado->isRecheckDue());

        $estado->scheduleNextRecheck();
        $this->assertFalse($estado->isRecheckDue());
        $this->ahora += 3600;
        $this->assertTrue($estado->isRecheckDue());
    }

    /** Cuando la prueba falla por algo que no es la API Key, se repite a los 5 minutos. */
    public function testLaProximaPruebaSePuedeAgendarAntes(): void
    {
        $estado = $this->estado();
        $estado->markApiKeyRejected(403, 'POST /v3/payments', $this->huellaActual());
        $this->ahora = self::AHORA + 300;

        $estado->scheduleNextRecheck(CredentialState::RECHECK_FIRST_INTERVAL);
        $this->ahora += 299;
        $this->assertFalse($estado->isRecheckDue());
        $this->ahora += 1;
        $this->assertTrue($estado->isRecheckDue());
    }

    public function testSinMarcaNoTocaProbar(): void
    {
        $this->assertFalse($this->estado()->isRecheckDue());
    }

    public function testBorrarQuitaLaMarca(): void
    {
        $estado = $this->estado();
        $estado->markApiKeyRejected(403, 'POST /v3/payments', $this->huellaActual());
        $estado->clearApiKeyRejection();

        $this->assertFalse($estado->isApiKeyRejected());
    }

    public function testEsLaApiKeyConfigurada(): void
    {
        $estado = $this->estado();
        $this->assertTrue($estado->isConfiguredKey('KEY-1'));
        $this->assertFalse($estado->isConfiguredKey('KEY-2'));
    }

    /** @dataProvider firmas */
    public function testFormaDeLaFirma(string $t, string $s, bool $bienFormada): void
    {
        $this->assertSame($bienFormada, $this->estado()->isWellFormedSignature($t, $s));
    }

    public static function firmas(): array
    {
        $s = str_repeat('A', 43) . '=';
        $ms = (string) self::AHORA . '000';

        return [
            'de Khipu' => [$ms, $s, true],
            't en segundos' => [(string) self::AHORA, $s, false],
            't del futuro' => [(string) (self::AHORA + 301) . '000', $s, false],
            't de hace 8 días' => [(string) (self::AHORA - 8 * 86400) . '000', $s, false],
            't de hace 6 días (reintento)' => [(string) (self::AHORA - 6 * 86400) . '000', $s, true],
            's corta' => [$ms, 'abc=', false],
            's sin padding' => [$ms, str_repeat('A', 44), false],
            'vacía' => ['', '', false],
        ];
    }

    public function testTresFirmasQueNoCalzanAvisanYUnaQueCalzaBorra(): void
    {
        $estado = $this->estado();
        $estado->recordSignatureMismatch();
        $this->ahora += 60;
        $estado->recordSignatureMismatch();
        $this->assertNull($estado->signatureWarning());
        $this->ahora += 60;
        $estado->recordSignatureMismatch();
        $this->assertSame(3, $estado->signatureWarning()['count']);

        $estado->recordSignatureMatch();
        $this->assertNull($estado->signatureWarning());
    }

    public function testCuentaComoMuchoUnaPorMinuto(): void
    {
        $this->logger->expects($this->exactly(2))->method('warning');
        $estado = $this->estado();
        $estado->recordSignatureMismatch();
        $this->ahora += 30;
        $estado->recordSignatureMismatch();
        $estado->recordSignatureMismatch();
        $this->ahora += 30;
        $estado->recordSignatureMismatch();

        $this->assertSame(2, $this->flags[CredentialState::SIGNATURE_FLAG]['count']);
    }

    public function testElAvisoDeFirmasCaducaALosSieteDias(): void
    {
        $estado = $this->estado();
        foreach ([0, 1, 2] as $i) {
            $estado->recordSignatureMismatch();
            $this->ahora += 60;
        }
        $this->assertNotNull($estado->signatureWarning());
        $this->ahora += 7 * 86400;
        $this->assertNull($estado->signatureWarning());

        // Una firma nueva después de eso empieza la cuenta de cero.
        $estado->recordSignatureMismatch();
        $this->assertSame(1, $this->flags[CredentialState::SIGNATURE_FLAG]['count']);
    }

    public function testElLogDeFirmasNoLlevaElSecretNiLaFirma(): void
    {
        $this->logger->expects($this->once())->method('warning')->with($this->logicalAnd(
            $this->stringContains('Secret'),
            $this->stringContains('1 seguidas')
        ));
        $this->estado()->recordSignatureMismatch();
    }

    /** Un bloqueo breve: el primer rechazo queda anotado y Khipu se sigue ofreciendo. */
    public function testElPrimerRechazoSeAnotaYNoMarca(): void
    {
        $this->notifier->expects($this->never())->method('addCritical');
        $this->mailer->expects($this->never())->method('send');
        $this->logger->expects($this->once())->method('warning');
        $estado = $this->estado();

        $this->assertFalse($estado->noteRejection(403, 'POST /v3/payments', $this->huellaActual()));

        $this->assertFalse($estado->isApiKeyRejected());
        $anotado = $estado->pendingRejection();
        $this->assertSame(self::AHORA, $anotado['ts']);
        $this->assertSame(403, $anotado['code']);
        $this->assertSame('POST /v3/payments', $anotado['endpoint']);
        $this->assertSame($this->huellaActual(), $anotado['fp']);
    }

    /** Otro rechazo antes del tiempo mínimo no marca ni corre la hora del primero. */
    public function testUnSegundoRechazoAntesDelMinutoNoMarca(): void
    {
        $estado = $this->estado();
        $estado->noteRejection(403, 'POST /v3/payments', $this->huellaActual());
        $this->ahora += 59;

        $this->assertFalse($estado->noteRejection(403, 'POST /v3/payments', $this->huellaActual()));
        $this->assertFalse($estado->isApiKeyRejected());
        $this->assertSame(self::AHORA, $estado->pendingRejection()['ts']);
    }

    /** Si la API vuelve a aceptar la API Key, lo anotado se borra y un rechazo posterior empieza de nuevo. */
    public function testUnBloqueoBreveQueSePasaNoMarca(): void
    {
        $estado = $this->estado();
        $estado->noteRejection(403, 'POST /v3/payments', $this->huellaActual());
        $estado->clearPendingRejection();
        $this->ahora += 120;

        $this->assertNull($estado->pendingRejection());
        $this->assertFalse($estado->noteRejection(403, 'POST /v3/payments', $this->huellaActual()));
        $this->assertFalse($estado->isApiKeyRejected());
    }

    /** Una API Key mala: el rechazo que llega pasado el tiempo mínimo deja la marca y avisa una sola vez. */
    public function testUnRechazoPasadoElMinutoMarcaYAvisaUnaVez(): void
    {
        $this->notifier->expects($this->once())->method('addCritical');
        $this->mailer->expects($this->once())->method('send')->with(401);
        $estado = $this->estado();
        $estado->noteRejection(403, 'POST /v3/payments', $this->huellaActual());
        $this->ahora += 60;

        $this->assertTrue($estado->noteRejection(401, 'GET /v3/merchants/{id}/paymentMethods', $this->huellaActual()));

        $marca = $estado->apiKeyRejection();
        $this->assertSame(401, $marca['code']);
        $this->assertSame($this->ahora + 300, $marca['next_check']);
        $this->assertNull($estado->pendingRejection());

        // Con la marca puesta, otro rechazo la renueva sin avisar de nuevo.
        $this->ahora += 30;
        $this->assertTrue($estado->noteRejection(403, 'POST /v3/payments', $this->huellaActual()));
    }

    /** Lo anotado caduca: un rechazo que llega después empieza de nuevo. */
    public function testElRechazoAnotadoCaduca(): void
    {
        $estado = $this->estado();
        $estado->noteRejection(403, 'POST /v3/payments', $this->huellaActual());

        $this->ahora = self::AHORA + CredentialState::PENDING_TTL;
        $this->assertNotNull($estado->pendingRejection());

        $this->ahora = self::AHORA + CredentialState::PENDING_TTL + 1;
        $this->assertNull($estado->pendingRejection());
        $this->assertFalse($estado->noteRejection(403, 'POST /v3/payments', $this->huellaActual()));
        $this->assertFalse($estado->isApiKeyRejected());
        $this->assertSame($this->ahora, $estado->pendingRejection()['ts']);
    }

    /** Lo anotado vale solo para las credenciales con las que se hizo la llamada. */
    public function testSiCambianLasCredencialesLoAnotadoDejaDeContar(): void
    {
        $estado = $this->estado();
        $estado->noteRejection(403, 'POST /v3/payments', $this->huellaActual());
        $this->config['payment/simplified/api_key'] = 'KEY-2';
        $this->ahora += 120;

        $this->assertNull($estado->pendingRejection());
        $this->assertFalse($estado->noteRejection(403, 'POST /v3/payments', CredentialState::fingerprint('505127', 'KEY-2')));
        $this->assertFalse($estado->isApiKeyRejected());
    }

    public function testUnRechazoDeCredencialesQueYaCambiaronNoSeAnota(): void
    {
        $estado = $this->estado();

        $this->assertFalse($estado->noteRejection(403, 'POST /v3/payments', CredentialState::fingerprint('505127', 'OTRA')));
        $this->assertNull($estado->pendingRejection());
    }

    /** Marcar descarta lo anotado: con la marca, el primer rechazo ya no hace falta. */
    public function testMarcarBorraLoAnotado(): void
    {
        $estado = $this->estado();
        $estado->noteRejection(403, 'POST /v3/payments', $this->huellaActual());
        $this->ahora += 5;
        $estado->markApiKeyRejected(403, 'GET /v3/merchants/{id}/paymentMethods', $this->huellaActual());

        $this->assertTrue($estado->isApiKeyRejected());
        $this->assertNull($estado->pendingRejection());
    }

    /** Con un rechazo anotado, toca volver a consultar pasado el tiempo mínimo y mientras no caduque. */
    public function testConUnRechazoAnotadoTocaConsultarPasadoElMinuto(): void
    {
        $estado = $this->estado();
        $estado->noteRejection(403, 'POST /v3/payments', $this->huellaActual());

        $this->ahora = self::AHORA + 59;
        $this->assertFalse($estado->isRecheckDue());
        $this->ahora = self::AHORA + 60;
        $this->assertTrue($estado->isRecheckDue());
        $this->ahora = self::AHORA + CredentialState::PENDING_TTL + 1;
        $this->assertFalse($estado->isRecheckDue());
    }

    /**
     * El cron corre cada 5 minutos: lo anotado tiene que seguir vigente en la
     * corrida siguiente al tiempo mínimo, y en una más por si esa no responde.
     */
    public function testLoAnotadoSigueVigenteEnLasCorridasDelCronQueLoConfirman(): void
    {
        $cron = 300;
        $this->assertGreaterThanOrEqual(
            CredentialState::PENDING_MIN_INTERVAL + 2 * $cron,
            CredentialState::PENDING_TTL
        );
    }

    /** Una API Key marcada se prueba cada 5 minutos durante la primera hora y después cada hora. */
    public function testCalendarioDeReprueba(): void
    {
        $estado = $this->estado();

        $this->assertSame(300, $estado->recheckDelay(self::AHORA));
        $this->assertSame(300, $estado->recheckDelay(self::AHORA - 3599));
        $this->assertSame(3600, $estado->recheckDelay(self::AHORA - 3600));
        $this->assertSame(3600, $estado->recheckDelay(self::AHORA - 86400));
        $this->assertSame(3600, $estado->recheckDelay(0));
    }

    /** El log del primer rechazo no lleva credenciales. */
    public function testElLogDelRechazoAnotadoNoLlevaCredenciales(): void
    {
        $this->logger->expects($this->once())->method('warning')->with($this->callback(
            fn(string $m) => !str_contains($m, 'KEY-1') && !str_contains($m, '505127') && !str_contains(strtolower($m), 'x-api-key')
        ));

        $this->estado()->noteRejection(403, 'POST /v3/payments', $this->huellaActual());
    }

    /** La marca es de un par de credenciales: otras (las de un sitio web con su propia API Key) no están marcadas. */
    public function testLaMarcaEsSoloDeLasCredencialesRechazadas(): void
    {
        $estado = $this->estado();
        $this->assertFalse($estado->isApiKeyRejectedFor('505127', 'KEY-1'));

        $estado->markApiKeyRejected(403, 'POST /v3/payments', $this->huellaActual());

        $this->assertTrue($estado->isApiKeyRejectedFor('505127', 'KEY-1'));
        $this->assertTrue($estado->isApiKeyRejectedFor(' 505127 ', 'KEY-1'));
        $this->assertFalse($estado->isApiKeyRejectedFor('505127', 'KEY-DEL-SITIO'));
        $this->assertFalse($estado->isApiKeyRejectedFor('999999', 'KEY-1'));
    }
}
