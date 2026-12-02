<?php
namespace Khipu\Payment\Plugin\Checkout\Controller\Onepage;

use Khipu\Payment\Model\PendingChargeDeleter;
use Khipu\Payment\Model\Refund\Service as RefundService;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\UrlInterface;
use Magento\Quote\Model\QuoteFactory;
use Magento\Sales\Model\Order;
use Psr\Log\LoggerInterface;

class FailurePlugin
{
    protected $checkoutSession;
    protected $quoteFactory;
    protected $resultRedirectFactory;
    protected $url;
    protected $refundService;
    protected $khipuLogger;
    protected $messageManager;
    private PendingChargeDeleter $chargeDeleter;

    public function __construct(
        CheckoutSession $checkoutSession,
        QuoteFactory $quoteFactory,
        UrlInterface $url,
        RedirectFactory $resultRedirectFactory,
        RefundService $refundService,
        LoggerInterface $khipuLogger,
        ManagerInterface $messageManager
    ) {
        $this->checkoutSession = $checkoutSession;
        $this->quoteFactory = $quoteFactory;
        $this->url = $url;
        $this->resultRedirectFactory = $resultRedirectFactory;
        $this->refundService = $refundService;
        $this->khipuLogger = $khipuLogger;
        $this->messageManager = $messageManager;
        // Sin dependencias de Magento: se arma aquí con el mismo servicio y el
        // mismo log, y el constructor del plugin no cambia.
        $this->chargeDeleter = new PendingChargeDeleter($refundService, $khipuLogger);
    }

    public function aroundExecute(
        \Magento\Checkout\Controller\Onepage\Failure $subject,
        \Closure $proceed
    ) {

        $order = $this->checkoutSession->getLastRealOrder();

        if ($order && $order->getStatus() == 'pending') {
            if (!$this->borrarCobroEnKhipu($order)) {
                // Sin cancelar ni restaurar el carro: el cobro puede estar pagado y
                // restaurar el carro permitiría pagar dos veces. El webhook resuelve.
                $this->messageManager->addWarningMessage(
                    __('No pudimos cancelar tu pago en Khipu. Si ya pagaste, recibirás la confirmación por correo.')
                );
                $resultRedirect = $this->resultRedirectFactory->create();
                $resultRedirect->setPath('checkout/cart');
                return $resultRedirect;
            }

            $quote = $this->quoteFactory->create()->loadByIdWithoutStore($order->getQuoteId());
            // El cobro ya se resolvió aquí: el observer de cancelación no lo consulta otra vez.
            $order->setData(PendingChargeDeleter::RESOLVED_FLAG, true);
            $order->cancel()->save();

            if ($quote->getId()) {
                $quote->setIsActive(1)->setReservedOrderId(null)->save();
                $this->checkoutSession->replaceQuote($quote);

                // Vale para cualquier medio y modo: cerrar el modal de Khipu Web,
                // que el modal termine en error, o volver desde la página de Khipu
                // sin pagar. Es el único mensaje que ve el comprador.
                $this->messageManager->addNoticeMessage(
                    __('El pago con Khipu no se completó y tu pedido fue cancelado. Puedes intentar de nuevo.')
                );

                $resultRedirect = $this->resultRedirectFactory->create();
                $resultRedirect->setPath('checkout/cart');
                return $resultRedirect;
            }

        }

        return $proceed();
    }

    /**
     * Decide si la orden se puede cancelar, y borra el cobro en Khipu cuando
     * corresponde (ver PendingChargeDeleter): nunca se cancela una orden cuyo
     * cobro puede estar pagado o seguir vivo en Khipu.
     */
    private function borrarCobroEnKhipu(Order $order): bool
    {
        return PendingChargeDeleter::allowsCancel($this->chargeDeleter->delete($order));
    }
}
