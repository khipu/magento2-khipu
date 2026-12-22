<?php
declare(strict_types=1);

namespace Khipu\Payment\Test\Unit\Model\Ui;

use Khipu\Payment\Model\Ui\MethodIcon;
use PHPUnit\Framework\TestCase;

class MethodIconTest extends TestCase
{
    /** @dataProvider paises */
    public function testElPaisSaleDeLaMoneda(?string $moneda, string $pais): void
    {
        $this->assertSame($pais, MethodIcon::countryFor($moneda));
    }

    public static function paises(): array
    {
        return [
            'CLP' => ['CLP', 'cl'],
            'PEN' => ['PEN', 'pe'],
            'ARS' => ['ARS', 'ar'],
            'minúsculas' => ['pen', 'pe'],
            'con espacios' => [' ARS ', 'ar'],
            'otra moneda usa Chile' => ['USD', 'cl'],
            'vacía usa Chile' => ['', 'cl'],
            'sin moneda usa Chile' => [null, 'cl'],
        ];
    }

    /** @dataProvider iconos */
    public function testIconoPorMedioYMoneda(string $medio, ?string $moneda, ?string $archivo): void
    {
        $this->assertSame($archivo, MethodIcon::fileFor($medio, $moneda));
    }

    public static function iconos(): array
    {
        $antiguo = 'khipu-transferencia-simplificada.png';

        return [
            'simplificada en Chile' => ['SIMPLIFIED_TRANSFER', 'CLP', 'khipu-tef-simplificada-cl.png'],
            'simplificada en Perú: el antiguo' => ['SIMPLIFIED_TRANSFER', 'PEN', $antiguo],
            'simplificada en Argentina: el antiguo' => ['SIMPLIFIED_TRANSFER', 'ARS', $antiguo],
            'simplificada en otra moneda: la de Chile' => ['SIMPLIFIED_TRANSFER', 'USD', 'khipu-tef-simplificada-cl.png'],
            'manual en Chile' => ['REGULAR_TRANSFER', 'CLP', 'khipu-tef-manual-cl.png'],
            'manual en Perú' => ['REGULAR_TRANSFER', 'PEN', 'khipu-tef-manual-pe.png'],
            'manual en Argentina' => ['REGULAR_TRANSFER', 'ARS', 'khipu-tef-manual-ar.png'],
            'manual con el id REGULAR' => ['REGULAR', 'PEN', 'khipu-tef-manual-pe.png'],
            'manual en otra moneda: la de Chile' => ['REGULAR_TRANSFER', 'EUR', 'khipu-tef-manual-cl.png'],
            'LigoPay siempre el QR de Perú' => ['LIGOPAY', 'PEN', 'khipu-qr-pe.png'],
            'LigoPay con otra moneda' => ['LIGOPAY', 'CLP', 'khipu-qr-pe.png'],
            'NAVE siempre el QR de Argentina' => ['NAVE', 'ARS', 'khipu-qr-ar.png'],
            'NAVE con otra moneda' => ['NAVE', 'USD', 'khipu-qr-ar.png'],
            'medio desconocido sin ícono' => ['DIRECT_DEBIT', 'CLP', null],
            'sin medio (botón único) sin ícono' => ['', 'CLP', null],
        ];
    }

    public function testCadaArchivoExisteEnElModulo(): void
    {
        $carpeta = dirname(__DIR__, 4) . '/view/frontend/web/' . MethodIcon::DIR;
        foreach (['SIMPLIFIED_TRANSFER', 'REGULAR_TRANSFER', 'LIGOPAY', 'NAVE'] as $medio) {
            foreach (['CLP', 'PEN', 'ARS'] as $moneda) {
                $archivo = MethodIcon::fileFor($medio, $moneda);
                $this->assertFileExists($carpeta . '/' . $archivo, "$medio en $moneda");
            }
        }
    }

    /**
     * Los íconos del set «Plus violeta claro» son PNG de 320x96 (80x24 a 4x), para
     * que se vean nítidos a 36 px de alto. El PNG anterior de la simplificada (PE
     * y AR) queda como está.
     */
    public function testLosIconosNuevosSonPngDe320x96(): void
    {
        $carpeta = dirname(__DIR__, 4) . '/view/frontend/web/' . MethodIcon::DIR;
        $nuevos = array_values(array_filter(
            glob($carpeta . '/*'),
            static fn(string $ruta) => basename($ruta) !== 'khipu-transferencia-simplificada.png'
        ));
        $this->assertCount(6, $nuevos);
        foreach ($nuevos as $ruta) {
            $datos = getimagesize($ruta);
            $this->assertSame([320, 96, IMAGETYPE_PNG], array_slice($datos, 0, 3), basename($ruta));
        }
    }

    public function testElAssetLlevaElModuloYLaCarpeta(): void
    {
        $this->assertSame(
            'Khipu_Payment::images/methods/khipu-qr-pe.png',
            MethodIcon::assetIdFor('LIGOPAY', 'PEN')
        );
        $this->assertNull(MethodIcon::assetIdFor('DIRECT_DEBIT', 'PEN'));
    }
}
