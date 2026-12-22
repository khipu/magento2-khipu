<?php
namespace Khipu\Payment\Controller\Payment;

use Khipu\Payment\Model\Credentials\CredentialState;
use Khipu\Payment\Model\Notification\Rejection;
use Khipu\Payment\Model\PendingChargeDeleter;
use Khipu\Payment\Model\Simplified;
use Khipu\Payment\Model\Refund\CaptureRegistrar;
use Khipu\Payment\Model\Refund\RefundException;
use Khipu\Payment\Model\Refund\Service as RefundService;
use Psr\Log\LoggerInterface;
use Magento\Backend\Model\UrlInterface as BackendUrl;
use Magento\Framework\App\Action\Action;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Notification\NotifierInterface;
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
    protected $lockManager;
    protected $notifier;
    protected $backendUrl;
    protected $credentialState;

    /**
     * Segundos que una notificación espera a otra del mismo pedido. Si no se
     * libera, se responde 503 y Khipu reintenta.
     */
    public const LOCK_TIMEOUT = 10;

    /**
     * payment_id del último pago que Khipu informó para este pedido ya cancelado
     * (en additional_information). Evita repetir la nota si Khipu reintenta.
     */
    public const PAID_AFTER_CANCEL = 'khipu_paid_after_cancel';

    /** Igual, para el pago de un pedido que ya estaba pagado con otro cobro. */
    public const PAID_TWICE = 'khipu_paid_twice';

    /**
     * Únicos campos de la notificación que se guardan en la transacción de
     * captura (khipu_raw_notification): datos del cobro, el medio y el banco.
     * Es una lista permitida: los datos del pagador (nombre, correo, RUT/DNI,
     * cuenta), el usuario responsable, el asunto y cuerpo, el token `custom`, el
     * enlace al recibo (`receipt_url`, la página de Khipu muestra al pagador) y
     * cualquier campo que Khipu agregue más adelante no se guardan.
     * Minimización, Ley 21.719.
     */
    public const STORED_FIELDS = [
        'payment_id', 'receiver_id', 'transaction_id', 'amount', 'discount', 'currency',
        'payment_method', 'bank', 'bank_id', 'conciliation_date',
        'out_of_date_conciliation',
    ];

    /** Solo los STORED_FIELDS de la notificación, para guardarla en la transacción de captura. */
    public static function sinDatosPersonales(array $notificationData): array
    {
        return array_intersect_key($notificationData, array_flip(self::STORED_FIELDS));
    }

    /** Código de la excepción (y respuesta HTTP) para que Khipu reintente la notificación. */
    public const HTTP_RETRY = 503;

    /** Respuesta HTTP ante un error inesperado al procesar una notificación con firma válida. */
    public const HTTP_ERROR = 500;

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
        PendingChargeDeleter $chargeDeleter,
        LockManagerInterface $lockManager,
        NotifierInterface $notifier,
        BackendUrl $backendUrl,
        CredentialState $credentialState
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
        $this->lockManager = $lockManager;
        $this->notifier = $notifier;
        $this->backendUrl = $backendUrl;
        $this->credentialState = $credentialState;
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
            throw new \RuntimeException('Missing secret in configuration');
        }
        $raw_post = $this->leerCuerpo();
        $signature = $_SERVER['HTTP_X_KHIPU_SIGNATURE'] ?? '';

        if (!$signature) {
            return $this->resultJsonFactory->create()->setData(['error' => 'Missing signature header'])->setStatusHeader(400);
        }

        // Sin esto, cualquiera que conozca la URL podría marcar un pedido como pagado.
        if (!$this->isValidSignature((string) $raw_post, (string) $signature, (string) $secret)) {
            $this->contarFirmaQueNoCalza((string) $signature, (string) $raw_post);
            return $this->resultJsonFactory->create()->setData(['error' => 'Invalid signature'])->setStatusHeader(401);
        }
        $this->registrarFirmaQueCalza();

        // Con la firma ya verificada, cualquier error inesperado responde 500 con
        // un texto fijo: Khipu reintenta y el detalle queda solo en el log.
        try {
            return $this->atender((string) $raw_post);
        } catch (\Throwable $e) {
            $this->khipuLogger->error('Error inesperado al procesar la notificación de pago', [
                'exception' => get_class($e),
                'error' => $e->getMessage(),
            ]);
            return $this->resultJsonFactory->create()
                ->setData(['error' => 'Internal error, retry later'])
                ->setStatusHeader(self::HTTP_ERROR);
        }
    }

    /** Atiende una notificación cuya firma ya se verificó. */
    private function atender(string $raw_post)
    {
        $notificationData = json_decode($raw_post, true);

        if (!is_array($notificationData) || !isset($notificationData['payment_id'])) {
            return $this->resultJsonFactory->create()->setData(['error' => 'Invalid notification data'])->setStatusHeader(400);
        }

        // Dos notificaciones del mismo pedido a la vez (reintento de Khipu, o dos
        // cobros pagados) podrían facturar dos veces: se atienden de a una. El
        // pedido se carga dentro del candado, así la segunda ve lo que guardó la primera.
        $incrementId = (string) ($notificationData['transaction_id'] ?? '');
        $candado = 'khipu_order_' . $incrementId;
        if (!$this->lockManager->lock($candado, self::LOCK_TIMEOUT)) {
            $this->khipuLogger->warning('Notificación pospuesta: otra notificación del mismo pedido está en curso; se pide reintento', [
                'order' => $incrementId,
                'payment_id' => (string) $notificationData['payment_id'],
            ]);
            return $this->resultJsonFactory->create()
                ->setData(['error' => 'Order is being processed, retry later'])
                ->setStatusHeader(self::HTTP_RETRY);
        }

        try {
            return $this->procesar($notificationData, $incrementId);
        } finally {
            $this->lockManager->unlock($candado);
        }
    }

    /** Cuerpo crudo de la notificación (aparte para poder probar execute()). */
    protected function leerCuerpo(): string
    {
        return (string) file_get_contents('php://input');
    }

    private function procesar(array $notificationData, string $incrementId)
    {
        $order = $this->order->loadByIncrementId($incrementId);
        if (!$order->getId()) {
            return $this->resultJsonFactory->create()->setData(['error' => 'Order not found'])->setStatusHeader(404);
        }

        try {
            $this->validateKhipuCallback($order, $notificationData, '3.0');
        } catch (Rejection $e) {
            // 503 = no se pudo decidir ahora (Khipu no respondió, o el cobro sigue en
            // verificación): Khipu reintenta. Todo lo demás es un rechazo (400).
            $codigo = $e->getCode() === self::HTTP_RETRY ? self::HTTP_RETRY : 400;
            return $this->resultJsonFactory->create()->setData(['error' => $e->getMessage()])->setStatusHeader($codigo);
        }

        return $this->resultJsonFactory->create()->setData(['success' => true])->setStatusHeader(200);
    }

    /**
     * Cabecera X-Khipu-Signature: "t=<timestamp>,s=<firma>", con
     * firma = base64(hmac_sha256(t + "." + cuerpo, secret)). Una cabecera mal
     * formada es inválida (antes daba un warning y el webhook respondía 500).
     */
    public function isValidSignature(string $rawBody, string $signatureHeader, string $secret): bool
    {
        [$t_value, $s_value] = self::partesDeLaFirma($signatureHeader);

        if ($t_value === '' || $s_value === '' || $secret === '') {
            return false;
        }

        $hmac_base64 = base64_encode(hash_hmac('sha256', $t_value . '.' . $rawBody, $secret, true));

        return hash_equals($hmac_base64, $s_value);
    }


    /**
     * [t, s] de la cabecera X-Khipu-Signature ("t=<timestamp>,s=<firma>"); '' si
     * falta. Tolera espacios alrededor de cada parte y campos que no conoce.
     */
    private static function partesDeLaFirma(string $signatureHeader): array
    {
        $t_value = '';
        $s_value = '';
        foreach (explode(',', $signatureHeader) as $part) {
            $kv = explode('=', $part, 2);
            if (count($kv) !== 2) {
                continue;
            }
            $key = trim($kv[0]);
            $value = trim($kv[1]);
            if ($key === 't') {
                $t_value = $value;
            } elseif ($key === 's') {
                $s_value = $value;
            }
        }

        return [$t_value, $s_value];
    }

    /**
     * Una firma con forma de Khipu que no calza con el Secret cuenta para el aviso
     * del admin (CredentialState): suele ser un Secret mal copiado y los pedidos
     * pagados quedan pendientes. Solo cuenta lo que de verdad viene de Khipu: la
     * cabecera tiene forma de firma de Khipu y el cuerpo es de un cobro pendiente
     * de esta tienda (ver esDeUnCobroPendiente). Nunca cambia la respuesta.
     */
    private function contarFirmaQueNoCalza(string $signatureHeader, string $rawBody): void
    {
        try {
            [$t, $s] = self::partesDeLaFirma($signatureHeader);
            if ($this->credentialState->isWellFormedSignature($t, $s) && $this->esDeUnCobroPendiente($rawBody)) {
                $this->credentialState->recordSignatureMismatch();
            }
        } catch (\Throwable $e) {
            $this->khipuLogger->warning('No se pudo registrar la firma que no calza', ['error' => $e->getMessage()]);
        }
    }

    /**
     * State y status del pedido pagado, a partir de «Estado del pago Exitoso». Ese
     * campo guarda un status: vale si pertenece a un state de pedido pagado
     * (processing o complete). Vacío, o un status de otro state (o que ya no
     * existe), cae a processing con su status por defecto.
     *
     * @return array{0:string,1:string}
     */
    private function estadoDePedidoPagado(Order $order): array
    {
        $configurado = trim((string) $this->scopeConfig->getValue('payment/simplified/payment_complete_status'));
        $config = $order->getConfig();
        if ($configurado !== '') {
            foreach ([Order::STATE_PROCESSING, Order::STATE_COMPLETE] as $estado) {
                if (in_array($configurado, (array) $config->getStateStatuses($estado, false), true)) {
                    return [$estado, $configurado];
                }
            }
        }
        $porDefecto = (string) $config->getStateDefaultStatus(Order::STATE_PROCESSING);

        return [Order::STATE_PROCESSING, $porDefecto !== '' ? $porDefecto : Order::STATE_PROCESSING];
    }

    /**
     * ¿El cuerpo es la notificación de un cobro pendiente de esta tienda? El pedido
     * existe, es de Khipu, espera el pago, y el cuerpo trae el token de ese cobro
     * (`custom`), que solo conocen la tienda y Khipu: no llega al navegador del
     * comprador. Se compara en tiempo constante.
     */
    private function esDeUnCobroPendiente(string $rawBody): bool
    {
        $datos = json_decode($rawBody, true);
        if (!is_array($datos)) {
            return false;
        }
        $incrementId = $datos['transaction_id'] ?? null;
        $custom = $datos['custom'] ?? null;
        if (!is_string($incrementId) || $incrementId === '' || strlen($incrementId) > 64
            || !is_string($custom) || $custom === ''
        ) {
            return false;
        }

        $order = $this->order->loadByIncrementId($incrementId);
        if (!$order->getId()
            || !in_array($order->getState(), [Order::STATE_NEW, Order::STATE_PENDING_PAYMENT], true)
        ) {
            return false;
        }
        $payment = $order->getPayment();
        if (!$payment || $payment->getMethod() !== 'simplified') {
            return false;
        }
        $token = (string) $payment->getAdditionalInformation('khipu_order_token');

        return $token !== '' && hash_equals($token, $custom);
    }

    private function registrarFirmaQueCalza(): void
    {
        try {
            $this->credentialState->recordSignatureMatch();
        } catch (\Throwable $e) {
            $this->khipuLogger->warning('No se pudo borrar el conteo de firmas que no calzan', ['error' => $e->getMessage()]);
        }
    }

    public function validateKhipuCallback(Order $order, $notificationData, $apiVersion)
    {
        if (!$order || !$order->getIncrementId()) {
            throw new Rejection('Order #' . $_REQUEST['order_id'] . ' does not exist');
        }

        if ($apiVersion != '3.0') {
            throw new Rejection('Invalid notification API version.');
        }

        if ($notificationData['receiver_id'] != $this->scopeConfig->getValue('payment/simplified/merchant_id')) {
            throw new Rejection('Invalid receiver ID');
        }

        $payment = $order->getPayment();
        $paymentId = (string) $notificationData['payment_id'];
        $cobroGuardado = (string) $payment->getAdditionalInformation('khipu_payment_id');
        $conCobroAnterior = $paymentId !== $cobroGuardado;

        // Cada cobro lleva su propio token en `custom` (Simplified::getKhipuRequest crea uno
        // nuevo por cobro), así que solo se compara cuando la notificación es del cobro
        // guardado. La de un cobro anterior trae el token viejo: la decide la consulta a
        // Khipu de verificarCobroDistinto (pedido, estado, monto y moneda).
        if (!$conCobroAnterior) {
            // Comparación en tiempo constante; un token vacío (o que falta) nunca calza.
            $token = (string) $payment->getAdditionalInformation('khipu_order_token');
            $custom = $notificationData['custom'] ?? '';
            if ($token === '' || !is_string($custom) || !hash_equals($token, $custom)) {
                throw new Rejection('Invalid transaction ID');
            }
        }

        if ($notificationData['amount'] != number_format($order->getGrandTotal(),
                $this->khipuPayment->getDecimalPlaces($order->getOrderCurrencyCode()), '.', '')
        ) {
            throw new Rejection('Amount mismatch');
        }

        if ($notificationData['currency'] != $order->getOrderCurrencyCode()) {
            throw new Rejection('Currency mismatch');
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

        [$estadoPagado, $statusPagado] = $this->estadoDePedidoPagado($order);

        $order->setState($estadoPagado);
        $order->setStatus($statusPagado);
        $order->setIsCustomerNotified(true);
        $order->addStatusToHistory($statusPagado, $responseTxt);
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

        $this->avisarEnElPanel(
            $order,
            __('Khipu: el pedido #%1 se pagó dos veces', $order->getIncrementId()),
            __(
                'Khipu informó que el cobro %1 se pagó (%2 %3), pero el pedido #%4 ya estaba pagado con el cobro %5. '
                . 'No se facturó de nuevo. Revisa si el comprador pagó dos veces y, si es así, devuélvele el dinero de uno de los cobros.',
                $paymentId,
                $notificationData['amount'],
                $notificationData['currency'],
                $order->getIncrementId(),
                $cobroPagado !== '' ? $cobroPagado : '-'
            )
        );
    }

    /**
     * Aviso en el panel de Magento (campana de notificaciones), con enlace al
     * pedido, para un pago que el comercio tiene que revisar. Se llama una sola
     * vez por cobro: después de guardar la marca PAID_AFTER_CANCEL o PAID_TWICE,
     * que corta las repeticiones. Sin datos del pagador. Si falla, queda en el
     * log y la respuesta a Khipu no cambia: la nota del historial ya quedó.
     */
    private function avisarEnElPanel(Order $order, $titulo, $descripcion): void
    {
        try {
            $this->notifier->addMajor((string) $titulo, (string) $descripcion, $this->urlDelPedido($order));
        } catch (\Throwable $e) {
            $this->khipuLogger->error('No se pudo dejar el aviso en el panel', [
                'order' => $order->getIncrementId(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Enlace al pedido en el admin. La notificación se procesa fuera del admin,
     * donde no hay clave secreta de URL: el enlace va a una acción del módulo
     * que no la exige y redirige al pedido con la clave (Adminhtml\Order\View).
     */
    private function urlDelPedido(Order $order): string
    {
        try {
            $this->backendUrl->turnOffSecretKey();
            return (string) $this->backendUrl->getUrl('khipupayment/order/view', ['order_id' => $order->getId()]);
        } catch (\Throwable $e) {
            $this->khipuLogger->warning('No se pudo armar el enlace al pedido para el aviso', [
                'order' => $order->getIncrementId(),
                'error' => $e->getMessage(),
            ]);
            return '';
        }
    }

    /**
     * G4: la notificación trae un payment_id distinto al cobro guardado. Se
     * consulta ese cobro a Khipu con las credenciales de la tienda; se acepta
     * solo si responde 2xx (es de esta cuenta), está `done`, su transaction_id
     * es este pedido y el monto y la moneda calzan. En cualquier otro caso
     * (400, 403, otro estado, otro pedido, otro monto, sin respuesta) se
     * rechaza sin cambiar el pedido.
     *
     * @throws Rejection si no se acepta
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
                ? new Rejection('Payment id mismatch')
                : new Rejection('Payment could not be verified, retry later', self::HTTP_RETRY);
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
            throw new Rejection('Payment is still verifying, retry later', self::HTTP_RETRY);
        }
        if ($motivos !== []) {
            $this->khipuLogger->warning('Notificación rechazada: el cobro distinto al guardado no calza con el pedido', $contexto + [
                'motivos' => $motivos,
            ]);
            throw new Rejection('Payment id mismatch');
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

        $this->avisarEnElPanel(
            $order,
            __('Khipu: pago recibido en el pedido cancelado #%1', $order->getIncrementId()),
            __(
                'Khipu informó que el cobro %1 se pagó (%2 %3), pero el pedido #%4 ya estaba cancelado. '
                . 'No se facturó. Revisa el caso: entrega lo pagado con un pedido nuevo o devuelve el dinero al comprador.',
                $paymentId,
                $notificationData['amount'],
                $notificationData['currency'],
                $order->getIncrementId()
            )
        );
    }
}
