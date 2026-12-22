<?php
declare(strict_types=1);

namespace Khipu\Payment\Block\Adminhtml\System\Config\Fieldset;

use Magento\Config\Block\System\Config\Form\Fieldset;

/**
 * Grupo de configuración que se muestra desplegado mientras el usuario del
 * panel no lo pliegue. Si lo pliega o lo despliega a mano, Magento guarda esa
 * elección por usuario y el core la respeta.
 */
class Expanded extends Fieldset
{
    /**
     * Estado del grupo para un usuario sin elección guardada: desplegado.
     *
     * @var bool
     */
    protected $isCollapsedDefault = true;
}
