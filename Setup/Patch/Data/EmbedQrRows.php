<?php
declare(strict_types=1);

namespace Khipu\Payment\Setup\Patch\Data;

use Khipu\Payment\Model\Config\MethodsTable;
use Khipu\Payment\Model\Config\MethodsTableMerger;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Migración de una sola vez (2.8.1): pasa a embebido las filas de QR (LigoPay,
 * NAVE) de la tabla de medios de pago guardada.
 *
 * La 2.8.0 guardaba esas filas en redirección a la fuerza: el comercio no pudo
 * elegir su modo, así que ese "redirect" no es una decisión suya. Desde 2.8.1
 * el QR parte embebido y la redirección es una opción que el comercio activa en
 * la tabla; por eso esto corre una sola vez. La marca es la de Magento: los
 * data patch quedan registrados en patch_list y no se repiten, de modo que una
 * redirección elegida después se respeta.
 *
 * No toca la simplificada (su modo sí lo eligió el comercio) ni la
 * transferencia normal (siempre redirige).
 */
class EmbedQrRows implements DataPatchInterface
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

            $migrada = MethodsTableMerger::qrAEmbebido($guardada);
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
        return [];
    }

    public function getAliases(): array
    {
        return [];
    }
}
