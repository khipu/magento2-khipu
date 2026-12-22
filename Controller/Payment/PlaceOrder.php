<?php
namespace Khipu\Payment\Controller\Payment;

use Khipu\Payment\Model\Simplified;
use Magento\Checkout\Model\Session;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Data\Form\FormKey\Validator as FormKeyValidator;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Psr\Log\LoggerInterface;

/**
 * Crea (o retoma) el cobro de Khipu del pedido que el comprador acaba de hacer.
 * Lo llama el checkout por POST, con el form key de la sesión, justo después de
 * crear el pedido. Solo atiende un pedido de Khipu que espera el pago, y de a
 * una solicitud por pedido: dos envíos a la vez terminan con un solo cobro.
 */
class PlaceOrder extends Action implements HttpPostActionInterface
{
    protected $orderFactory;
    protected $khipuPayment;
    protected $checkoutSession;
    protected $logger;
    private $formKeyValidator;
    private $resultJsonFactory;
    private $lockManager;

    /**
     * Segundos que una solicitud espera a otra del mismo pedido. Cubre el
     * tiempo máximo de la creación del cobro en Khipu.
     */
    public const LOCK_TIMEOUT = 35;

    public function __construct(
        Context $context,
        OrderFactory $orderFactory,
        Session $checkoutSession,
        Simplified $khipuPayment,
        LoggerInterface $logger,
        FormKeyValidator $formKeyValidator,
        JsonFactory $resultJsonFactory,
        LockManagerInterface $lockManager
    )
    {
        parent::__construct($context);

        $this->orderFactory = $orderFactory;
        $this->khipuPayment = $khipuPayment;
        $this->checkoutSession = $checkoutSession;
        $this->logger = $logger;
        $this->formKeyValidator = $formKeyValidator;
        $this->resultJsonFactory = $resultJsonFactory;
        $this->lockManager = $lockManager;
    }

    public function execute()
    {
        if (!$this->formKeyValidator->validate($this->getRequest())) {
            return $this->rechazo(__('Tu sesión expiró. Recarga la página e intenta de nuevo.'));
        }

        $id = $this->checkoutSession->getLastOrderId();
        if (!$id) {
            return $this->rechazo('Order Not Found');
        }

        // Doble clic o dos pestañas: la segunda solicitud espera a la primera y,
        // como carga el pedido dentro del candado, encuentra el cobro ya creado
        // y lo retoma en vez de crear otro.
        $candado = 'khipu_charge_' . (int) $id;
        if (!$this->lockManager->lock($candado, self::LOCK_TIMEOUT)) {
            $this->logger->warning('Khipu: otra solicitud está creando el cobro de este pedido', ['order_id' => (int) $id]);
            return $this->rechazo(__('Tu pago se está preparando. Espera unos segundos e intenta de nuevo.'));
        }

        try {
            $order = $this->orderFactory->create()->load($id);

            if (!$order->getIncrementId()) {
                return $this->rechazo('Order Not Found');
            }

            if (!$this->esperaElPagoConKhipu($order)) {
                return $this->rechazo(__('Este pedido no se puede pagar con Khipu.'));
            }

            $respuesta = (array) $this->khipuPayment->getKhipuRequest($order);
            // A dónde ir si el comprador no paga (cerró el pago embebido o Khipu no pudo cobrar).
            $respuesta['cancel_url'] = $this->khipuPayment->cancelUrl($order);

            return $this->resultJsonFactory->create()->setData($respuesta);
        } finally {
            $this->lockManager->unlock($candado);
        }
    }

    /**
     * El pedido es de Khipu, todavía espera el pago (ni cancelado ni pagado) y
     * Khipu sigue activo en su tienda.
     */
    private function esperaElPagoConKhipu(Order $order): bool
    {
        $payment = $order->getPayment();
        if (!$payment || $payment->getMethod() !== 'simplified') {
            return false;
        }
        if (!in_array($order->getState(), [Order::STATE_NEW, Order::STATE_PENDING_PAYMENT], true)
            || (float) $order->getTotalInvoiced() > 0
        ) {
            return false;
        }

        return (bool) $this->khipuPayment->isActive($order->getStoreId());
    }

    private function rechazo($motivo)
    {
        return $this->resultJsonFactory->create()->setData(['status' => false, 'reason' => (string) $motivo]);
    }
}
