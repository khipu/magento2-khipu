<?php
declare(strict_types=1);

namespace Khipu\Payment\Observer;

use Khipu\Payment\Model\PendingChargeDeleter;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Model\Order;
use Psr\Log\LoggerInterface;

/**
 * order_cancel_after: al cancelar un pedido de Khipu desde el panel, la API o
 * cualquier otro camino, intenta borrar su cobro pendiente en Khipu para que el
 * comprador ya no pueda pagarlo. Antes el cobro seguía vivo y, si se pagaba, el
 * pedido cancelado terminaba facturado.
 *
 * Nunca impide la cancelación: Magento ya la registró cuando se dispara el
 * evento. Si el cobro no se pudo borrar (pagado, en verificación, sin
 * respuesta), deja una nota en el pedido para el comercio.
 */
class DeleteChargeOnCancel implements ObserverInterface
{
    private PendingChargeDeleter $chargeDeleter;
    private LoggerInterface $khipuLogger;

    public function __construct(PendingChargeDeleter $chargeDeleter, LoggerInterface $khipuLogger)
    {
        $this->chargeDeleter = $chargeDeleter;
        $this->khipuLogger = $khipuLogger;
    }

    public function execute(Observer $observer): void
    {
        $order = $observer->getEvent()->getOrder();
        if (!$order instanceof Order || $order->getData(PendingChargeDeleter::RESOLVED_FLAG)) {
            return;
        }

        $khipuPaymentId = $order->getPayment()
            ? (string) $order->getPayment()->getAdditionalInformation('khipu_payment_id')
            : '';

        try {
            $resultado = $this->chargeDeleter->delete($order);
        } catch (\Throwable $e) {
            $this->khipuLogger->error('Error inesperado al borrar el cobro de un pedido cancelado', [
                'order' => $order->getIncrementId(),
                'error' => $e->getMessage(),
            ]);
            $resultado = PendingChargeDeleter::UNKNOWN;
        }

        if ($resultado === PendingChargeDeleter::PAID) {
            $order->addCommentToStatusHistory(__(
                'Khipu: el cobro %1 de este pedido ya está pagado o en verificación en Khipu, así que no se borró. '
                . 'Si Khipu confirma el pago, quedará una nota en este pedido; el pedido no se facturará.',
                $khipuPaymentId
            ));
        } elseif (in_array($resultado, [PendingChargeDeleter::UNKNOWN, PendingChargeDeleter::DELETE_FAILED], true)) {
            $order->addCommentToStatusHistory(__(
                'Khipu: no se pudo borrar el cobro %1 en Khipu, así que el comprador aún podría pagarlo. '
                . 'Si Khipu confirma el pago, quedará una nota en este pedido; el pedido no se facturará.',
                $khipuPaymentId
            ));
        }
    }
}
