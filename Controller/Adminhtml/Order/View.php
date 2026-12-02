<?php
declare(strict_types=1);

namespace Khipu\Payment\Controller\Adminhtml\Order;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;

/**
 * Enlace de los avisos de Khipu en el panel (pago tras cancelación, pago
 * doble). El aviso se crea al procesar la notificación de Khipu, fuera del
 * admin, así que su enlace no puede llevar la clave secreta de URL. Esta
 * acción no la exige y redirige al pedido con una URL normal del admin, que sí
 * la lleva. Solo redirige: no cambia nada. El permiso de ver pedidos se sigue
 * exigiendo.
 */
class View extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'Magento_Sales::actions_view';

    /** Sin clave secreta solo esta acción (ver AbstractAction::_validateSecretKey). */
    protected $_publicActions = ['view'];

    public function execute()
    {
        $orderId = (int) $this->getRequest()->getParam('order_id');
        $resultado = $this->resultRedirectFactory->create();

        return $orderId > 0
            ? $resultado->setPath('sales/order/view', ['order_id' => $orderId])
            : $resultado->setPath('sales/order/index');
    }
}
