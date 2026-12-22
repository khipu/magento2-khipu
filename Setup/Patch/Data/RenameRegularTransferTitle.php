<?php
declare(strict_types=1);

namespace Khipu\Payment\Setup\Patch\Data;

use Khipu\Payment\Model\Config\MethodsTable;
use Khipu\Payment\Model\Config\MethodsTableMerger;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Migración de una sola vez (2.8.2): la transferencia por la página de Khipu
 * pasa a llamarse «Transferencia manual» en la tabla de medios de pago guardada.
 *
 * Solo cambia las filas de ese medio cuyo nombre es exactamente el nombre por
 * defecto anterior («Transferencia normal»): ese texto lo puso el plugin, no el
 * comercio. Un nombre que el comercio escribió queda como está. Corre una sola
 * vez (queda en patch_list), así que si el comercio vuelve a escribir el nombre
 * anterior después, se respeta.
 *
 * Los pedidos ya hechos conservan el nombre con que se pagaron.
 */
class RenameRegularTransferTitle implements DataPatchInterface
{
    public function __construct(private readonly ModuleDataSetupInterface $moduleDataSetup)
    {
    }

    public function apply(): self
    {
        $conexion = $this->moduleDataSetup->getConnection();
        $tablaConfig = $this->moduleDataSetup->getTable('core_config_data');

        $select = $conexion->select()
            ->from($tablaConfig, ['config_id', 'value'])
            ->where('path = ?', MethodsTable::PATH);

        foreach ($conexion->fetchAll($select) as $fila) {
            $guardada = json_decode((string) ($fila['value'] ?? ''), true);
            if (!is_array($guardada) || !isset($guardada['methods']) || !is_array($guardada['methods'])) {
                continue;
            }

            $migrada = MethodsTableMerger::titulosPorDefectoAlDia($guardada);
            if ($migrada === $guardada) {
                continue;
            }

            $conexion->update(
                $tablaConfig,
                ['value' => json_encode($migrada)],
                ['config_id = ?' => (int) $fila['config_id']]
            );
        }

        return $this;
    }

    public static function getDependencies(): array
    {
        return [EmbedQrRows::class];
    }

    public function getAliases(): array
    {
        return [];
    }
}
