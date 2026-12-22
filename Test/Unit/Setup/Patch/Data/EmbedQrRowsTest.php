<?php
declare(strict_types=1);

namespace Khipu\Payment\Test\Unit\Setup\Patch\Data;

use Khipu\Payment\Setup\Patch\Data\EmbedQrRows;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class EmbedQrRowsTest extends TestCase
{
    private AdapterInterface&MockObject $conexion;
    private EmbedQrRows $patch;

    protected function setUp(): void
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')
            ->with('path = ?', 'payment/simplified/payment_methods')->willReturnSelf();

        $this->conexion = $this->createMock(AdapterInterface::class);
        $this->conexion->method('select')->willReturn($select);

        $setup = $this->createMock(ModuleDataSetupInterface::class);
        $setup->method('getConnection')->willReturn($this->conexion);
        $setup->method('getTable')->willReturnCallback(static fn(string $t) => 'pref_' . $t);

        $this->patch = new EmbedQrRows($setup);
    }

    private function tabla(array $modos): string
    {
        $methods = [];
        foreach ($modos as $id => $modo) {
            $methods[] = ['id' => $id, 'name' => $id, 'logo_url' => '', 'active' => $id !== 'NAVE',
                'title' => 'Título ' . $id, 'mode' => $modo];
        }

        return json_encode(['merchant_id' => '505127', 'fetched_at' => 'antes', 'methods' => $methods]);
    }

    /** Tabla tal como la dejó la 2.8.0: el QR en redirección a la fuerza. */
    public function testPasaElQrAEmbebidoYNoTocaLoDemas(): void
    {
        $this->conexion->method('fetchAll')->willReturn([[
            'config_id' => '41',
            'value' => $this->tabla([
                'SIMPLIFIED_TRANSFER' => 'redirect',
                'LIGOPAY' => 'redirect',
                'NAVE' => 'redirect',
                'REGULAR_TRANSFER' => 'redirect',
            ]),
        ]]);

        $this->conexion->expects($this->once())->method('update')->with(
            'pref_core_config_data',
            $this->callback(function (array $datos): bool {
                $tabla = json_decode($datos['value'], true);
                $modos = array_column($tabla['methods'], 'mode', 'id');
                // La simplificada conserva lo que eligió el comercio, aunque sea redirección.
                $this->assertSame([
                    'SIMPLIFIED_TRANSFER' => 'redirect',
                    'LIGOPAY' => 'embedded',
                    'NAVE' => 'embedded',
                    'REGULAR_TRANSFER' => 'redirect',
                ], $modos);
                // Activo, título y cuenta no cambian.
                $this->assertSame('505127', $tabla['merchant_id']);
                $this->assertSame('antes', $tabla['fetched_at']);
                $this->assertSame([true, true, false, true], array_column($tabla['methods'], 'active'));
                $this->assertSame('Título LIGOPAY', $tabla['methods'][1]['title']);

                return true;
            }),
            ['config_id = ?' => 41]
        );

        $this->assertSame($this->patch, $this->patch->apply());
    }

    /** @dataProvider tablasQueNoCambian */
    public function testSiNoHayNadaQueMigrarNoEscribe(array $filas): void
    {
        $this->conexion->method('fetchAll')->willReturn($filas);
        $this->conexion->expects($this->never())->method('update');

        $this->patch->apply();
    }

    public static function tablasQueNoCambian(): array
    {
        $sinQr = json_encode(['merchant_id' => '1', 'fetched_at' => 'x', 'methods' => [
            ['id' => 'SIMPLIFIED_TRANSFER', 'mode' => 'redirect'],
            ['id' => 'REGULAR_TRANSFER', 'mode' => 'redirect'],
        ]]);
        $yaEmbebido = json_encode(['merchant_id' => '1', 'fetched_at' => 'x', 'methods' => [
            ['id' => 'LIGOPAY', 'mode' => 'embedded'],
        ]]);

        return [
            'sin tabla (instalación nueva o 2.7.x sin conectar la cuenta)' => [[]],
            'valor vacío' => [[['config_id' => '1', 'value' => '']]],
            'valor nulo' => [[['config_id' => '1', 'value' => null]]],
            'JSON roto' => [[['config_id' => '1', 'value' => '{no es json']]],
            'JSON sin methods' => [[['config_id' => '1', 'value' => '{"merchant_id":"1"}']]],
            'cuenta sin QR' => [[['config_id' => '1', 'value' => $sinQr]]],
            'QR ya embebido' => [[['config_id' => '1', 'value' => $yaEmbebido]]],
        ];
    }

    public function testNoDependeDeOtrosPatchesNiTieneAlias(): void
    {
        $this->assertSame([], EmbedQrRows::getDependencies());
        $this->assertSame([], $this->patch->getAliases());
    }
}
