<?php
declare(strict_types=1);

namespace Khipu\Payment\Test\Unit\Model\Config;

use Khipu\Payment\Model\Config\Connector;
use Khipu\Payment\Model\Config\MethodsTable;
use Khipu\Payment\Model\Config\MethodsTableMerger;
use Khipu\Payment\Model\Credentials\CredentialState;
use Khipu\Payment\Model\Refund\RefundException;
use Khipu\Payment\Model\Refund\Service;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * La conexión con la cuenta de Khipu al guardar la configuración: usa las
 * credenciales ya guardadas, no las guarda ni las deshace, y solo toca la tabla
 * de medios cuando Khipu responde bien.
 */
class ConnectorTest extends TestCase
{
    private CredentialState&MockObject $credentials;
    private Service&MockObject $service;
    private MethodsTable&MockObject $tabla;
    private MethodsTableMerger&MockObject $merger;
    private TypeListInterface&MockObject $cacheTypes;
    private ScopeConfigInterface&MockObject $scopeConfig;
    private LoggerInterface&MockObject $logger;
    private CacheInterface&MockObject $cache;
    /** @var array<string,string> lo que hay en la caché */
    private array $enCache = [];
    public int $ahora = 1800000000;

    protected function setUp(): void
    {
        $this->service = $this->createMock(Service::class);
        $this->tabla = $this->createMock(MethodsTable::class);
        $this->merger = $this->createMock(MethodsTableMerger::class);
        $this->cacheTypes = $this->createMock(TypeListInterface::class);
        $this->scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->credentials = $this->createMock(CredentialState::class);
        $this->cache = $this->createMock(CacheInterface::class);
        $this->cache->method('load')->willReturnCallback(fn($id) => $this->enCache[$id] ?? false);
        $this->cache->method('save')->willReturnCallback(function ($data, $id) {
            $this->enCache[$id] = $data;
            return true;
        });
    }

    private function crear(): Connector
    {
        $test = $this;

        return new class (
            $this->service,
            $this->tabla,
            $this->merger,
            $this->cacheTypes,
            $this->scopeConfig,
            $this->logger,
            $this->credentials,
            $this->cache,
            static fn() => $test->ahora
        ) extends Connector {
            private \Closure $reloj;

            public function __construct($a, $b, $c, $d, $e, $f, $g, $h, \Closure $reloj)
            {
                parent::__construct($a, $b, $c, $d, $e, $f, $g, $h);
                $this->reloj = $reloj;
            }

            protected function now(): int
            {
                return ($this->reloj)();
            }
        };
    }

    /** Lo guardado en la configuración (alcance por defecto). */
    private function guardadas(?string $apiKey, ?string $merchantId, ?string $secret, ?string $embebido = null): void
    {
        $this->scopeConfig->method('getValue')->willReturnCallback(static fn($path) => match ($path) {
            'payment/simplified/api_key' => $apiKey,
            'payment/simplified/merchant_id' => $merchantId,
            'payment/simplified/merchant_secret' => $secret,
            'payment/simplified/embedded_payment' => $embebido,
            default => null,
        });
    }

    private function nadaSeToca(): void
    {
        $this->tabla->expects($this->never())->method('save');
        $this->cacheTypes->expects($this->never())->method('cleanType');
        $this->credentials->expects($this->never())->method('clearApiKeyRejection');
        $this->credentials->expects($this->never())->method('markApiKeyRejected');
    }

    public static function sinCredenciales(): array
    {
        return ['nada guardado' => [null, null, null], 'vacías' => ['', ' ', '']];
    }

    /** @dataProvider sinCredenciales */
    public function testSinNingunaCredencialKhipuNoEstaConfiguradoYNoSeLlama(?string $k, ?string $m, ?string $s): void
    {
        $this->guardadas($k, $m, $s);
        $this->service->expects($this->never())->method('getPaymentMethods');
        $this->nadaSeToca();

        $this->assertSame(Connector::NOT_CONFIGURED, $this->crear()->sync());
    }

    public static function credencialesIncompletas(): array
    {
        return [
            'sin API Key' => ['', '505127', 'sec'],
            'sin Merchant_ID' => ['key', '  ', 'sec'],
            'sin Secret' => ['key', '505127', null],
        ];
    }

    /** @dataProvider credencialesIncompletas */
    public function testFaltaUnaCredencialNoSeLlamaAKhipu(?string $k, ?string $m, ?string $s): void
    {
        $this->guardadas($k, $m, $s);
        $this->service->expects($this->never())->method('getPaymentMethods');
        $this->nadaSeToca();

        $this->assertSame(Connector::INCOMPLETE, $this->crear()->sync());
    }

    /** Khipu acepta: tabla fusionada guardada, caché de configuración limpia y aviso de rechazo borrado. */
    public function testKhipuAceptaGuardaLaTablaFusionada(): void
    {
        $this->guardadas(' key ', ' 505127 ', 'sec');
        $deKhipu = [['id' => 'LIGOPAY', 'name' => 'LIGOPAY', 'logo_url' => '']];
        $actual = ['merchant_id' => '505127', 'methods' => []];
        $fusionada = ['merchant_id' => '505127', 'methods' => [['id' => 'LIGOPAY']]];
        $this->service->expects($this->once())->method('getPaymentMethods')
            ->with('505127', 10, 'key')->willReturn($deKhipu);
        $this->tabla->method('get')->willReturn($actual);
        $this->merger->expects($this->once())->method('merge')
            ->with($actual, $deKhipu, '505127', $this->isType('string'), 'embedded')
            ->willReturn($fusionada);
        $this->tabla->expects($this->once())->method('save')->with($fusionada);
        $this->cacheTypes->expects($this->once())->method('cleanType')->with('config');
        $this->credentials->expects($this->once())->method('clearApiKeyRejection');

        $this->assertSame(Connector::ACCEPTED, $this->crear()->sync());
    }

    public static function modosIniciales(): array
    {
        return ['sin valor' => [null, 'embedded'], 'embebido encendido' => ['1', 'embedded'], 'embebido apagado en 2.7.x' => ['0', 'redirect']];
    }

    /** @dataProvider modosIniciales */
    public function testModoInicialSegunEmbebidoGuardado(?string $guardado, string $esperado): void
    {
        $this->guardadas('key', '505127', 'sec', $guardado);
        $this->service->method('getPaymentMethods')->willReturn([self::LIGO]);
        $this->merger->expects($this->once())->method('merge')
            ->with($this->anything(), [self::LIGO], '505127', $this->anything(), $esperado)->willReturn(['methods' => []]);

        $this->crear()->sync();
    }

    public static function rechazos(): array
    {
        return ['403 sin cuerpo' => [403, ''], '403 Forbidden' => [403, 'Forbidden'], '401' => [401, '']];
    }

    /**
     * Khipu rechaza la API Key: la tabla queda como estaba. La marca no se pone
     * aquí: la pone Service después de confirmar con una segunda consulta.
     *
     * @dataProvider rechazos
     */
    public function testKhipuRechazaLaApiKeyYLaTablaSeConserva(int $codigo, string $cuerpo): void
    {
        $this->guardadas('key', '505127', 'sec');
        $this->service->method('getPaymentMethods')
            ->willThrowException(new RefundException('Forbidden', $codigo, $cuerpo));
        $this->credentials->method('isApiKeyRejected')->willReturn(true);
        $this->merger->expects($this->never())->method('merge');
        $this->nadaSeToca();
        $this->logger->expects($this->once())->method('warning')->with(
            $this->anything(),
            $this->callback(static fn(array $c) => !in_array('key', $c, true) && !in_array('sec', $c, true))
        );

        $this->assertSame(Connector::REJECTED, $this->crear()->sync());
    }

    /** Un rechazo que la segunda consulta no confirmó (sin marca) no se informa como rechazo. */
    public function testUnRechazoSinConfirmarCuentaComoSinRespuesta(): void
    {
        $this->guardadas('key', '505127', 'sec');
        $this->service->method('getPaymentMethods')->willThrowException(new RefundException('Forbidden', 403, ''));
        $this->credentials->method('isApiKeyRejected')->willReturn(false);
        $this->nadaSeToca();

        $this->assertSame(Connector::UNAVAILABLE, $this->crear()->sync());
    }

    public static function sinRespuesta(): array
    {
        return [
            'sin conexión' => [0, null],
            'error de Khipu' => [503, '{"message":"x"}'],
            '403 con otro cuerpo' => [403, '{"message":"cuenta bloqueada"}'],
            'respuesta mal formada' => [200, ''],
        ];
    }

    /** Khipu no responde o falla por otra causa: la tabla queda como estaba. @dataProvider sinRespuesta */
    public function testSiKhipuNoRespondeLaTablaSeConserva(int $codigo, ?string $cuerpo): void
    {
        $this->guardadas('key', '505127', 'sec');
        $this->service->method('getPaymentMethods')
            ->willThrowException(new RefundException('timeout', $codigo, $cuerpo));
        $this->merger->expects($this->never())->method('merge');
        $this->nadaSeToca();

        $this->assertSame(Connector::UNAVAILABLE, $this->crear()->sync());
    }

    // --- Lista de medios con caché y tabla del panel ---------------------------

    private const NAVE = ['id' => 'NAVE', 'name' => 'NAVE', 'logo_url' => ''];
    private const LIGO = ['id' => 'LIGOPAY', 'name' => 'LIGOPAY', 'logo_url' => ''];

    public function testSinCredencialesNoSeConsultaNiSeRompe(): void
    {
        $this->guardadas(null, null, null);
        $guardada = ['merchant_id' => '505127', 'methods' => []];
        $this->tabla->method('get')->willReturn($guardada);
        $this->service->expects($this->never())->method('getPaymentMethods');
        $this->cache->expects($this->never())->method('save');

        $c = $this->crear();
        $this->assertNull($c->accountMethods());
        $this->assertSame($guardada, $c->preview());
    }

    /** El panel consulta a Khipu cada vez que arma la tabla: no hay vigencia de caché. */
    /**
     * Al guardar, un rechazo confirmado solo queda anotado: la tabla se conserva
     * y el resultado dice que la API Key se va a volver a comprobar.
     */
    public function testAlGuardarUnRechazoConfirmadoSoloQuedaAnotado(): void
    {
        $this->guardadas('key', '505127', 'sec');
        $this->service->method('getPaymentMethods')->willThrowException(new RefundException('Forbidden', 403, ''));
        $this->credentials->method('isApiKeyRejected')->willReturn(false);
        $this->credentials->method('pendingRejection')->willReturn(['ts' => 1, 'fp' => 'x']);
        $this->credentials->expects($this->never())->method('markApiKeyRejected');
        $this->nadaSeToca();

        $this->assertSame(Connector::REJECTED_PENDING, $this->crear()->sync());
    }

    /** Un 403 suelto que Service no confirmó (nada anotado ni marcado) cuenta como «Khipu no respondió». */
    public function testAlGuardarUnRechazoSinConfirmarNoEsRechazo(): void
    {
        $this->guardadas('key', '505127', 'sec');
        $this->service->method('getPaymentMethods')->willThrowException(new RefundException('Forbidden', 403, ''));
        $this->credentials->method('isApiKeyRejected')->willReturn(false);
        $this->credentials->method('pendingRejection')->willReturn(null);
        $this->nadaSeToca();

        $this->assertSame(Connector::UNAVAILABLE, $this->crear()->sync());
    }

    public function testCadaAperturaDelPanelConsultaAKhipu(): void
    {
        $this->guardadas('key', '505127', 'sec');
        $this->service->expects($this->exactly(3))->method('getPaymentMethods')
            ->with('505127', 5, 'key')
            ->willReturnOnConsecutiveCalls([self::LIGO], [self::LIGO, self::NAVE], [self::NAVE]);
        $c = $this->crear();

        $this->assertSame([self::LIGO], $c->accountMethods()['methods']);
        $this->assertSame([self::LIGO, self::NAVE], $c->accountMethods()['methods']);
        $this->ahora += 1;
        $this->assertSame([self::NAVE], $c->accountMethods()['methods']);
        $this->assertFalse($c->previewFailed());
    }

    /** Si Khipu falla se usa la última lista buena y el panel puede avisarlo; el fallo no se recuerda. */
    public function testSiKhipuFallaSeUsaLaUltimaListaBuenaYSeAvisa(): void
    {
        $this->guardadas('key', '505127', 'sec');
        $llamadas = 0;
        $this->service->method('getPaymentMethods')->willReturnCallback(function () use (&$llamadas) {
            $llamadas++;
            if ($llamadas === 2 || $llamadas === 3) {
                throw new RefundException('timeout', 0);
            }
            return $llamadas === 1 ? [self::LIGO] : [self::LIGO, self::NAVE];
        });
        $this->logger->expects($this->exactly(2))->method('warning');
        $c = $this->crear();

        $primera = $c->accountMethods();
        $this->assertFalse($c->previewFailed());
        $this->ahora += 30;
        $this->assertSame($primera, $c->accountMethods());      // falla: la lista buena, con su fecha
        $this->assertTrue($c->previewFailed());
        $this->assertSame($primera, $c->accountMethods());      // falla otra vez: se vuelve a consultar
        $this->assertTrue($c->previewFailed());
        $this->assertSame([self::LIGO, self::NAVE], $c->accountMethods()['methods']);
        $this->assertFalse($c->previewFailed());
        $this->assertSame(4, $llamadas);
    }

    public function testSiKhipuFallaYNoHayUltimoBuenoNoHayLista(): void
    {
        $this->guardadas('key', '505127', 'sec');
        $guardada = ['merchant_id' => '505127', 'methods' => [['id' => 'LIGOPAY']]];
        $this->tabla->method('get')->willReturn($guardada);
        $this->service->expects($this->exactly(2))->method('getPaymentMethods')
            ->willThrowException(new \RuntimeException('boom'));
        $this->merger->expects($this->never())->method('merge');
        $c = $this->crear();

        $this->assertNull($c->accountMethods());
        $this->assertTrue($c->previewFailed());
        $this->assertSame($guardada, $c->preview());
    }

    public static function respuestasSinMedios(): array
    {
        return [
            'lista vacía' => [[]],
            'solo medios que el plugin no ofrece' => [[['id' => 'DIRECT_DEBIT', 'name' => 'PAC', 'logo_url' => '']]],
        ];
    }

    /**
     * Khipu responde bien pero sin medios que ofrecer: cuenta como consulta
     * fallida. No pisa la última lista buena y el panel avisa.
     *
     * @dataProvider respuestasSinMedios
     */
    public function testUnaRespuestaSinMediosNoPisaLaUltimaListaBuena(array $sinMedios): void
    {
        $this->guardadas('key', '505127', 'sec');
        $this->service->expects($this->exactly(2))->method('getPaymentMethods')
            ->willReturnOnConsecutiveCalls([self::LIGO], $sinMedios);
        $c = $this->crear();

        $buena = $c->accountMethods();
        $this->assertSame($buena, $c->accountMethods());
        $this->assertTrue($c->previewFailed());
        $this->assertSame($buena, $c->accountMethods(false));
    }

    /** @dataProvider respuestasSinMedios */
    public function testUnaRespuestaSinMediosYSinListaAnteriorDejaLaTablaGuardada(array $sinMedios): void
    {
        $this->guardadas('key', '505127', 'sec');
        $guardada = ['merchant_id' => '505127', 'methods' => [['id' => 'LIGOPAY']]];
        $this->tabla->method('get')->willReturn($guardada);
        $this->service->method('getPaymentMethods')->willReturn($sinMedios);
        $this->merger->expects($this->never())->method('merge');
        $this->cache->expects($this->never())->method('save');
        $c = $this->crear();

        $this->assertSame($guardada, $c->preview());
        $this->assertTrue($c->previewFailed());
    }

    /** Al guardar, una respuesta sin medios no reemplaza la tabla guardada. */
    public function testSyncConUnaRespuestaSinMediosConservaLaTabla(): void
    {
        $this->guardadas('key', '505127', 'sec');
        $this->service->method('getPaymentMethods')->willReturn([]);
        $this->nadaSeToca();
        $this->cache->expects($this->never())->method('save');

        $this->assertSame(Connector::UNAVAILABLE, $this->crear()->sync());
    }

    public function testInformaSiLaApiKeyEstaMarcadaComoRechazada(): void
    {
        $this->credentials->method('isApiKeyRejected')->willReturnOnConsecutiveCalls(false, true);
        $c = $this->crear();

        $this->assertFalse($c->apiKeyRejected());
        $this->assertTrue($c->apiKeyRejected());
    }

    /** @dataProvider estadosDelRechazo */
    public function testInformaSiHayUnRechazoAnotadoSinMarca(bool $marcada, ?array $anotado, bool $esperado): void
    {
        $this->credentials->method('isApiKeyRejected')->willReturn($marcada);
        $this->credentials->method('pendingRejection')->willReturn($anotado);

        $this->assertSame($esperado, $this->crear()->apiKeyRejectionPending());
    }

    public static function estadosDelRechazo(): array
    {
        return [
            'nada' => [false, null, false],
            'anotado' => [false, ['ts' => 1, 'fp' => 'x'], true],
            'marcada' => [true, null, false],
        ];
    }

    /** La última lista buena de una cuenta no se le sirve a otra. */
    public function testOtrasCredencialesNoUsanLaListaDeLasAnteriores(): void
    {
        $actual = ['key', '505127'];
        $this->scopeConfig->method('getValue')->willReturnCallback(static function ($path) use (&$actual) {
            return match ($path) {
                'payment/simplified/api_key' => $actual[0],
                'payment/simplified/merchant_id' => $actual[1],
                default => null,
            };
        });
        $this->service->expects($this->once())->method('getPaymentMethods')->willReturn([self::LIGO]);
        $c = $this->crear();

        $c->accountMethods();
        $this->assertSame([self::LIGO], $c->accountMethods(false)['methods']);
        $actual = ['otra-key', '505127'];
        $this->assertNull($c->accountMethods(false));
        $actual = ['key', '999'];
        $this->assertNull($c->accountMethods(false));
        foreach (array_keys($this->enCache) as $clave) {
            $this->assertStringNotContainsString('key', substr($clave, strlen('khipu_account_methods_')));
        }
    }

    /** Con la API Key marcada como rechazada también se consulta; mientras siga rechazada se usa el último bueno. */
    public function testConLaApiKeyRechazadaElPanelConsultaIgual(): void
    {
        $this->guardadas('key', '505127', 'sec');
        $rechazada = false;
        $this->credentials->method('isApiKeyRejected')->willReturnCallback(static function () use (&$rechazada) {
            return $rechazada;
        });
        $this->service->expects($this->exactly(3))->method('getPaymentMethods')->willReturnOnConsecutiveCalls(
            [self::LIGO],
            $this->throwException(new RefundException('Forbidden', 403, '')),
            [self::LIGO, self::NAVE]
        );
        $c = $this->crear();

        $c->accountMethods();
        $rechazada = true;
        $this->ahora += 5000;
        // Sigue rechazada: se muestra la última lista buena.
        $this->assertSame([self::LIGO], $c->accountMethods()['methods']);
        $this->assertTrue($c->previewFailed());
        // Khipu ya la acepta (Service borra la marca con el 2xx): lista al día, sin cron.
        $this->assertSame([self::LIGO, self::NAVE], $c->accountMethods()['methods']);
        $this->assertFalse($c->previewFailed());
    }

    /** Sin consultar: se entrega la última lista buena en caché y nunca se llama a Khipu. */
    public function testSinConsultarSoloSeUsaLaCache(): void
    {
        $this->guardadas('key', '505127', 'sec');
        $this->service->expects($this->once())->method('getPaymentMethods')->willReturn([self::LIGO]);
        $c = $this->crear();

        $this->assertNull($c->accountMethods(false));
        $c->accountMethods();
        $this->assertSame([self::LIGO], $c->accountMethods(false)['methods']);
        $this->ahora += 5000;
        $this->assertSame([self::LIGO], $c->accountMethods(false)['methods']);
    }

    public function testLaTablaSinConsultarEsLaGuardadaSiNoHayCache(): void
    {
        $this->guardadas('key', '505127', 'sec');
        $guardada = ['merchant_id' => '505127', 'methods' => [['id' => 'LIGOPAY']]];
        $this->tabla->method('get')->willReturn($guardada);
        $this->service->expects($this->never())->method('getPaymentMethods');
        $this->merger->expects($this->never())->method('merge');

        $this->assertSame($guardada, $this->crear()->preview(false));
    }

    /** La tabla del panel es la guardada fusionada con la lista; no se guarda nada. */
    public function testLaTablaDelPanelFusionaSinGuardar(): void
    {
        $this->guardadas('key', '505127', 'sec');
        $guardada = ['merchant_id' => '505127', 'methods' => [['id' => 'LIGOPAY']]];
        $fusionada = ['merchant_id' => '505127', 'methods' => [['id' => 'LIGOPAY'], ['id' => 'NAVE', 'new' => true]]];
        $this->tabla->method('get')->willReturn($guardada);
        $this->service->method('getPaymentMethods')->willReturn([self::LIGO, self::NAVE]);
        $this->merger->expects($this->once())->method('merge')
            ->with($guardada, [self::LIGO, self::NAVE], '505127', gmdate(\DATE_ATOM, $this->ahora), 'embedded')
            ->willReturn($fusionada);
        $this->tabla->expects($this->never())->method('save');
        $this->cacheTypes->expects($this->never())->method('cleanType');

        $this->assertSame($fusionada, $this->crear()->preview());
    }

    /** Al guardar (sin consultar) la tabla lleva la fecha de la consulta que hizo el panel al abrirse. */
    public function testAlGuardarLaFechaEsLaDeLaConsultaDelPanel(): void
    {
        $this->guardadas('key', '505127', 'sec');
        $this->service->expects($this->once())->method('getPaymentMethods')->willReturn([self::LIGO]);
        $fechas = [];
        $this->merger->method('merge')->willReturnCallback(function ($a, $b, $c, $fecha) use (&$fechas) {
            $fechas[] = $fecha;
            return ['methods' => []];
        });
        $c = $this->crear();

        $c->preview();
        $this->ahora += 120;
        $c->preview(false);
        $this->assertSame($fechas[0], $fechas[1]);
    }

    /** Un error inesperado al fusionar no rompe la página: se muestra la guardada. */
    public function testLaTablaDelPanelNuncaLanza(): void
    {
        $this->guardadas('key', '505127', 'sec');
        $guardada = ['merchant_id' => '505127', 'methods' => []];
        $this->tabla->method('get')->willReturn($guardada);
        $this->service->method('getPaymentMethods')->willReturn([self::LIGO]);
        $this->merger->method('merge')->willThrowException(new \TypeError('boom'));
        $this->logger->expects($this->once())->method('warning');

        $this->assertSame($guardada, $this->crear()->preview());
    }

    /** Si la caché falla al leer o al escribir, la lista igual se entrega. */
    public function testUnFalloDeLaCacheNoCambiaElResultado(): void
    {
        $this->guardadas('key', '505127', 'sec');
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('load')->willThrowException(new \RuntimeException('redis'));
        $cache->method('save')->willThrowException(new \RuntimeException('redis'));
        $this->cache = $cache;
        $this->service->method('getPaymentMethods')->willReturn([self::LIGO]);
        $c = $this->crear();

        $this->assertSame([self::LIGO], $c->accountMethods()['methods']);
        $this->assertNull($c->accountMethods(false));
    }

    /** Guardar con credenciales nuevas consulta y deja la lista como última buena. */
    public function testSyncConsultaYDejaLaListaComoUltimaBuena(): void
    {
        $this->guardadas('key', '505127', 'sec');
        $this->service->expects($this->exactly(2))->method('getPaymentMethods')
            ->willReturnOnConsecutiveCalls([self::LIGO], [self::LIGO, self::NAVE]);
        $this->merger->method('merge')->willReturn(['methods' => []]);
        $c = $this->crear();

        $c->accountMethods();
        $this->assertSame(Connector::ACCEPTED, $c->sync());
        $this->assertSame([self::LIGO, self::NAVE], $c->accountMethods(false)['methods']);
    }

    /** Si el guardado no obtiene respuesta, la última lista buena se conserva. */
    public function testSyncFallidoConservaLaUltimaListaBuena(): void
    {
        $this->guardadas('key', '505127', 'sec');
        $llamadas = 0;
        $this->service->method('getPaymentMethods')->willReturnCallback(function () use (&$llamadas) {
            if (++$llamadas === 1) {
                return [self::LIGO];
            }
            throw new RefundException('timeout', 0);
        });
        $c = $this->crear();

        $c->accountMethods();
        $this->assertSame(Connector::UNAVAILABLE, $c->sync());
        $this->assertSame([self::LIGO], $c->accountMethods(false)['methods']);
        $this->assertSame(2, $llamadas);
    }

    /** El conector ya no escribe credenciales: no tiene con qué. */
    public function testElConectorNoEscribeCredenciales(): void
    {
        $tipos = array_map(
            static fn(\ReflectionParameter $p) => (string) $p->getType(),
            (new \ReflectionMethod(Connector::class, '__construct'))->getParameters()
        );

        $this->assertNotContains(\Magento\Framework\App\Config\Storage\WriterInterface::class, $tipos);
    }
}
