<?php
declare(strict_types=1);

namespace Khipu\Payment\Test\Unit\Model\Ui;

use Khipu\Payment\Model\Config\MethodsTable;
use Khipu\Payment\Model\Ui\ConfigProvider;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\View\Asset\Repository as AssetRepository;
use Magento\Quote\Model\Quote;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ConfigProviderTest extends TestCase
{
    private function providerCon(
        array $activos,
        bool $conectada = true,
        ?string $monedaCarro = 'CLP',
        ?AssetRepository $assets = null,
        ?LoggerInterface $logger = null
    ): ConfigProvider {
        $tabla = $this->createMock(MethodsTable::class);
        $tabla->method('activeMethods')->willReturn($activos);
        $tabla->method('isConfigured')->willReturn($conectada);

        if ($assets === null) {
            $assets = $this->createMock(AssetRepository::class);
            $assets->method('getUrlWithParams')->willReturnCallback(
                static fn(string $id) => 'https://tienda.test/static/' . str_replace('::', '/', $id)
            );
        }

        $carro = $this->getMockBuilder(Quote::class)->disableOriginalConstructor()
            ->addMethods(['getQuoteCurrencyCode'])->getMock();
        $carro->method('getQuoteCurrencyCode')->willReturn($monedaCarro);
        $sesion = $this->createMock(CheckoutSession::class);
        $sesion->method('getQuote')->willReturn($carro);

        $tienda = $this->createMock(Store::class);
        $tienda->method('getCurrentCurrencyCode')->willReturn('PEN');
        $tiendas = $this->createMock(StoreManagerInterface::class);
        $tiendas->method('getStore')->willReturn($tienda);

        return new ConfigProvider(
            $tabla,
            $assets,
            $sesion,
            $tiendas,
            $this->createMock(RequestInterface::class),
            $logger ?? $this->createMock(LoggerInterface::class)
        );
    }

    /** Sin los íconos, para las pruebas que miran otros campos. */
    private static function sinIconos(array $config): array
    {
        foreach ($config['payment']['khipu']['methods'] as &$medio) {
            unset($medio['icon']);
        }

        return $config;
    }

    public function testExponeIdTituloYTopeDeLosActivosEnOrden(): void
    {
        $provider = $this->providerCon([
            [
                'id' => 'SIMPLIFIED_TRANSFER',
                'name' => 'Simplified transfer',
                'logo_url' => 'https://example.test/s.png',
                'active' => true,
                'title' => 'Transferencia simplificada',
                'mode' => 'embedded',
            ],
            [
                'id' => 'LIGOPAY',
                'name' => 'LigoPay',
                'logo_url' => 'https://example.test/l.png',
                'active' => true,
                'title' => 'QR',
                'mode' => 'redirect',
            ],
        ]);

        $this->assertSame(
            ['payment' => ['khipu' => ['methods' => [
                ['id' => 'SIMPLIFIED_TRANSFER', 'title' => 'Khipu - Transferencia simplificada'],
                // LigoPay lleva su rango: el navegador oculta la fila cuando el total queda fuera.
                ['id' => 'LIGOPAY', 'title' => 'Khipu - QR', 'limit' => [
                    'currency' => 'PEN', 'min' => null, 'min_inclusive' => true, 'max' => 500, 'max_inclusive' => true,
                ]],
            ], 'configured' => true]]],
            self::sinIconos($provider->getConfig())
        );
    }

    /** La transferencia normal lleva su mínimo en soles: el navegador la oculta con 500 PEN o menos. */
    public function testLaTransferenciaNormalLlevaSuRango(): void
    {
        $provider = $this->providerCon([
            ['id' => 'REGULAR_TRANSFER', 'active' => true, 'title' => 'Transferencia normal', 'mode' => 'redirect'],
        ]);

        $this->assertSame(
            ['currency' => 'PEN', 'min' => 500, 'min_inclusive' => false, 'max' => null, 'max_inclusive' => true],
            $provider->getConfig()['payment']['khipu']['methods'][0]['limit']
        );
    }

    /** Si el comercio ya escribió "Khipu" en el nombre, no se repite. */
    public function testNoDuplicaElPrefijoSiElNombreYaLoTrae(): void
    {
        $provider = $this->providerCon([
            ['id' => 'LIGOPAY', 'active' => true, 'title' => 'khipu LigoPay', 'mode' => 'redirect'],
            ['id' => 'REGULAR_TRANSFER', 'active' => true, 'title' => 'Khipu - Transferencia', 'mode' => 'redirect'],
        ]);

        $this->assertSame(
            ['khipu LigoPay', 'Khipu - Transferencia'],
            array_column($provider->getConfig()['payment']['khipu']['methods'], 'title')
        );
    }

    /** Tabla conectada sin medios activos: el navegador no debe caer al botón único. */
    public function testSinMediosEntregaListaVacia(): void
    {
        $this->assertSame(
            ['payment' => ['khipu' => ['methods' => [], 'configured' => true]]],
            $this->providerCon([])->getConfig()
        );
    }

    /** Sin tabla (recién actualizado desde 2.7.x): el navegador muestra el botón único. */
    public function testSinTablaConectadaLoInforma(): void
    {
        $this->assertSame(
            ['payment' => ['khipu' => ['methods' => [], 'configured' => false]]],
            $this->providerCon([], false)->getConfig()
        );
    }

    /** Cada medio lleva la URL de su ícono según la moneda del carro. */
    public function testCadaMedioLlevaSuIconoSegunLaMonedaDelCarro(): void
    {
        $filas = [
            ['id' => 'SIMPLIFIED_TRANSFER', 'active' => true, 'title' => 'Transferencia simplificada', 'mode' => 'embedded'],
            ['id' => 'REGULAR_TRANSFER', 'active' => true, 'title' => 'Transferencia normal', 'mode' => 'redirect'],
            ['id' => 'LIGOPAY', 'active' => true, 'title' => 'LigoPay', 'mode' => 'embedded'],
        ];
        $base = 'https://tienda.test/static/Khipu_Payment/images/methods/';

        $this->assertSame(
            [
                $base . 'khipu-transferencia-simplificada.png',
                $base . 'khipu-tef-manual-pe.png',
                $base . 'khipu-qr-pe.png',
            ],
            array_column($this->providerCon($filas, true, 'PEN')->getConfig()['payment']['khipu']['methods'], 'icon')
        );
        $this->assertSame(
            [
                $base . 'khipu-tef-simplificada-cl.png',
                $base . 'khipu-tef-manual-cl.png',
                $base . 'khipu-qr-pe.png',
            ],
            array_column($this->providerCon($filas, true, 'CLP')->getConfig()['payment']['khipu']['methods'], 'icon')
        );
    }

    /** Sin moneda en el carro se usa la de la tienda (PEN en el doble de prueba). */
    public function testSinMonedaEnElCarroUsaLaDeLaTienda(): void
    {
        $config = $this->providerCon(
            [['id' => 'REGULAR_TRANSFER', 'active' => true, 'title' => 'T', 'mode' => 'redirect']],
            true,
            null
        )->getConfig();

        $this->assertStringEndsWith('khipu-tef-manual-pe.png', $config['payment']['khipu']['methods'][0]['icon']);
    }

    /** Un medio sin ícono conocido va sin el campo. */
    public function testMedioDesconocidoVaSinIcono(): void
    {
        $config = $this->providerCon([['id' => 'OTRO', 'active' => true, 'title' => 'Otro', 'mode' => 'redirect']])
            ->getConfig();

        $this->assertArrayNotHasKey('icon', $config['payment']['khipu']['methods'][0]);
    }

    /** Si Magento no puede resolver el asset, el medio sigue sin ícono y queda un warning. */
    public function testSiElIconoFallaElMedioSigueSinIconoYDejaLog(): void
    {
        $assets = $this->createMock(AssetRepository::class);
        $assets->method('getUrlWithParams')->willThrowException(new \RuntimeException('sin tema'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning');

        $config = $this->providerCon(
            [['id' => 'LIGOPAY', 'active' => true, 'title' => 'LigoPay', 'mode' => 'embedded']],
            true,
            'PEN',
            $assets,
            $logger
        )->getConfig();

        $this->assertSame('Khipu - LigoPay', $config['payment']['khipu']['methods'][0]['title']);
        $this->assertArrayNotHasKey('icon', $config['payment']['khipu']['methods'][0]);
    }
}
