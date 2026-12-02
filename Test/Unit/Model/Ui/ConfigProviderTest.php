<?php
declare(strict_types=1);

namespace Khipu\Payment\Test\Unit\Model\Ui;

use Khipu\Payment\Model\Config\MethodsTable;
use Khipu\Payment\Model\Ui\ConfigProvider;
use PHPUnit\Framework\TestCase;

class ConfigProviderTest extends TestCase
{
    private function providerCon(array $activos, bool $conectada = true): ConfigProvider
    {
        $tabla = $this->createMock(MethodsTable::class);
        $tabla->method('activeMethods')->willReturn($activos);
        $tabla->method('isConfigured')->willReturn($conectada);

        return new ConfigProvider($tabla);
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
            $provider->getConfig()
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
}
