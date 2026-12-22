<?php
declare(strict_types=1);

namespace Khipu\Payment\Test\Unit\Setup\Patch\Data;

use Khipu\Payment\Setup\Patch\Data\EmbedQrRows;
use Khipu\Payment\Setup\Patch\Data\RenameRegularTransferTitle;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class RenameRegularTransferTitleTest extends TestCase
{
    private AdapterInterface&MockObject $conexion;
    private RenameRegularTransferTitle $patch;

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

        $this->patch = new RenameRegularTransferTitle($setup);
    }

    /** @param array<string,string> $titulos id => título */
    private function tabla(array $titulos): string
    {
        $methods = [];
        foreach ($titulos as $id => $titulo) {
            $methods[] = ['id' => $id, 'name' => $id, 'logo_url' => '', 'active' => $id !== 'NAVE',
                'title' => $titulo, 'mode' => $id === 'REGULAR_TRANSFER' ? 'redirect' : 'embedded'];
        }

        return json_encode(['merchant_id' => '505127', 'fetched_at' => 'antes', 'methods' => $methods]);
    }

    /** La fila con el nombre por defecto anterior cambia; el resto de la tabla queda igual. */
    public function testRenombraLaFilaConElNombrePorDefectoAnterior(): void
    {
        $antes = $this->tabla([
            'SIMPLIFIED_TRANSFER' => 'Transferencia simplificada',
            'LIGOPAY' => 'LigoPay',
            'REGULAR_TRANSFER' => 'Transferencia normal',
        ]);
        $this->conexion->method('fetchAll')->willReturn([['config_id' => '41', 'value' => $antes]]);

        $guardado = null;
        $this->conexion->expects($this->once())->method('update')->with(
            'pref_core_config_data',
            $this->callback(function (array $datos) use (&$guardado) {
                $guardado = json_decode($datos['value'], true);
                return true;
            }),
            ['config_id = ?' => 41]
        );

        $this->patch->apply();

        $esperado = json_decode($antes, true);
        $esperado['methods'][2]['title'] = 'Transferencia manual';
        $this->assertSame($esperado, $guardado);
    }

    public static function titulosQueNoSeTocan(): array
    {
        return [
            'personalizado' => ['Transferencia bancaria'],
            'parecido, con otra mayúscula' => ['Transferencia Normal'],
            'parecido, con espacio' => ['Transferencia normal '],
            'con el prefijo escrito por el comercio' => ['Khipu - Transferencia normal'],
            'ya con el nombre nuevo' => ['Transferencia manual'],
            'vacío' => [''],
        ];
    }

    /** Un nombre que no es exactamente el por defecto anterior no se toca. @dataProvider titulosQueNoSeTocan */
    public function testUnNombreDistintoNoSeToca(string $titulo): void
    {
        $this->conexion->method('fetchAll')->willReturn([[
            'config_id' => '41',
            'value' => $this->tabla(['SIMPLIFIED_TRANSFER' => 'Transferencia simplificada', 'REGULAR_TRANSFER' => $titulo]),
        ]]);
        $this->conexion->expects($this->never())->method('update');

        $this->patch->apply();
    }

    /** El texto anterior en la fila de otro medio lo escribió el comercio: no se toca. */
    public function testElNombreAnteriorEnOtroMedioNoSeToca(): void
    {
        $this->conexion->method('fetchAll')->willReturn([[
            'config_id' => '41',
            'value' => $this->tabla(['SIMPLIFIED_TRANSFER' => 'Transferencia normal', 'LIGOPAY' => 'Transferencia normal']),
        ]]);
        $this->conexion->expects($this->never())->method('update');

        $this->patch->apply();
    }

    /** Cada alcance guardado (default, sitio web) se revisa por separado; el id corto también cuenta. */
    public function testRevisaCadaAlcanceYElIdCorto(): void
    {
        $this->conexion->method('fetchAll')->willReturn([
            ['config_id' => '41', 'value' => $this->tabla(['REGULAR' => 'Transferencia normal'])],
            ['config_id' => '77', 'value' => $this->tabla(['REGULAR_TRANSFER' => 'Pago por transferencia'])],
            ['config_id' => '78', 'value' => $this->tabla(['REGULAR_TRANSFER' => 'Transferencia normal'])],
        ]);
        $actualizados = [];
        $this->conexion->method('update')->willReturnCallback(function ($tabla, $datos, $donde) use (&$actualizados) {
            $actualizados[$donde['config_id = ?']] = json_decode($datos['value'], true)['methods'][0]['title'];
            return 1;
        });

        $this->patch->apply();

        $this->assertSame([41 => 'Transferencia manual', 78 => 'Transferencia manual'], $actualizados);
    }

    public static function valoresQueNoSonUnaTabla(): array
    {
        return ['vacío' => [''], 'null' => [null], 'no es JSON' => ['{roto'], 'sin methods' => ['{"merchant_id":"1"}'],
            'methods no es lista' => ['{"methods":"x"}'], 'fila que no es arreglo' => ['{"methods":["x"]}']];
    }

    /** @dataProvider valoresQueNoSonUnaTabla */
    public function testUnValorQueNoEsUnaTablaSeDejaComoEsta(?string $valor): void
    {
        $this->conexion->method('fetchAll')->willReturn([['config_id' => '41', 'value' => $valor]]);
        $this->conexion->expects($this->never())->method('update');

        $this->assertSame($this->patch, $this->patch->apply());
    }

    public function testCorreDespuesDeLaMigracionAnterior(): void
    {
        $this->assertSame([EmbedQrRows::class], RenameRegularTransferTitle::getDependencies());
        $this->assertSame([], $this->patch->getAliases());
    }
}
