<?php
namespace Khipu\Payment\Plugin\Checkout\Controller\Onepage;

use Khipu\Payment\Model\PendingChargeDeleter;
use Khipu\Payment\Model\Refund\Service as RefundService;
use Khipu\Payment\Model\Simplified;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\UrlInterface;
use Magento\Quote\Model\QuoteFactory;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Magento\SalesRule\Model\Coupon\UpdateCouponUsages;
use Psr\Log\LoggerInterface;

class FailurePlugin
{
    /** Segundos que una visita espera a que termine otra del mismo pedido. */
    public const LOCK_TIMEOUT = 10;

    protected $checkoutSession;
    protected $quoteFactory;
    protected $resultRedirectFactory;
    protected $url;
    protected $refundService;
    protected $khipuLogger;
    protected $messageManager;
    private PendingChargeDeleter $chargeDeleter;
    private UpdateCouponUsages $couponUsages;
    private LockManagerInterface $lockManager;
    private OrderFactory $orderFactory;

    public function __construct(
        CheckoutSession $checkoutSession,
        QuoteFactory $quoteFactory,
        UrlInterface $url,
        RedirectFactory $resultRedirectFactory,
        RefundService $refundService,
        LoggerInterface $khipuLogger,
        ManagerInterface $messageManager,
        UpdateCouponUsages $couponUsages,
        LockManagerInterface $lockManager,
        OrderFactory $orderFactory
    ) {
        $this->checkoutSession = $checkoutSession;
        $this->quoteFactory = $quoteFactory;
        $this->url = $url;
        $this->resultRedirectFactory = $resultRedirectFactory;
        $this->refundService = $refundService;
        $this->khipuLogger = $khipuLogger;
        $this->messageManager = $messageManager;
        $this->couponUsages = $couponUsages;
        $this->lockManager = $lockManager;
        $this->orderFactory = $orderFactory;
        // Sin dependencias de Magento: se arma aquí con el mismo servicio y el
        // mismo log, y el constructor del plugin no cambia.
        $this->chargeDeleter = new PendingChargeDeleter($refundService, $khipuLogger);
    }

    public function aroundExecute(
        \Magento\Checkout\Controller\Onepage\Failure $subject,
        \Closure $proceed
    ) {

        $order = $this->checkoutSession->getLastRealOrder();

        // Solo pedidos de Khipu: el pedido pendiente de otro medio de pago no se toca.
        $esDeKhipu = $order && $order->getPayment() && $order->getPayment()->getMethod() === 'simplified';

        if ($esDeKhipu && $order->getStatus() == 'pending') {
            // El pedido se cancela solo si la URL trae su token de cancelación:
            // lo llevan la cancel_url del cobro y el checkout del comprador.
            if (!$this->traeElTokenDelPedido($subject, $order)) {
                $this->khipuLogger->info('Khipu: página de fallo sin el token de cancelación del pedido; el pedido no se cancela', [
                    'order' => $order->getIncrementId(),
                ]);
                return $proceed();
            }

            // Las visitas y las notificaciones de un mismo pedido se atienden de a
            // una: comparten el candado del pedido.
            $incrementId = (string) $order->getIncrementId();
            $candado = 'khipu_order_' . $incrementId;
            if (!$this->lockManager->lock($candado, self::LOCK_TIMEOUT)) {
                $this->khipuLogger->warning('Khipu: página de fallo con otra operación del mismo pedido en curso; el pedido no se toca', [
                    'order' => $incrementId,
                ]);
                return $proceed();
            }

            try {
                $resultado = $this->cancelarSiSigueEnEspera($incrementId);
            } finally {
                $this->lockManager->unlock($candado);
            }

            if ($resultado !== null) {
                return $resultado;
            }
        }

        return $proceed();
    }

    /**
     * Cancela el pedido y devuelve su cupón. Corre con el candado del pedido
     * tomado y sobre el pedido recién leído: si otra visita o una notificación
     * ya lo resolvió, no hace nada.
     *
     * @return \Magento\Framework\Controller\Result\Redirect|null la redirección al carro, o null si
     *                                                             corresponde la página de fallo
     */
    private function cancelarSiSigueEnEspera(string $incrementId)
    {
        $order = $this->orderFactory->create()->loadByIncrementId($incrementId);
        $sigueEnEspera = $order->getId()
            && $order->getPayment() && $order->getPayment()->getMethod() === 'simplified'
            && $order->getStatus() == 'pending';
        if (!$sigueEnEspera) {
            return null;
        }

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
        $this->devolverCupon($order);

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

        return null;
    }

    /**
     * ¿Trae la URL el token de cancelación guardado en el pedido? Un pedido sin
     * token guardado (su cobro se creó con una versión anterior) se atiende
     * como antes. Comparación en tiempo constante.
     */
    private function traeElTokenDelPedido($subject, Order $order): bool
    {
        $esperado = (string) $order->getPayment()->getAdditionalInformation(Simplified::INFO_CANCEL_TOKEN);
        if ($esperado === '') {
            return true;
        }
        $request = $subject->getRequest();
        $recibido = $request ? $request->getParam(Simplified::CANCEL_PARAM) : null;

        return is_string($recibido) && $recibido !== '' && hash_equals($esperado, $recibido);
    }

    /**
     * El pedido cancelado no se pagó: su cupón vuelve a quedar disponible, igual
     * que cuando Magento cancela un pedido desde el admin, y así sigue aplicado
     * en el carro restaurado. Un fallo aquí no deshace la cancelación.
     */
    private function devolverCupon(Order $order): void
    {
        try {
            if ($order->getState() === Order::STATE_CANCELED) {
                $this->couponUsages->execute($order, false);
            }
        } catch (\Throwable $e) {
            $this->khipuLogger->warning('Khipu: no se pudo devolver el cupón del pedido cancelado', [
                'order' => $order->getIncrementId(),
                'error' => $e->getMessage(),
            ]);
        }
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
