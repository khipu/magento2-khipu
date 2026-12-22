<?php
declare(strict_types=1);

namespace Khipu\Payment\Test\Unit\Model\Refund;

use Khipu\Payment\Model\Credentials\CredentialState;
use Khipu\Payment\Model\Refund\RefundException;
use Khipu\Payment\Model\Refund\Service;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\HTTP\ClientInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ServiceTest extends TestCase
{
    /** @var CredentialState&\PHPUnit\Framework\MockObject\MockObject */
    private $credenciales;

    private ClientInterface&MockObject $http;
    private Service $service;

    protected function setUp(): void
    {
        $this->http = $this->createMock(ClientInterface::class);

        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturn('LA-API-KEY');

        $this->credenciales = $this->createMock(CredentialState::class);
        $this->service = new Service($this->http, $scopeConfig, $this->credenciales);
    }

    /** Respuesta 200 completa del endpoint de reversas, tal como la manda Khipu. */
    private function bodyDeReversa(array $override = []): string
    {
        return (string) json_encode($override + [
            'id' => 'b31bd9aa-273b-4aed-9516-85866d47a931',
            'payment_id' => 'bdrxk4mn9wqz',
            'refunded_amount' => '205.0000',
            'total_refunded' => '205.0000',
            'remaining' => '0.0000',
            'currency' => 'CLP',
        ]);
    }

    public function testReversaExitosaDevuelveElObjetoDeLaRespuesta(): void
    {
        $this->http->method('getStatus')->willReturn(200);
        $this->http->method('getBody')->willReturn(
            $this->bodyDeReversa(['message' => 'La reversa está en proceso.'])
        );

        $r = $this->service->refund('bdrxk4mn9wqz', 'partial', '205');

        $this->assertSame('b31bd9aa-273b-4aed-9516-85866d47a931', $r->id);
        $this->assertSame('0.0000', $r->remaining);
        $this->assertSame('La reversa está en proceso.', $r->message);
    }

    public function testMandaElBodyEsperadoAlEndpointDeReversas(): void
    {
        $this->http->expects($this->once())
            ->method('post')
            ->with(
                'https://payment-api.khipu.com/v3/refunds',
                json_encode(['type' => 'partial', 'payment_id' => 'bdrxk4mn9wqz', 'amount' => '205'])
            );
        $this->http->method('getStatus')->willReturn(200);
        $this->http->method('getBody')->willReturn($this->bodyDeReversa());

        $this->service->refund('bdrxk4mn9wqz', 'partial', '205');
    }

    public function testTypeFullNoIncluyeElCampoAmount(): void
    {
        $this->http->expects($this->once())
            ->method('post')
            ->with(
                $this->anything(),
                json_encode(['type' => 'full', 'payment_id' => 'bdrxk4mn9wqz'])
            );
        $this->http->method('getStatus')->willReturn(200);
        $this->http->method('getBody')->willReturn($this->bodyDeReversa());

        $this->service->refund('bdrxk4mn9wqz', 'full');
    }

    public function testError400NormalizaLosMensajesDeErrors(): void
    {
        $body = json_encode([
            'status' => 400,
            'message' => 'Error de validación',
            'errors' => [
                ['field' => 'payment_id', 'message' => 'El pago con ID bdrxk4mn9wqz no es reembolsable'],
                ['field' => 'amount', 'message' => 'El monto excede el saldo reembolsable del pago'],
            ],
        ]);
        $this->http->method('getStatus')->willReturn(400);
        $this->http->method('getBody')->willReturn($body);

        try {
            $this->service->refund('bdrxk4mn9wqz', 'partial', '999');
            $this->fail('Se esperaba una RefundException');
        } catch (RefundException $e) {
            $this->assertSame(
                'El pago con ID bdrxk4mn9wqz no es reembolsable El monto excede el saldo reembolsable del pago',
                $e->getMessage()
            );
            $this->assertSame(400, $e->getHttpCode());
            $this->assertSame($body, $e->getRawBody());
        }
    }

    public function testError400SinBodyUsaElCodigoHttp(): void
    {
        $this->http->method('getStatus')->willReturn(400);
        $this->http->method('getBody')->willReturn('');

        $this->expectException(RefundException::class);
        $this->expectExceptionMessage('Error HTTP 400');

        $this->service->refund('bdrxk4mn9wqz', 'partial', '205');
    }

    public function testRespuesta200ConBodyNoJsonEsError(): void
    {
        $this->http->method('getStatus')->willReturn(200);
        $this->http->method('getBody')->willReturn('<html>gateway timeout</html>');

        $this->expectException(RefundException::class);
        $this->expectExceptionMessage('Respuesta inválida de Khipu');

        $this->service->refund('bdrxk4mn9wqz', 'partial', '205');
    }

    // --- N-1: json_encode() puede devolver `false` (bytes no-UTF-8), no `null` ---

    /**
     * Antes de N-1, un `false` de json_encode() se colaba a request(), que bajo
     * strict_types=1 declara `?string $body`: eso era un TypeError fatal, no una
     * RefundException. El http mock ni debería llegar a invocarse.
     */
    public function testCuerpoConBytesNoUtf8EnRefundEsErrorManejadoNoFatal(): void
    {
        $this->http->expects($this->never())->method('post');

        try {
            $this->service->refund("bdrxk4mn9wqz\xB1", 'partial', '205');
            $this->fail('Se esperaba una RefundException');
        } catch (RefundException $e) {
            $this->assertStringContainsString('codificación inválida', $e->getMessage());
        }
    }

    public function testExcepcionDeRedSeTraduceAHttpCodeCero(): void
    {
        $this->http->method('post')->willThrowException(new \Exception('Connection timed out'));

        try {
            $this->service->refund('bdrxk4mn9wqz', 'partial', '205');
            $this->fail('Se esperaba una RefundException');
        } catch (RefundException $e) {
            $this->assertSame(0, $e->getHttpCode());
        }
    }

    public function testSaldoDeBilleteraDevuelveElObjeto(): void
    {
        $this->http->method('getStatus')->willReturn(200);
        $this->http->method('getBody')->willReturn(json_encode([
            'balance' => '12000.0000',
            'currency' => 'CLP',
            'add_funds_url' => 'https://khipu.com/dashboard/bills',
        ]));

        $b = $this->service->getWalletBalance();

        $this->assertSame('12000.0000', $b->balance);
        $this->assertSame('https://khipu.com/dashboard/bills', $b->add_funds_url);
    }

    // --- C-3: un 200 con JSON válido pero sin los campos del endpoint NO es éxito ---

    /**
     * El caso del brief: un proxy/WAF/portal cautivo responde 200 con
     * {"message":"..."}. Sin esta validación, Simplified marcaba el pedido como
     * reembolsado con cero pesos devueltos.
     */
    public function testReversaCon200DeUnProxyNoPasaComoExito(): void
    {
        $this->http->method('getStatus')->willReturn(200);
        $this->http->method('getBody')->willReturn('{"message":"Service temporarily unavailable"}');

        try {
            $this->service->refund('bdrxk4mn9wqz', 'partial', '205');
            $this->fail('Se esperaba una RefundException');
        } catch (RefundException $e) {
            $this->assertStringContainsString('POST /v3/refunds', $e->getMessage());
            // No basta con buscar "id": esa subcadena ya aparece dentro de
            // "inválida", así que el assert pasaría aunque el campo faltante no
            // fuera "id". Se exige la frase completa que produce exigirCampos().
            $this->assertStringContainsString('falta el campo obligatorio "id"', $e->getMessage());
            $this->assertStringContainsString('Service temporarily unavailable', (string) $e->getRawBody());
        }
    }

    /**
     * @dataProvider camposObligatoriosDeLaReversa
     */
    public function testReversaSinUnCampoObligatorioEsError(string $campo): void
    {
        $body = json_decode($this->bodyDeReversa(), true);
        unset($body[$campo]);

        $this->http->method('getStatus')->willReturn(200);
        $this->http->method('getBody')->willReturn((string) json_encode($body));

        $this->expectException(RefundException::class);
        $this->expectExceptionMessage(sprintf('falta el campo obligatorio "%s"', $campo));

        $this->service->refund('bdrxk4mn9wqz', 'partial', '205');
    }

    public static function camposObligatoriosDeLaReversa(): array
    {
        return [
            ['id'],
            ['payment_id'],
            ['refunded_amount'],
            ['total_refunded'],
            ['remaining'],
        ];
    }

    public function testReversaConIdVacioEsError(): void
    {
        $this->http->method('getStatus')->willReturn(200);
        $this->http->method('getBody')->willReturn($this->bodyDeReversa(['id' => '   ']));

        $this->expectException(RefundException::class);
        $this->expectExceptionMessage('falta el campo obligatorio "id"');

        $this->service->refund('bdrxk4mn9wqz', 'partial', '205');
    }

    public function testSaldoSinElCampoBalanceEsError(): void
    {
        $this->http->method('getStatus')->willReturn(200);
        $this->http->method('getBody')->willReturn('{"currency":"CLP"}');

        $this->expectException(RefundException::class);
        $this->expectExceptionMessage('falta el campo obligatorio "balance"');

        $this->service->getWalletBalance();
    }

    // ------------------------------------------------------------------
    // deletePayment()
    // ------------------------------------------------------------------

    public function testDeletePaymentMandaUnDeleteAlEndpointDelPago(): void
    {
        $opciones = [];
        $this->http->method('setOption')->willReturnCallback(
            static function ($nombre, $valor) use (&$opciones): void {
                $opciones[$nombre] = $valor;
            }
        );
        $this->http->expects($this->once())
            ->method('get')
            ->with('https://payment-api.khipu.com/v3/payments/bdrxk4mn9wqz')
            ->willReturnCallback(function () use (&$opciones): void {
                $this->assertSame('DELETE', $opciones[CURLOPT_CUSTOMREQUEST] ?? null);
            });
        $this->http->method('getStatus')->willReturn(200);
        $this->http->method('getBody')->willReturn('{"message":"Pago eliminado"}');

        $this->service->deletePayment('bdrxk4mn9wqz');
    }

    public function testDeletePaymentLimpiaLaOpcionDeMetodoAunqueFalle(): void
    {
        $this->http->method('get')->willThrowException(new \Exception('Connection timed out'));
        $this->http->expects($this->once())->method('setOptions')->with([]);

        $this->expectException(RefundException::class);

        $this->service->deletePayment('bdrxk4mn9wqz');
    }

    public function testDeletePaymentAceptaRespuesta204SinCuerpo(): void
    {
        $this->http->method('getStatus')->willReturn(204);
        $this->http->method('getBody')->willReturn('');

        $this->service->deletePayment('bdrxk4mn9wqz');
        $this->addToAssertionCount(1);
    }

    public function testDeletePaymentAcepta200SinCuerpo(): void
    {
        $this->http->method('getStatus')->willReturn(200);
        $this->http->method('getBody')->willReturn('');

        $this->service->deletePayment('bdrxk4mn9wqz');
        $this->addToAssertionCount(1);
    }

    public function testDeletePaymentConPagoInexistenteLanzaConCodigo404(): void
    {
        $this->http->method('getStatus')->willReturn(404);
        $this->http->method('getBody')->willReturn('{"message":"Not found"}');

        try {
            $this->service->deletePayment('bdrxk4mn9wqz');
            $this->fail('Se esperaba una RefundException');
        } catch (RefundException $e) {
            $this->assertSame(404, $e->getHttpCode());
        }
    }

    public function testDeletePaymentConPagoYaPagadoLanzaConElCodigoDeKhipu(): void
    {
        $this->http->method('getStatus')->willReturn(400);
        $this->http->method('getBody')->willReturn('{"message":"El pago no se puede eliminar"}');

        try {
            $this->service->deletePayment('bdrxk4mn9wqz');
            $this->fail('Se esperaba una RefundException');
        } catch (RefundException $e) {
            $this->assertSame(400, $e->getHttpCode());
        }
    }

    // ------------------------------------------------------------------
    // getPaymentMethodIds()
    // ------------------------------------------------------------------

    public function testGetPaymentMethodIdsDevuelveLosIdsDeLaCuenta(): void
    {
        $this->http->expects($this->once())
            ->method('get')
            ->with('https://payment-api.khipu.com/v3/merchants/505127/paymentMethods');
        $this->http->expects($this->once())->method('setTimeout')->with(5);
        $this->http->method('getStatus')->willReturn(200);
        $this->http->method('getBody')->willReturn((string) json_encode([
            'paymentMethods' => [
                ['id' => 'LIGOPAY', 'name' => 'LIGOPAY', 'logo_url' => ''],
                ['id' => 'SIMPLIFIED_TRANSFER', 'name' => 'SIMPLIFIED_TRANSFER', 'logo_url' => ''],
            ],
        ]));

        $this->assertSame(
            ['LIGOPAY', 'SIMPLIFIED_TRANSFER'],
            $this->service->getPaymentMethodIds('505127', 5)
        );
    }

    public function testGetPaymentMethodIdsSinElCampoEsError(): void
    {
        $this->http->method('getStatus')->willReturn(200);
        $this->http->method('getBody')->willReturn('{"message":"ok"}');

        $this->expectException(RefundException::class);
        $this->expectExceptionMessage('paymentMethods');

        $this->service->getPaymentMethodIds('505127', 5);
    }

    // ------------------------------------------------------------------
    // getPaymentMethods()
    // ------------------------------------------------------------------

    public function testGetPaymentConsultaElCobroYDevuelveSuEstado(): void
    {
        $this->http->method('getStatus')->willReturn(200);
        $this->http->method('getBody')->willReturn(
            '{"payment_id":"hwfx0sgbgcbt","status":"pending","expires_date":"2026-10-23T19:09:45.354Z",'
            . '"payment_url":"https://khipu.com/payment/info/hwfx0sgbgcbt"}'
        );
        $this->http->expects($this->once())->method('get')
            ->with('https://payment-api.khipu.com/v3/payments/hwfx0sgbgcbt');

        $pago = $this->service->getPayment('hwfx0sgbgcbt');

        $this->assertSame('pending', $pago->status);
        $this->assertSame('https://khipu.com/payment/info/hwfx0sgbgcbt', $pago->payment_url);
    }

    public function testGetPaymentSinEstadoEsRespuestaInvalida(): void
    {
        $this->http->method('getStatus')->willReturn(200);
        $this->http->method('getBody')->willReturn('{"payment_id":"hwfx0sgbgcbt"}');

        $this->expectException(RefundException::class);
        $this->service->getPayment('hwfx0sgbgcbt');
    }

    // ------------------------------------------------------------------
    // classifyPaymentError(): qué significa que la consulta de un cobro falle
    // ------------------------------------------------------------------

    /** @dataProvider codigosHttp */
    public function testClasificaElErrorDeLaConsultaPorElCodigoHttp(int $codigo, string $esperado): void
    {
        $this->assertSame($esperado, Service::classifyPaymentError($codigo));
    }

    public static function codigosHttp(): array
    {
        return [
            '404: no dice nada del cobro (ruta, proxy); Khipu usa 400 para un id inexistente' => [404, Service::PAYMENT_UNKNOWN],
            '400: esta cuenta no lo reconoce' => [400, Service::PAYMENT_NOT_OURS],
            '401: credenciales rechazadas, no se sabe' => [401, Service::PAYMENT_UNKNOWN],
            '403: credenciales rechazadas, no se sabe' => [403, Service::PAYMENT_UNKNOWN],
            '429: demasiadas solicitudes' => [429, Service::PAYMENT_UNKNOWN],
            '500' => [500, Service::PAYMENT_UNKNOWN],
            '503' => [503, Service::PAYMENT_UNKNOWN],
            '0: sin respuesta (red, timeout)' => [0, Service::PAYMENT_UNKNOWN],
            '200 que no trae un cobro' => [200, Service::PAYMENT_UNKNOWN],
            '409 u otro 4xx' => [409, Service::PAYMENT_UNKNOWN],
        ];
    }

    /**
     * Confirmado por Khipu: solo el 400 significa "cobro de otra cuenta" (o id
     * inexistente); el 403 es API key rechazada y Khipu no responde 401. La
     * lista vive en Service::NOT_OURS_HTTP_CODES; este test fija su valor y
     * muestra por qué no se amplía.
     */
    public function testLaListaDeCodigosDeCobroAjenoEsElUnicoInterruptor(): void
    {
        $this->assertSame([400], Service::NOT_OURS_HTTP_CODES);

        // Con la lista de hoy.
        $this->assertSame(Service::PAYMENT_UNKNOWN, Service::classifyPaymentError(401));
        $this->assertSame(Service::PAYMENT_UNKNOWN, Service::classifyPaymentError(403));

        // Con [400, 401, 403].
        $amplia = [400, 401, 403];
        $this->assertSame(Service::PAYMENT_NOT_OURS, Service::classifyPaymentError(400, $amplia));
        $this->assertSame(Service::PAYMENT_NOT_OURS, Service::classifyPaymentError(401, $amplia));
        $this->assertSame(Service::PAYMENT_NOT_OURS, Service::classifyPaymentError(403, $amplia));
        // Lo demás no cambia.
        $this->assertSame(Service::PAYMENT_UNKNOWN, Service::classifyPaymentError(404, $amplia));
        $this->assertSame(Service::PAYMENT_UNKNOWN, Service::classifyPaymentError(429, $amplia));
        $this->assertSame(Service::PAYMENT_UNKNOWN, Service::classifyPaymentError(0, $amplia));
    }

    /**
     * El cuerpo de un error nunca se lee como estado del cobro: un 400 cuyo JSON
     * trae "status" lanza con el código HTTP, no devuelve un cobro "en curso".
     *
     * @dataProvider erroresConStatusEnElCuerpo
     */
    public function testUnErrorCuyoCuerpoTraeStatusNoSeLeeComoCobro(int $codigo, string $cuerpo): void
    {
        $this->http->method('getStatus')->willReturn($codigo);
        $this->http->method('getBody')->willReturn($cuerpo);

        try {
            $this->service->getPayment('hwfx0sgbgcbt');
            $this->fail('Debía lanzar');
        } catch (RefundException $e) {
            $this->assertSame($codigo, $e->getHttpCode());
        }
    }

    public static function erroresConStatusEnElCuerpo(): array
    {
        return [
            '400 con status numérico' => [400, '{"status":400,"message":"Error de validación"}'],
            '401' => [401, '{"status":401,"message":"Unauthorized"}'],
            '403' => [403, '{"status":403,"message":"Forbidden"}'],
            '429' => [429, '{"status":429,"message":"Too Many Requests"}'],
            '500 con status de texto' => [500, '{"status":"verifying","payment_id":"hwfx0sgbgcbt"}'],
        ];
    }

    /** Un 200 cuyo cuerpo es un error (proxy, WAF) tampoco es un cobro: lanza, y se clasifica como "no se sabe". */
    public function testUn200ConCuerpoDeErrorNoEsUnCobro(): void
    {
        $this->http->method('getStatus')->willReturn(200);
        $this->http->method('getBody')->willReturn('{"status":400,"message":"Error de validación"}');

        try {
            $this->service->getPayment('hwfx0sgbgcbt');
            $this->fail('Debía lanzar');
        } catch (RefundException $e) {
            $this->assertSame(Service::PAYMENT_UNKNOWN, Service::classifyPaymentError($e->getHttpCode()));
        }
    }

    /** Khipu responde 400 ("Error de validación") a un cobro que no existe. */
    public function testGetPaymentDeUnCobroInexistenteLanzaConElCodigo(): void
    {
        $this->http->method('getStatus')->willReturn(400);
        $this->http->method('getBody')->willReturn('{"status":400,"message":"Error de validación"}');

        try {
            $this->service->getPayment('noexiste123x');
            $this->fail('Debía lanzar');
        } catch (RefundException $e) {
            $this->assertSame(400, $e->getHttpCode());
        }
    }

    public function testGetPaymentMethodsDevuelveIdNombreYLogoEnOrden(): void
    {
        $this->http->method('getStatus')->willReturn(200);
        $this->http->method('getBody')->willReturn(
            '{"paymentMethods":[{"id":"LIGOPAY","name":"LigoPay","logo_url":"https://x/l.png"},'
            . '{"id":"REGULAR","name":"REGULAR","logo_url":""}]}'
        );

        $this->assertSame(
            [
                ['id' => 'LIGOPAY', 'name' => 'LigoPay', 'logo_url' => 'https://x/l.png'],
                ['id' => 'REGULAR', 'name' => 'REGULAR', 'logo_url' => ''],
            ],
            $this->service->getPaymentMethods('505127', 5)
        );
    }

    public function testGetPaymentMethodsOmiteElementosSinId(): void
    {
        $this->http->method('getStatus')->willReturn(200);
        $this->http->method('getBody')->willReturn((string) json_encode([
            'paymentMethods' => [
                ['name' => 'Sin id', 'logo_url' => ''],
                ['id' => 'REGULAR', 'name' => 'REGULAR', 'logo_url' => ''],
            ],
        ]));

        $this->assertSame(
            [['id' => 'REGULAR', 'name' => 'REGULAR', 'logo_url' => '']],
            $this->service->getPaymentMethods('505127', 5)
        );
    }

    public function testApiKeyExplicitaReemplazaLaDeConfiguracion(): void
    {
        $this->http->expects($this->once())
            ->method('setHeaders')
            ->with($this->callback(
                fn(array $h) => ($h['x-api-key'] ?? null) === 'key-del-form'
            ));
        $this->http->method('getStatus')->willReturn(200);
        $this->http->method('getBody')->willReturn('{"paymentMethods":[]}');

        $this->service->getPaymentMethods('505127', 10, 'key-del-form');
    }

    public function testSinApiKeyExplicitaUsaLaDeConfiguracion(): void
    {
        $this->http->expects($this->once())
            ->method('setHeaders')
            ->with($this->callback(
                fn(array $h) => ($h['x-api-key'] ?? null) === 'LA-API-KEY'
            ));
        $this->http->method('getStatus')->willReturn(200);
        $this->http->method('getBody')->willReturn('{"paymentMethods":[]}');

        $this->service->getPaymentMethods('505127', 10);
    }

    /** Service con API Key y Merchant_ID configurados, y el estado de credenciales simulado. */
    private function serviceConCredenciales(bool $esLaConfigurada = true): Service
    {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(static fn($p) => match ($p) {
            'payment/simplified/api_key' => 'KEY-1',
            'payment/simplified/merchant_id' => '505127',
            default => null,
        });
        $this->credenciales->method('isConfiguredKey')->willReturn($esLaConfigurada);

        return new Service($this->http, $scopeConfig, $this->credenciales);
    }

    /**
     * Un solo 403 no cuenta: también la consulta de medios se confirma con una
     * segunda consulta. Fuera del panel, el rechazo confirmado se anota y no
     * deja la marca en el momento.
     */
    public function testConsultaDeMediosCon403VacioSeConfirmaYSeAnota(): void
    {
        $this->http->method('getStatus')->willReturn(403);
        $this->http->method('getBody')->willReturn('');
        $this->http->expects($this->exactly(2))->method('get');
        $this->credenciales->expects($this->never())->method('markApiKeyRejected');
        $this->credenciales->expects($this->once())->method('noteRejection')->with(
            403,
            'GET /v3/merchants/{id}/paymentMethods',
            CredentialState::fingerprint('505127', 'KEY-1')
        );

        $this->expectException(RefundException::class);
        $this->serviceConCredenciales()->getPaymentMethods('505127', 10);
    }

    public function testOtraLlamadaCon403SeConfirmaConUnaConsultaDeMedios(): void
    {
        $this->http->method('getStatus')->willReturn(403);
        $this->http->method('getBody')->willReturn('');
        $urls = [];
        $this->http->method('get')->willReturnCallback(function ($url) use (&$urls) {
            $urls[] = $url;
        });
        $this->credenciales->expects($this->never())->method('markApiKeyRejected');
        $this->credenciales->expects($this->once())->method('noteRejection')
            ->with(403, 'GET /v3/payments/{id}', $this->anything());

        try {
            $this->serviceConCredenciales()->getPayment('abc123');
            $this->fail('Se esperaba RefundException');
        } catch (RefundException $e) {
            $this->assertSame(403, $e->getHttpCode());
        }
        $this->assertSame([
            'https://payment-api.khipu.com/v3/payments/abc123',
            'https://payment-api.khipu.com/v3/merchants/505127/paymentMethods',
        ], $urls);
    }

    public function testSiLaConsultaDeMediosAceptaLaApiKeyNoMarca(): void
    {
        $this->http->method('getStatus')->willReturnOnConsecutiveCalls(403, 200);
        $this->http->method('getBody')->willReturnOnConsecutiveCalls('', '{"paymentMethods":[]}');
        $this->credenciales->expects($this->never())->method('markApiKeyRejected');
        $this->credenciales->expects($this->never())->method('noteRejection');
        // La API aceptó la API Key: un primer rechazo anotado deja de contar.
        $this->credenciales->expects($this->once())->method('clearPendingRejection');

        $this->expectException(RefundException::class);
        $this->serviceConCredenciales()->getPayment('abc123');
    }

    /** Un 403 aislado en la consulta de medios (la segunda consulta responde bien) no marca. */
    public function testUnSolo403EnLaConsultaDeMediosNoMarca(): void
    {
        $this->http->method('getStatus')->willReturnOnConsecutiveCalls(403, 200);
        $this->http->method('getBody')->willReturnOnConsecutiveCalls('', '{"paymentMethods":[]}');
        $this->credenciales->expects($this->never())->method('markApiKeyRejected');

        $this->expectException(RefundException::class);
        $this->serviceConCredenciales()->getPaymentMethods('505127', 10);
    }

    /** Si la confirmación no responde (sin red, 5xx), tampoco marca. */
    public function testSiLaConfirmacionFallaPorOtraCausaNoMarca(): void
    {
        $this->http->method('getStatus')->willReturnOnConsecutiveCalls(403, 503);
        $this->http->method('getBody')->willReturnOnConsecutiveCalls('', '');
        $this->credenciales->expects($this->never())->method('markApiKeyRejected');
        $this->credenciales->expects($this->never())->method('noteRejection');
        // No se sabe nada de la API Key: lo anotado sigue como estaba.
        $this->credenciales->expects($this->never())->method('clearPendingRejection');

        $this->expectException(RefundException::class);
        $this->serviceConCredenciales()->getPaymentMethods('505127', 10);
    }

    /** Con la marca ya puesta, otro rechazo la renueva sin volver a confirmar. */
    public function testConLaMarcaPuestaOtroRechazoNoVuelveAConfirmar(): void
    {
        $this->http->method('getStatus')->willReturn(403);
        $this->http->method('getBody')->willReturn('');
        $this->http->expects($this->once())->method('get');
        $this->credenciales->method('apiKeyRejection')->willReturn(['code' => 403]);
        $this->credenciales->expects($this->once())->method('markApiKeyRejected');

        $this->expectException(RefundException::class);
        $this->serviceConCredenciales()->getPaymentMethods('505127', 10);
    }

    /** Un 403 con el texto «Forbidden» también cuenta como rechazo de la API Key. */
    public function testConsultaDeMediosCon403ForbiddenSeAnota(): void
    {
        $this->http->method('getStatus')->willReturn(403);
        $this->http->method('getBody')->willReturn('Forbidden');
        $this->credenciales->expects($this->once())->method('noteRejection')
            ->with(403, 'GET /v3/merchants/{id}/paymentMethods', $this->anything());

        $this->expectException(RefundException::class);
        $this->serviceConCredenciales()->getPaymentMethods('505127', 10);
    }

    public function testUn403ConCuerpoNoMarca(): void
    {
        $this->http->method('getStatus')->willReturn(403);
        $this->http->method('getBody')->willReturn('{"message":"Forbidden"}');
        $this->http->expects($this->once())->method('get');
        $this->credenciales->expects($this->never())->method('markApiKeyRejected');
        $this->credenciales->expects($this->never())->method('noteRejection');

        $this->expectException(RefundException::class);
        $this->serviceConCredenciales()->getPaymentMethods('505127', 10);
    }

    /** Una llamada con una API Key que no es la configurada y que Khipu rechaza: no hay marca. */
    public function testUnRechazoConOtraApiKeyNoMarca(): void
    {
        $this->http->method('getStatus')->willReturn(403);
        $this->http->method('getBody')->willReturn('');
        $this->credenciales->expects($this->never())->method('markApiKeyRejected');
        $this->credenciales->expects($this->never())->method('noteRejection');

        $this->expectException(RefundException::class);
        $this->serviceConCredenciales(false)->getPaymentMethods('505127', 10, 'KEY-NUEVA');
    }

    public function testUnaRespuestaBuenaBorraLaMarcaVigente(): void
    {
        $this->http->method('getStatus')->willReturn(200);
        $this->http->method('getBody')->willReturn('{"paymentMethods":[]}');
        $this->credenciales->method('apiKeyRejection')->willReturn(['code' => 403]);
        $this->credenciales->expects($this->once())->method('clearApiKeyRejection');

        $this->assertSame([], $this->serviceConCredenciales()->getPaymentMethods('505127', 10));
    }

    public function testUnaRespuestaBuenaSinMarcaNoBorraNada(): void
    {
        $this->http->method('getStatus')->willReturn(200);
        $this->http->method('getBody')->willReturn('{"paymentMethods":[]}');
        $this->credenciales->method('apiKeyRejection')->willReturn(null);
        $this->credenciales->expects($this->never())->method('clearApiKeyRejection');
        // Lo anotado sí se borra: la API aceptó la API Key.
        $this->credenciales->expects($this->once())->method('clearPendingRejection');

        $this->serviceConCredenciales()->getPaymentMethods('505127', 10);
    }

    /** Si el estado de credenciales falla, la llamada responde igual que siempre. */
    public function testSiMarcarFallaLaLlamadaNoCambia(): void
    {
        $this->http->method('getStatus')->willReturn(403);
        $this->http->method('getBody')->willReturn('');
        $this->credenciales->method('noteRejection')->willThrowException(new \RuntimeException('sin base'));

        try {
            $this->serviceConCredenciales()->getPaymentMethods('505127', 10);
            $this->fail('Se esperaba RefundException');
        } catch (RefundException $e) {
            $this->assertSame(403, $e->getHttpCode());
        }
    }

    /** El rechazo al crear el cobro se confirma y se anota; devuelve lo que diga el estado. */
    public function testConfirmarRechazoDeLaCreacionDelCobroAnota(): void
    {
        $this->http->method('getStatus')->willReturn(403);
        $this->http->method('getBody')->willReturn('');
        $this->http->expects($this->exactly(2))->method('get')
            ->with('https://payment-api.khipu.com/v3/merchants/505127/paymentMethods');
        $this->credenciales->expects($this->never())->method('markApiKeyRejected');
        $this->credenciales->expects($this->exactly(2))->method('noteRejection')->with(
            403,
            'POST /v3/payments',
            CredentialState::fingerprint('505127', 'KEY-1')
        )->willReturnOnConsecutiveCalls(false, true);
        $service = $this->serviceConCredenciales();

        // El primero queda anotado; el que llega pasado el tiempo mínimo deja la marca.
        $this->assertFalse($service->confirmApiKeyRejection('POST /v3/payments', 403));
        $this->assertTrue($service->confirmApiKeyRejection('POST /v3/payments', 403));
    }

    public function testConfirmarRechazoConLaApiKeyAceptadaNoMarca(): void
    {
        $this->http->method('getStatus')->willReturn(200);
        $this->http->method('getBody')->willReturn('{"paymentMethods":[]}');
        $this->credenciales->expects($this->never())->method('markApiKeyRejected');
        $this->credenciales->expects($this->never())->method('noteRejection');
        $this->credenciales->expects($this->once())->method('clearPendingRejection');

        $this->assertFalse($this->serviceConCredenciales()->confirmApiKeyRejection('POST /v3/payments', 403));
    }

    public function testConfirmarRechazoSinRedNoMarcaNiLanza(): void
    {
        $this->http->method('get')->willThrowException(new \Exception('timeout'));
        $this->credenciales->expects($this->never())->method('markApiKeyRejected');
        $this->credenciales->expects($this->never())->method('noteRejection');

        $this->assertFalse($this->serviceConCredenciales()->confirmApiKeyRejection('POST /v3/payments', 403));
    }

    /** Al guardar el panel, un rechazo confirmado deja la marca en el momento. */
    public function testAlGuardarElPanelElRechazoConfirmadoMarcaDeInmediato(): void
    {
        $this->http->method('getStatus')->willReturn(403);
        $this->http->method('getBody')->willReturn('');
        $this->http->expects($this->exactly(2))->method('get');
        $this->credenciales->expects($this->never())->method('noteRejection');
        $this->credenciales->expects($this->once())->method('markApiKeyRejected')->with(
            403,
            'GET /v3/merchants/{id}/paymentMethods',
            CredentialState::fingerprint('505127', 'KEY-1')
        );

        $this->expectException(RefundException::class);
        $this->serviceConCredenciales()->getPaymentMethods('505127', 10, 'KEY-1', true);
    }

    /** Tampoco al guardar el panel marca un 403 suelto. */
    public function testAlGuardarElPanelUnRechazoSinConfirmarNoMarca(): void
    {
        $this->http->method('getStatus')->willReturnOnConsecutiveCalls(403, 200);
        $this->http->method('getBody')->willReturnOnConsecutiveCalls('', '{"paymentMethods":[]}');
        $this->credenciales->expects($this->never())->method('markApiKeyRejected');
        $this->credenciales->expects($this->never())->method('noteRejection');

        $this->expectException(RefundException::class);
        $this->serviceConCredenciales()->getPaymentMethods('505127', 10, 'KEY-1', true);
    }

    /** El aviso y el log nombran la ruta, nunca las cabeceras de la llamada. */
    public function testLoQueSeAnotaNoLlevaCabecerasNiLaApiKey(): void
    {
        $this->http->method('getStatus')->willReturn(403);
        $this->http->method('getBody')->willReturn('');
        $anotado = [];
        $this->credenciales->method('noteRejection')->willReturnCallback(function (...$a) use (&$anotado) {
            $anotado = $a;
            return false;
        });

        try {
            $this->serviceConCredenciales()->getPayment('abc123');
        } catch (RefundException $e) {
        }
        $texto = strtolower(implode(' ', array_map('strval', $anotado)));
        $this->assertStringNotContainsString('key-1', $texto);
        $this->assertStringNotContainsString('x-api-key', $texto);
        $this->assertStringNotContainsString('abc123', $texto);
    }
}
