<?php
declare(strict_types=1);

namespace Khipu\Payment\Model\Config\Backend;

use Khipu\Payment\Model\Config\Connector;
use Khipu\Payment\Model\Config\MethodsTableMerger;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;

/**
 * Guarda las ediciones de la tabla de medios de pago. La estructura de la tabla
 * es la misma que mostró el panel (Connector::preview(): la guardada fusionada
 * con la lista de medios de la cuenta, solo de caché); del formulario solo se toman
 * active, title y mode de cada fila. Una fila que el formulario no mandó (un
 * medio que llegó a la cuenta después de abrir la página) sigue como nueva.
 */
class PaymentMethodsTable extends Value
{
    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        private readonly Connector $connector,
        private readonly MethodsTableMerger $merger,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = []
    ) {
        parent::__construct($context, $registry, $config, $cacheTypeList, $resource, $resourceCollection, $data);
    }

    public function beforeSave()
    {
        $valor = $this->getValue();
        $filas = is_array($valor) && is_array($valor['rows'] ?? null) ? $valor['rows'] : [];

        // Sin consultar a Khipu: aquí todavía valen las credenciales de antes de
        // guardar, y el panel dejó en caché la lista que mostró. Si cambiaron
        // las credenciales, la consulta la hace el observer con las nuevas.
        $tabla = $this->connector->preview(false);
        if ($this->faltanFilas($tabla, $filas)) {
            // El formulario trae un medio que esa tabla no tiene (la caché se
            // vació entre abrir el panel y guardar): se consulta para no perder
            // lo que el comercio marcó en esa fila.
            $tabla = $this->connector->preview();
        }
        if ($tabla === null) {
            // Sin tabla guardada no se inventan filas.
            $this->setValue('');
            return parent::beforeSave();
        }

        $this->setValue(json_encode($this->merger->applyEdits($tabla, $filas)));

        return parent::beforeSave();
    }

    private function faltanFilas(?array $tabla, array $filas): bool
    {
        $ids = array_map('strval', array_column((array) ($tabla['methods'] ?? []), 'id'));

        return array_diff(array_map('strval', array_keys($filas)), $ids) !== [];
    }
}
