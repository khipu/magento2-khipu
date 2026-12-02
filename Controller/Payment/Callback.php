<?php
namespace Khipu\Payment\Controller\Payment;

use Khipu\Payment\Model\PendingChargeDeleter;
use Khipu\Payment\Model\Simplified;
use Khipu\Payment\Model\Refund\CaptureRegistrar;
use Khipu\Payment\Model\Refund\RefundException;
use Khipu\Payment\Model\Refund\Service as RefundService;
use Psr\Log\LoggerInterface;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Sales\Model\Order;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;

class Callback extends Action implements CsrfAwareActionInterface
{
    protected $order;
    protected $khipuPayment;
    protected $resultJsonFactory;
    protected $scopeConfig;
    protected $orderSender;
    protected $captureRegistrar;
    protected $refundService;
    protected $khipuLogger;
    protected $chargeDeleter;

    /**
     * payment_id del último pago que Khipu informó para este pedido ya cancelado
     * (en additional_information). Evita repetir la nota si Khipu reintenta.
     */
    public const PAID_AFTER_CANCEL = 'khipu_paid_after_cancel';

    /** Igual, para el pago de un pedido que ya estaba pagado con otro cobro. */
    public const PAID_TWICE = 'khipu_paid_twice';

    /**
     * Campos de la notificación que no se guardan (ni en el historial ni en la
     * transacción de captura): datos del pagador, del usuario responsable y el
     * asunto y cuerpo del cobro. Minimización, Ley 21.719.
     */
    public const PERSONAL_FIELDS = [
        'payer_name', 'payer_email', 'personal_identifier', 'bank_account_number',
        'responsible_user_email', 'subject', 'body',
    ];

    /** La notificación sin PERSONAL_FIELDS, para guardarla en la transacción de captura. */
    public static function sinDatosPersonales(array $notificationData): array
    {
        return array_diff_key($notificationData, array_flip(self::PERSONAL_FIELDS));
    }

    /** Código de la excepción (y respuesta HTTP) para que Khipu reintente la notificación. */
    public const HTTP_RETRY = 503;

    public function __construct(
        Context $context,
        Order $order,
        Simplified $khipuPayment,
        JsonFactory $resultJsonFactory,
        ScopeConfigInterface $scopeConfig,
        OrderSender $orderSender,
        CaptureRegistrar $captureRegistrar,
        RefundService $refundService,
        LoggerInterface $khipuLogger,
        PendingChargeDeleter $chargeDeleter
    )
    {
        parent::__construct($context);
        $this->order = $order;
        $this->khipuPayment = $khipuPayment;
        $this->resultJsonFactory = $resultJsonFactory;
        $this->scopeConfig = $scopeConfig;
        $this->orderSender = $orderSender;
        $this->captureRegistrar = $captureRegistrar;
        $this->refundService = $refundService;
        $this->khipuLogger = $khipuLogger;
        $this->chargeDeleter = $chargeDeleter;
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }

    public function execute()
    {
        $secret = $this->scopeConfig->getValue('payment/simplified/merchant_secret');

        if (!$secret) {
            throw new \Exception('Missing secret in configuration');
        }
        $raw_post = file_get_contents('php://input');
        $signature = $_SERVER['HTTP_X_KHIPU_SIGNATURE'] ?? '';

        if (!$signature) {
            return $this->resultJsonFactory->create()->setData(['error' => 'Missing signature header'])->setStatusHeader(400);
        }

        // Sin esto, cualquiera que conozca la URL podría marcar un pedido como pagado.
        if (!$this->isValidSignature((string) $raw_post, (string) $signature, (string) $secret)) {
            return $this->resultJsonFactory->create()->setData(['error' => 'Invalid signature'])->setStatusHeader(401);
        }

        $notificationData = json_decode($raw_post, true);

        if (isset($notificationData['payment_id'])) {
            $order = $this->order->loadByIncrementId($notificationData['transaction_id']);
            if ($order->getId()) {
                try {
                    $this->validateKhipuCallback($order, $notificationData, '3.0');
                } catch (\Exception $e) {
                    // 503 = no se pudo decidir ahora (Khipu no respondió, o el cobro sigue en
                    // verificación): Khipu reintenta. Todo lo demás es un rechazo (400).
                    $codigo = $e->getCode() === self::HTTP_RETRY ? self::HTTP_RETRY : 400;
                    return $this->resultJsonFactory->create()->setData(['error' => $e->getMessage()])->setStatusHeader($codigo);
                }
                return $this->resultJsonFactory->create()->setData(['success' => true])->setStatusHeader(200);
            } else {
                return $this->resultJsonFactory->create()->setData(['error' => 'Order not found'])->setStatusHeader(404);
            }
        } else {
            return $this->resultJsonFactory->create()->setData(['error' => 'Invalid notification data'])->setStatusHeader(400);
        }
    }

    /**
     * Cabecera X-Khipu-Signature: "t=<timestamp>,s=<firma>", con
     * firma = base64(hmac_sha256(t + "." + cuerpo, secret)). Una cabecera mal
     * formada es inválida (antes daba un warning y el webhook respondía 500).
     */
    public function isValidSignature(string $rawBody, string $signatureHeader, string $secret): bool
    {
        $t_value = '';
        $s_value = '';
        foreach (explode(',', $signatureHeader) as $part) {
            $kv = explode('=', $part, 2);
            if (count($kv) !== 2) {
                continue;
            }
            [$key, $value] = $kv;
            if ($key === 't') {
                $t_value = $value;
            } elseif ($key === 's') {
                $s_value = $value;
            }
        }

        if ($t_value === '' || $s_value === '' || $secret === '') {
            return false;
        }

        $hmac_base64 = base64_encode(hash_hmac('sha256', $t_value . '.' . $rawBody, $secret, true));

        return hash_equals($hmac_base64, $s_value);
    }


    public function validateKhipuCallback(Order $order, $notificationData, $apiVersion)
    {
        if (!$order || !$order->getIncrementId()) {
            throw new \Exception('Order #' . $_REQUEST['order_id'] . ' does not exist');
        }

        if ($apiVersion != '3.0') {
            throw new \Exception('Invalid notification API version.');
        }

        if ($notificationData['receiver_id'] != $this->scopeConfig->getValue('payment/simplified/merchant_id')) {
            throw new \Exception('Invalid receiver ID');
        }

        $payment = $order->getPayment();
        $paymentId = (string) $notificationData['payment_id'];
        $cobroGuardado = (string) $payment->getAdditionalInformation('khipu_payment_id');
        $conCobroAnterior = $paymentId !== $cobroGuardado;

        // Cada cobro lleva su propio token en `custom` (Simplified::getKhipuRequest crea uno
        // nuevo por cobro), así que solo se compara cuando la notificación es del cobro
        // guardado. La de un cobro anterior trae el token viejo: la decide la consulta a
        // Khipu de verificarCobroDistinto (pedido, estado, monto y moneda).
        if (!$conCobroAnterior
            && $notificationData['custom'] != $payment->getAdditionalInformation('khipu_order_token')
        ) {
            throw new \Exception('Invalid transaction ID');
        }

        if ($notificationData['amount'] != number_format($order->getGrandTotal(),
                $this->khipuPayment->getDecimalPlaces($order->getOrderCurrencyCode()), '.', '')
        ) {
            throw new \Exception('Amount mismatch');
        }

        if ($notificationData['currency'] != $order->getOrderCurrencyCode()) {
            throw new \Exception('Currency mismatch');
        }

        // Khipu reintenta la notificación si no recibe el 200 a tiempo. Si este
        // cobro ya quedó registrado (CaptureRegistrar guarda su id como
        // last_trans_id), se responde OK sin facturar ni avisar al cliente otra vez.
        if ((string) $payment->getLastTransId() === $paymentId) {
            return;
        }
        // Lo mismo si ya se dejó la nota de pago sobre un pedido cancelado o ya pagado.
        if ((string) $payment->getAdditionalInformation(self::PAID_AFTER_CANCEL) === $paymentId
            || (string) $payment->getAdditionalInformation(self::PAID_TWICE) === $paymentId
        ) {
            return;
        }

        // El pago es de un cobro distinto al guardado en el pedido: solo se
        // acepta si Khipu confirma que ese cobro es de esta cuenta, está pagado y
        // es de este pedido por este monto. Si no, se lanza y el pedido no cambia.
        if ($conCobroAnterior) {
            $this->verificarCobroDistinto($order, $paymentId, $cobroGuardado);
        }

        if (in_array($order->getState(), [Order::STATE_CANCELED, Order::STATE_CLOSED], true)) {
            $this->registrarPagoDePedidoCancelado($order, $notificationData);
            return;
        }

        // Ya pagado con otro cobro (dos cobros pagados del mismo pedido): no se factura de nuevo.
        $cobroPagado = (string) $payment->getLastTransId();
        if ($cobroPagado !== '' || (float) $order->getTotalInvoiced() > 0) {
            $this->registrarPagoDePedidoYaPagado($order, $notificationData, $cobroPagado);
            return;
        }

        // Solo datos del cobro, el medio y el banco: el historial no guarda datos del
        // pagador (nombre, correo, RUT/DNI, cuenta bancaria) ni asunto y cuerpo.
        // Minimización, Ley 21.719.
        $responseTxt = 'Pago Khipu Aceptado<br>';
        $responseTxt .= 'PaymentId: ' . $paymentId . '<br>';
        $responseTxt .= 'Amount: ' . $notificationData['amount'] . ' ' . $notificationData['currency'] . '<br>';
        $responseTxt .= 'Status: done<br>';
        // Un pago LigoPay no trae `bank`.
        $responseTxt .= 'Payment Method: ' . ($notificationData['payment_method'] ?? '') . '<br>';
        $responseTxt .= 'Bank: ' . ($notificationData['bank'] ?? '') . '<br>';

        $invoice = $order->prepareInvoice();

        $this->captureRegistrar->register(
            $payment,
            $invoice,
            $notificationData['payment_id'],
            self::sinDatosPersonales($notificationData)
        );

        $invoice->register();
        $invoice->save();
        $payment->save();

        $paymentCompleteStatus = $this->scopeConfig->getValue('payment/simplified/payment_complete_status');

        $order->setState($paymentCompleteStatus, false, "Pago Realizado con Khipu", true);
        $order->setStatus($order->getConfig()->getStateDefaultStatus($paymentCompleteStatus));
        $order->setIsCustomerNotified(true);
        $order->addStatusToHistory($paymentCompleteStatus, $responseTxt);
        if ($conCobroAnterior) {
            $order->addCommentToStatusHistory(__(
                'Khipu: este pedido se pagó con un cobro anterior, %1 (el cobro guardado era %2). '
                . 'Khipu confirmó que ese cobro está pagado y es de este pedido, por este monto.',
                $paymentId,
                $cobroGuardado !== '' ? $cobroGuardado : '-'
            ));
        }
        $order->save();

        if ($conCobroAnterior && $cobroGuardado !== '') {
            $this->borrarCobroGuardado($order, $cobroGuardado);
        }

        $this->orderSender->send($order);
    }

    /**
     * El pedido se pagó con un cobro anterior: el cobro guardado (el último que
     * se creó) puede seguir vivo en Khipu. Se borra con la regla de siempre
     * para que el comprador no pague dos veces; si no se puede, queda una nota.
     * Nunca cambia la respuesta a Khipu: el pago ya quedó registrado.
     */
    private function borrarCobroGuardado(Order $order, string $cobroGuardado): void
    {
        try {
            $resultado = $this->chargeDeleter->deleteCharge($order, $cobroGuardado);
        } catch (\Throwable $e) {
            $this->khipuLogger->error('Error inesperado al borrar el cobro guardado de un pedido pagado con un cobro anterior', [
                'order' => $order->getIncrementId(),
                'payment_id' => $cobroGuardado,
                'error' => $e->getMessage(),
            ]);
            $resultado = PendingChargeDeleter::UNKNOWN;
        }

        if ($resultado === PendingChargeDeleter::PAID) {
            $nota = __(
                'Khipu: el cobro guardado %1 también figura pagado o en verificación en Khipu, así que no se borró. '
                . 'Revisa si el comprador pagó dos veces.',
                $cobroGuardado
            );
        } elseif (in_array($resultado, [PendingChargeDeleter::UNKNOWN, PendingChargeDeleter::DELETE_FAILED], true)) {
            $nota = __(
                'Khipu: no se pudo borrar el cobro guardado %1 en Khipu, así que el comprador aún podría pagarlo. '
                . 'Si Khipu confirma ese pago, quedará una nota en este pedido y no se facturará de nuevo.',
                $cobroGuardado
            );
        } else {
            return;
        }

        try {
            $order->addCommentToStatusHistory($nota);
            $order->save();
        } catch (\Throwable $e) {
            $this->khipuLogger->error('No se pudo guardar la nota del cobro guardado', [
                'order' => $order->getIncrementId(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Khipu informó el pago de un pedido que ya estaba pagado con otro cobro:
     * no se factura de nuevo. Nota para el comercio (una sola por cobro), línea
     * en el log y 200, igual que con un pedido cancelado.
     */
    private function registrarPagoDePedidoYaPagado(Order $order, array $notificationData, string $cobroPagado): void
    {
        $paymentId = (string) $notificationData['payment_id'];

        $this->khipuLogger->warning('Khipu informó otro pago de un pedido ya pagado; no se factura de nuevo', [
            'order' => $order->getIncrementId(),
            'state' => $order->getState(),
            'payment_id' => $paymentId,
            'paid_payment_id' => $cobroPagado,
            'amount' => $notificationData['amount'],
            'currency' => $notificationData['currency'],
        ]);

        $order->getPayment()->setAdditionalInformation(self::PAID_TWICE, $paymentId);
        $order->addCommentToStatusHistory(__(
            'Khipu informó que el cobro %1 se pagó (%2 %3), pero este pedido ya estaba pagado con el cobro %4. '
            . 'No se facturó de nuevo. Revisa si el comprador pagó dos veces y, si es así, devuélvele el dinero de uno de los cobros.',
            $paymentId,
            $notificationData['amount'],
            $notificationData['currency'],
            $cobroPagado !== '' ? $cobroPagado : '-'
        ));
        $order->save();
    }

    /**
     * G4: la notificación trae un payment_id distinto al cobro guardado. Se
     * consulta ese cobro a Khipu con las credenciales de la tienda; se acepta
     * solo si responde 2xx (es de esta cuenta), está `done`, su transaction_id
     * es este pedido y el monto y la moneda calzan. En cualquier otro caso
     * (400, 403, otro estado, otro pedido, otro monto, sin respuesta) se
     * rechaza sin cambiar el pedido.
     *
     * @throws \Exception si no se acepta
     */
    private function verificarCobroDistinto(Order $order, string $paymentId, string $cobroGuardado): void
    {
        $contexto = [
            'order' => $order->getIncrementId(),
            'payment_id' => $paymentId,
            'stored_payment_id' => $cobroGuardado,
        ];

        try {
            $cobro = $this->refundService->getPayment($paymentId);
        } catch (\Throwable $e) {
            $httpCode = $e instanceof RefundException ? $e->getHttpCode() : 0;
            // 400: la cuenta no ve ese cobro (otra cuenta o no existe) → rechazo definitivo.
            // 403, 404, 429, 5xx, sin respuesta → no se sabe: 503 para que Khipu reintente.
            $definitivo = $e instanceof RefundException
                && RefundService::classifyPaymentError($httpCode) === RefundService::PAYMENT_NOT_OURS;
            $this->khipuLogger->warning(
                $definitivo
                    ? 'Notificación rechazada: no se pudo confirmar en Khipu un cobro distinto al guardado'
                    : 'Notificación pospuesta: Khipu no respondió sobre un cobro distinto al guardado; se pide reintento',
                $contexto + ['http_code' => $httpCode, 'error' => $e->getMessage()]
            );
            throw $definitivo
                ? new \Exception('Payment id mismatch')
                : new \Exception('Payment could not be verified, retry later', self::HTTP_RETRY);
        }

        $decimales = $this->khipuPayment->getDecimalPlaces($order->getOrderCurrencyCode());
        $motivos = [];
        if ((string) ($cobro->payment_id ?? '') !== $paymentId) {
            $motivos[] = 'payment_id';
        }
        if ((string) ($cobro->status ?? '') !== 'done') {
            $motivos[] = 'status ' . (string) ($cobro->status ?? '');
        }
        if ((string) ($cobro->transaction_id ?? '') !== (string) $order->getIncrementId()) {
            $motivos[] = 'transaction_id';
        }
        if (!is_numeric($cobro->amount ?? null)
            || number_format((float) $cobro->amount, $decimales, '.', '')
                !== number_format((float) $order->getGrandTotal(), $decimales, '.', '')
        ) {
            $motivos[] = 'amount';
        }
        if ((string) ($cobro->currency ?? '') !== (string) $order->getOrderCurrencyCode()) {
            $motivos[] = 'currency';
        }

        // Solo en verificación (todo lo demás calza): todavía no está pagado; Khipu reintenta.
        if ($motivos === ['status verifying']) {
            $this->khipuLogger->warning('Notificación pospuesta: el cobro distinto al guardado sigue en verificación; se pide reintento', $contexto);
            throw new \Exception('Payment is still verifying, retry later', self::HTTP_RETRY);
        }
        if ($motivos !== []) {
            $this->khipuLogger->warning('Notificación rechazada: el cobro distinto al guardado no calza con el pedido', $contexto + [
                'motivos' => $motivos,
            ]);
            throw new \Exception('Payment id mismatch');
        }

        $this->khipuLogger->info('Pago con un cobro distinto al guardado, confirmado en Khipu', $contexto);
    }

    /**
     * Khipu informó un pago confirmado para un pedido cancelado o cerrado: no
     * se factura, no cambia de estado y no se toca el stock. Queda una nota
     * para el comercio (una sola por cobro) y una línea en el log. Se responde
     * 200 para que Khipu no la reintente.
     */
    private function registrarPagoDePedidoCancelado(Order $order, array $notificationData): void
    {
        $paymentId = (string) $notificationData['payment_id'];

        $this->khipuLogger->warning('Khipu informó el pago de un pedido cancelado; no se factura', [
            'order' => $order->getIncrementId(),
            'state' => $order->getState(),
            'payment_id' => $paymentId,
            'amount' => $notificationData['amount'],
            'currency' => $notificationData['currency'],
        ]);

        $order->getPayment()->setAdditionalInformation(self::PAID_AFTER_CANCEL, $paymentId);
        $order->addCommentToStatusHistory(__(
            'Khipu informó que el cobro %1 se pagó (%2 %3), pero este pedido ya estaba cancelado. '
            . 'No se facturó, no cambió de estado y el stock no se tocó. '
            . 'Revisa el caso: entrega lo pagado con un pedido nuevo o devuelve el dinero al comprador.',
            $paymentId,
            $notificationData['amount'],
            $notificationData['currency']
        ));
        $order->save();
    }
}
