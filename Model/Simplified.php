<?php

namespace Khipu\Payment\Model;

use Khipu\Payment\Model\Config\MethodsTable;
use Khipu\Payment\Model\Credentials\CredentialState;
use Magento\Framework\Api\AttributeValueFactory;
use Magento\Framework\Api\ExtensionAttributesFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;
use Magento\Framework\UrlInterface;
use Magento\Payment\Helper\Data;
use Magento\Payment\Model\Method\AbstractMethod;
use Magento\Payment\Model\Method\Logger;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Api\Data\PaymentInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Khipu\Payment\Model\Refund\ErrorTranslator;
use Khipu\Payment\Model\Refund\NoticeBuilder;
use Khipu\Payment\Model\Refund\RefundException;
use Khipu\Payment\Model\Refund\Service as RefundService;
use Magento\Framework\Message\ManagerInterface;
use Psr\Log\LoggerInterface;

class Simplified extends AbstractMethod
{
    const KHIPU_MAGENTO_VERSION = "2.8.2";
    const API_VERSION = "3.0";

    /**
     * Tolerancia al comparar el monto que Khipu dice haber reversado contra el
     * que se pidió. Media unidad de la moneda con más decimales que se maneja
     * (CLF, 4), para absorber la representación decimal y nada más.
     */
    const TOLERANCIA_MONTO = 0.00005;

    const MODE_EMBEDDED = 'embedded';
    const MODE_REDIRECT = 'redirect';

    /** Claves en additional_information del pago con el medio elegido en el checkout. */
    const INFO_METHOD = 'khipu_payment_method';
    const INFO_METHOD_TITLE = 'khipu_payment_method_title';

    /**
     * Token del pedido para la URL de cancelación (en additional_information) y
     * nombre del parámetro que lo lleva. La página de fallo solo cancela un
     * pedido que tiene token si la URL trae el mismo.
     */
    const INFO_CANCEL_TOKEN = 'khipu_cancel_token';
    const CANCEL_PARAM = 'khipu_cancel';

    /** Largo máximo de `subject` y `body` de un cobro en la API de Khipu. */
    const SUBJECT_MAX = 255;
    const BODY_MAX = 5120;

    protected $_code = 'simplified';
    protected $_infoBlockType = \Khipu\Payment\Block\Info::class;
    protected $_isInitializeNeeded = true;
    protected $urlBuilder;
    protected $paymentMethods;
    protected $methodsTable;
    protected $credentialState;
    protected $storeManager;
    protected $orderSender;
    protected $refundService;
    protected $errorTranslator;
    protected $khipuLogger;
    protected $noticeBuilder;
    protected $messageManager;
    protected $_canOrder = true;
    protected $_canAuthorize = true;
    protected $_canUseCheckout = true;
    protected $_canUseInternal = false;
    protected $_canFetchTransactionInfo = true;
    protected $_canRefund = true;
    protected $_canRefundInvoicePartial = true;

    public function __construct(
        Context $context,
        Registry $registry,
        ExtensionAttributesFactory $extensionFactory,
        AttributeValueFactory $customAttributeFactory,
        Data $paymentData,
        ScopeConfigInterface $scopeConfig,
        Logger $logger,
        UrlInterface $urlBuilder,
        StoreManagerInterface $storeManager,
        OrderSender $orderSender,
        RefundService $refundService,
        ErrorTranslator $errorTranslator,
        LoggerInterface $khipuLogger,
        NoticeBuilder $noticeBuilder,
        ManagerInterface $messageManager,
        PaymentMethods $paymentMethods,
        MethodsTable $methodsTable,
        CredentialState $credentialState,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = array()
    )
    {
        parent::__construct(
            $context,
            $registry,
            $extensionFactory,
            $customAttributeFactory,
            $paymentData,
            $scopeConfig,
            $logger,
            $resource,
            $resourceCollection,
            $data
        );

        $this->urlBuilder = $urlBuilder;
        $this->storeManager = $storeManager;
        $this->orderSender = $orderSender;
        $this->refundService = $refundService;
        $this->errorTranslator = $errorTranslator;
        $this->khipuLogger = $khipuLogger;
        $this->noticeBuilder = $noticeBuilder;
        $this->messageManager = $messageManager;
        $this->paymentMethods = $paymentMethods;
        $this->methodsTable = $methodsTable;
        $this->credentialState = $credentialState;
    }

    /**
     * ¿Está marcada como rechazada la API Key con la que cobra la tienda de
     * este carro? La marca es de las credenciales del alcance por defecto: una
     * tienda con su propia API Key no deja de ofrecer Khipu por ella.
     */
    private function apiKeyRechazada(?CartInterface $quote): bool
    {
        if (!$this->credentialState->isApiKeyRejected()) {
            return false;
        }
        $storeId = $quote !== null ? $quote->getStoreId() : null;
        $apiKey = (string) $this->getConfigData('api_key', $storeId);
        if ($apiKey === '') {
            return true;
        }

        return $this->credentialState->isApiKeyRejectedFor((string) $this->getConfigData('merchant_id', $storeId), $apiKey);
    }

    public function isAvailable(?CartInterface $quote = null)
    {
        return parent::isAvailable($quote)
            && !$this->apiKeyRechazada($quote)
            && $this->isOfferedInCheckout()
            && $this->hasPayableMethod($quote);
    }

    /**
     * Con tabla conectada, queda algún medio activo que sirva para el total del
     * carro (LigoPay y la transferencia manual tienen rango en soles, ver
     * PaymentMethods::limitOf). Sin carro
     * o sin tabla no hay nada que filtrar. El navegador aplica la misma regla
     * fila por fila, porque el total cambia sin recargar el checkout.
     */
    private function hasPayableMethod(?CartInterface $quote): bool
    {
        if ($quote === null || !$this->methodsTable->isConfigured()) {
            return true;
        }

        $moneda = (string) $quote->getQuoteCurrencyCode();
        $total = $quote->getGrandTotal();
        foreach ($this->methodsTable->activeMethods() as $fila) {
            if (!PaymentMethods::outOfRange((string) ($fila['id'] ?? ''), $moneda, $total)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Sin tabla conectada (recién actualizado desde 2.7.x, o cambió el
     * Merchant_ID) se ofrece el botón único de siempre, para que ninguna tienda
     * deje de cobrar por actualizar. Con tabla, solo si queda algún medio activo.
     */
    public function isOfferedInCheckout(): bool
    {
        return !$this->methodsTable->isConfigured() || $this->hasActiveMethods();
    }

    public function hasActiveMethods(): bool
    {
        return $this->methodsTable->activeMethods() !== [];
    }

    /**
     * Guarda en el pago el medio de Khipu que eligió el comprador, validando que
     * siga activo en la tabla. Sin medio (botón único, o checkouts por REST o
     * GraphQL que no lo mandan) no guarda nada: validate() decide.
     */
    public function assignData(DataObject $data)
    {
        parent::assignData($data);

        $additionalData = $data->getData(PaymentInterface::KEY_ADDITIONAL_DATA);
        $methodId = is_array($additionalData) ? ($additionalData[self::INFO_METHOD] ?? null) : null;
        if ($methodId === null || $methodId === '') {
            return $this;
        }

        $fila = is_string($methodId) ? $this->methodsTable->findActive($methodId) : null;
        if ($fila === null) {
            throw new LocalizedException(
                __('El medio de pago de Khipu elegido ya no está disponible. Recarga la página e intenta de nuevo.')
            );
        }

        $info = $this->getInfoInstance();
        $info->setAdditionalInformation(self::INFO_METHOD, $methodId);
        $info->setAdditionalInformation(self::INFO_METHOD_TITLE, (string) ($fila['title'] ?? $methodId));

        return $this;
    }

    /**
     * Además de la validación de Magento, rechaza un medio cuyo rango no
     * incluye el total (en soles: LigoPay hasta 500, la transferencia manual
     * sobre 500; ver PaymentMethods::limitOf). La fila ya se
     * oculta en el checkout; esto cubre un total que cambió después de elegirla
     * y los checkouts por REST o GraphQL. Magento la llama al fijar el medio en
     * el carro y de nuevo al crear el pedido, antes de guardarlo.
     */
    public function validate()
    {
        parent::validate();

        $info = $this->getInfoInstance();
        $methodId = $info->getAdditionalInformation(self::INFO_METHOD);
        $sinMedio = !is_string($methodId) || $methodId === '';
        if ($sinMedio && !$this->methodsTable->isConfigured()) {
            // Botón único sin tabla conectada: cobro sin restricción, como en 2.7.0.
            return $this;
        }

        if ($info instanceof Order\Payment) {
            $moneda = (string) $info->getOrder()->getOrderCurrencyCode();
            $total = $info->getOrder()->getGrandTotal();
        } else {
            $moneda = (string) $info->getQuote()->getQuoteCurrencyCode();
            $total = $info->getQuote()->getGrandTotal();
        }

        if ($sinMedio) {
            // Con tabla, un cobro sin medio dejaría pagar con cualquier medio de la
            // cuenta, también los que el comercio apagó (checkouts por REST o GraphQL
            // que no mandan el medio). Si solo un medio activo sirve para este total,
            // se usa ese; si no, hay que elegir.
            $fila = $this->unicoMedioPagable($moneda, $total);
            if ($fila === null) {
                throw new LocalizedException(__('Elige un medio de pago de Khipu.'));
            }
            $info->setAdditionalInformation(self::INFO_METHOD, (string) $fila['id']);
            $info->setAdditionalInformation(self::INFO_METHOD_TITLE, (string) ($fila['title'] ?? $fila['id']));

            return $this;
        }

        if (PaymentMethods::outOfRange($methodId, $moneda, $total)) {
            $titulo = $info->getAdditionalInformation(self::INFO_METHOD_TITLE);
            throw new LocalizedException($this->fueraDeRango(
                is_string($titulo) && $titulo !== '' ? $titulo : $methodId,
                PaymentMethods::limitOf($methodId),
                $total
            ));
        }

        return $this;
    }

    /**
     * La fila activa que sirve para este total, si es una sola. Con ninguna o
     * con varias, null.
     *
     * @param mixed $total
     */
    private function unicoMedioPagable(string $moneda, $total): ?array
    {
        $pagables = array_values(array_filter(
            $this->methodsTable->activeMethods(),
            static fn($fila) => is_array($fila) && (string) ($fila['id'] ?? '') !== ''
                && !PaymentMethods::outOfRange((string) $fila['id'], $moneda, $total)
        ));

        return count($pagables) === 1 ? $pagables[0] : null;
    }

    /**
     * Mensaje para un total fuera del rango del medio: nombra el borde que no
     * cumplió. Cada frase va completa en __() para que se pueda traducir.
     *
     * @param array{currency:string,min:?int,min_inclusive:bool,max:?int,max_inclusive:bool} $rango
     * @param mixed $total
     */
    private function fueraDeRango(string $medio, array $rango, $total): \Magento\Framework\Phrase
    {
        // Con los dos bordes, el total quedó bajo el mínimo si no supera su
        // valor; con uno solo, es ese.
        $bajoElMinimo = $rango['min'] !== null
            && ($rango['max'] === null || (int) round(((float) $total) * 100) <= $rango['min'] * 100);

        if ($bajoElMinimo) {
            return $rango['min_inclusive']
                ? __('%1 solo permite pagos desde %2 %3. Elige otro medio de pago.', $medio, $rango['min'], $rango['currency'])
                : __('%1 solo permite pagos de más de %2 %3. Elige otro medio de pago.', $medio, $rango['min'], $rango['currency']);
        }

        return $rango['max_inclusive']
            ? __('%1 solo permite pagos de hasta %2 %3. Elige otro medio de pago.', $medio, $rango['max'], $rango['currency'])
            : __('%1 solo permite pagos de menos de %2 %3. Elige otro medio de pago.', $medio, $rango['max'], $rango['currency']);
    }

    /**
     * Token de un cobro nuevo (va en `custom` y el webhook lo compara). 32
     * caracteres hexadecimales en minúscula, el mismo formato de antes, pero
     * de un generador criptográfico (random_bytes).
     */
    public static function nuevoToken(): string
    {
        return bin2hex(random_bytes(16));
    }

    public function getKhipuRequest(Order $order)
    {
        $payment = $order->getPayment();

        $methodId = $payment->getAdditionalInformation(self::INFO_METHOD);
        $methodId = is_string($methodId) && $methodId !== '' ? $methodId : null;
        $mode = $this->resolveMode($methodId);

        // Doble clic, recarga o reintento: no crear un segundo cobro para el mismo pedido.
        $existente = $this->existingPaymentResponse($order, $mode);
        if ($existente !== null) {
            return $existente;
        }

        $token = self::nuevoToken();
        $payment->setAdditionalInformation('khipu_order_token', $token);
        // El cobro nuevo lleva en su cancel_url el token de cancelación del pedido.
        if ((string) $payment->getAdditionalInformation(self::INFO_CANCEL_TOKEN) === '') {
            $payment->setAdditionalInformation(self::INFO_CANCEL_TOKEN, self::nuevoToken());
        }
        $payment->save();

        $description = array();
        foreach ($order->getAllItems() as $item) {
            $description[] = number_format($item->getQtyOrdered(), 0) . ' × ' . $item->getName();
        }

        $apiKey = $this->getConfigData('api_key');
        $notifyUrl = $this->urlBuilder->getUrl('khipupayment/payment/callback', array("order_id" => $order->getIncrementId()));
        $payerEmail = $order->getCustomerEmail();

        $paymentData = [
            'amount' => (float)number_format($order->getGrandTotal(), $this->getDecimalPlaces($order->getOrderCurrencyCode()), '.', ''),
            'currency' => $order->getOrderCurrencyCode(),
            'subject' => self::recortar(
                $this->storeManager->getWebsite()->getName() . ' Carro #' . $order->getIncrementId(),
                self::SUBJECT_MAX
            ),
            'transaction_id' => $order->getIncrementId(),
            'body' => self::recortar(join(', ', $description), self::BODY_MAX),
            'custom' => $payment->getAdditionalInformation('khipu_order_token'),
            'return_url' => $this->urlBuilder->getUrl('checkout/onepage/success'),
            'cancel_url' => $this->cancelUrl($order),
            'notify_url' => $notifyUrl,
            'notify_api_version' => '3.0',
            'payer_email' => $payerEmail
        ];

        $mandatory = $this->mandatoryPaymentMethod($methodId, $mode);
        if ($mandatory !== null) {
            $paymentData['mandatory_payment_method'] = $mandatory;
        }

        $ch = curl_init('https://payment-api.khipu.com/v3/payments');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'x-api-key: ' . $apiKey,
        ]);
        curl_setopt($ch, CURLOPT_USERAGENT, "khipu-api-php-client/" . self::API_VERSION . "|magento2-khipu/" . self::KHIPU_MAGENTO_VERSION);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($paymentData));
        curl_setopt($ch, CURLOPT_TIMEOUT, 30); // Timeout in seconds
        curl_setopt($ch, CURLOPT_FAILONERROR, true); // Fail on HTTP error
        // Verificación TLS activa (la de curl por defecto): esta llamada lleva la API key.

        $response = curl_exec($ch);
        $curlError = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        unset($ch);

        // Con FAILONERROR el cuerpo de un error no llega, así que un 401 o 403 se
        // confirma con una consulta de medios: si la API rechaza la API Key, Khipu
        // deja de ofrecerse y se avisa al comercio (ver CredentialState).
        $this->revisarRechazoDeApiKey($httpCode);

        if ($curlError) {
            $msg = "Error de comunicación con Khipu: " . $curlError;
            return ['reason' => $msg, 'status' => false];
        }

        $responseData = json_decode($response, true);
        if (isset($responseData['payment_id'])) {
            return $this->buildPaymentResponse($order, $responseData, $mode);
        } else {
            $msg = "Error de comunicación con Khipu.\n";
            if (isset($responseData['message'])) {
                $msg .= "Mensaje: " . $responseData['message'] . "\n";
            }
            return ['reason' => $msg, 'status' => false];
        }
    }

    /**
     * Texto recortado a un máximo de caracteres (no de bytes), que es como la
     * API de Khipu mide `subject` y `body`.
     */
    public static function recortar(string $texto, int $maximo): string
    {
        if (function_exists('mb_substr')) {
            return (string) mb_substr($texto, 0, $maximo, 'UTF-8');
        }
        // Sin mbstring: se corta en un límite de carácter UTF-8.
        if (preg_match('/^.{0,' . $maximo . '}/us', $texto, $m)) {
            return $m[0];
        }

        return substr($texto, 0, $maximo);
    }

    /**
     * URL a la que vuelve el comprador cuando no paga. Lleva el token de
     * cancelación del pedido; un pedido sin token (su cobro se creó con una
     * versión anterior) usa la URL sin parámetros.
     */
    public function cancelUrl(Order $order): string
    {
        $payment = $order->getPayment();
        $token = $payment ? (string) $payment->getAdditionalInformation(self::INFO_CANCEL_TOKEN) : '';
        if ($token === '') {
            return (string) $this->urlBuilder->getUrl('checkout/onepage/failure');
        }

        return (string) $this->urlBuilder->getUrl(
            'checkout/onepage/failure',
            ['_query' => [self::CANCEL_PARAM => $token]]
        );
    }

    /** Un 401 o 403 al crear el cobro: confirma si es la API Key (nunca lanza). */
    protected function revisarRechazoDeApiKey(int $httpCode): void
    {
        if ($httpCode === 401 || $httpCode === 403) {
            $this->refundService->confirmApiKeyRejection('POST /v3/payments', $httpCode);
        }
    }

    /**
     * Si el pedido ya tiene un cobro en Khipu, decide qué hacer con él en vez de
     * crear otro (un segundo cobro dejaba el primero pagable y, si el comprador
     * pagaba ese, el webhook traía el token viejo y el pedido quedaba pendiente).
     *
     * - Pendiente y vigente: se reutiliza (mismo token, mismas URLs).
     * - Ya pagado o en verificación: a la página de éxito, sin crear nada.
     * - Vencido o borrado (Khipu responde 200 con status "deleted", que la API
     *   no documenta): null, se crea otro.
     * - No reconocido por esta cuenta (p. ej. se cambiaron las credenciales de la tienda): no se toca
     *   en Khipu, se suelta la referencia con una nota en el pedido y se crea
     *   otro.
     * - No se pudo saber (404, 429, 5xx, sin respuesta, credenciales rechazadas):
     *   error para reintentar; crear otro podría duplicar.
     *
     * Qué significa cada respuesta de error lo decide
     * RefundService::classifyPaymentError(), por el código HTTP.
     *
     * @return array|null respuesta para el checkout, o null para crear un cobro nuevo
     */
    public function existingPaymentResponse(Order $order, string $mode): ?array
    {
        $paymentId = (string) $order->getPayment()->getAdditionalInformation('khipu_payment_id');
        if ($paymentId === '') {
            return null;
        }

        try {
            $cobro = $this->refundService->getPayment($paymentId);
        } catch (RefundException $e) {
            $caso = RefundService::classifyPaymentError($e->getHttpCode());
            if ($caso === RefundService::PAYMENT_NOT_OURS) {
                $this->khipuLogger->warning('Esta cuenta de Khipu no reconoce el cobro guardado; se crea otro', [
                    'order' => $order->getIncrementId(),
                    'payment_id' => $paymentId,
                    'http_code' => $e->getHttpCode(),
                    'error' => $e->getMessage(),
                ]);
                $order->getPayment()->unsAdditionalInformation('khipu_payment_id');
                $order->addCommentToStatusHistory(__(
                    'Khipu: la cuenta de Khipu configurada no reconoce el cobro %1 guardado en este pedido '
                    . '(HTTP %2): es de otra cuenta o ya no existe. No se tocó en Khipu y se crea un cobro nuevo.',
                    $paymentId,
                    $e->getHttpCode()
                ));
                $order->save();

                return null;
            }
            $this->khipuLogger->warning('No se pudo consultar el cobro existente; no se crea otro', [
                'order' => $order->getIncrementId(),
                'payment_id' => $paymentId,
                'http_code' => $e->getHttpCode(),
                'error' => $e->getMessage(),
            ]);
            return [
                'reason' => 'No pudimos confirmar el estado de tu pago en Khipu. Intenta nuevamente en unos segundos.',
                'status' => false,
            ];
        }

        if (in_array($cobro->status, ['verifying', 'done'], true)) {
            return [
                'status' => true,
                'payment_url' => $this->urlBuilder->getUrl('checkout/onepage/success'),
                'payment_id' => $paymentId,
                'mode' => self::MODE_REDIRECT,
            ];
        }

        if ($cobro->status !== 'pending' || $this->vencido($cobro->expires_date ?? null)) {
            return null;
        }

        return $this->buildPaymentResponse($order, (array) $cobro, $mode);
    }

    private function vencido(?string $expiresDate): bool
    {
        if ($expiresDate === null || $expiresDate === '') {
            return false;
        }

        try {
            return new \DateTimeImmutable($expiresDate) <= new \DateTimeImmutable('now');
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Arma la respuesta para el checkout a partir de la respuesta de Khipu.
     *
     * El ID del cobro se guarda antes que nada, incluso si falta la URL: el cobro
     * ya existe en Khipu y FailurePlugin lo necesita para borrarlo si la orden se
     * cancela. Antes se usaba $order->setKhipuPaymentId(), que no se persistía
     * porque sales_order no tiene esa columna.
     *
     * payment_url de la respuesta es la URL del medio en el sitio de Khipu: en
     * redirección el comprador va ahí, y en embebido es el respaldo si el modal
     * no puede atender el pago (ver khipu-embedded.js). Para los medios que se
     * crean con medio obligatorio es la payment_url de Khipu, que muestra solo
     * ese medio; la transferencia manual va a su URL propia, transfer_url.
     */
    public function buildPaymentResponse(Order $order, array $responseData, string $mode)
    {
        $payment = $order->getPayment();
        $payment->setAdditionalInformation('khipu_payment_id', $responseData['payment_id']);
        $payment->save();

        $methodId = $payment->getAdditionalInformation(self::INFO_METHOD);
        if (is_string($methodId) && PaymentMethods::isRegularTransfer($methodId)) {
            $paymentUrl = $responseData['transfer_url']
                ?? $responseData['payment_url']
                ?? null;
        } else {
            $paymentUrl = $responseData['payment_url']
                ?? $responseData['simplified_transfer_url']
                ?? $responseData['transfer_url']
                ?? null;
        }

        if (!$paymentUrl) {
            return ['reason' => 'Khipu no devolvió una URL de pago.', 'status' => false];
        }

        return [
            'status' => true,
            'payment_url' => $paymentUrl,
            'payment_id' => $responseData['payment_id'],
            'mode' => $mode,
        ];
    }

    /**
     * Modo de pago en el checkout según la fila del medio elegido. Pueden ser
     * embebidos los medios de Khipu Web (transferencia simplificada, LigoPay y
     * NAVE) cuya fila esté en "Embebido", y el modal se abre solo si la cuenta
     * todavía tiene ese medio. La transferencia manual no está en Khipu Web:
     * redirige siempre, aunque la tabla guardada diga otra cosa. En redirección
     * se va a la URL del medio (ver buildPaymentResponse).
     */
    public function resolveMode(?string $methodId): string
    {
        if (($methodId === null || $methodId === '') && !$this->methodsTable->isConfigured()) {
            return $this->legacyMode();
        }

        $fila = $this->activeRow($methodId);
        if ($fila === null
            || !PaymentMethods::opensInKhipuWeb($methodId)
            || ($fila['mode'] ?? null) !== self::MODE_EMBEDDED
        ) {
            return self::MODE_REDIRECT;
        }

        return $this->paymentMethods->hasMethod($methodId) ? self::MODE_EMBEDDED : self::MODE_REDIRECT;
    }

    /**
     * Medio con que se restringe el cobro en Khipu (mandatory_payment_method).
     *
     * Va un solo medio: la API no acepta combinaciones. Con él, Khipu Web abre
     * directo los bancos (simplificada) o el QR (LigoPay, NAVE), y la página de
     * Khipu en redirección muestra solo ese medio.
     *
     * - Sin medio elegido (botón único, pedidos de 2.7.x) o medio que ya no
     *   está activo: sin restricción.
     * - Transferencia manual (siempre en redirección): sin restricción. Con el
     *   medio obligatorio, Khipu deja sin medios para pagar un cobro de 500 PEN
     *   o menos (visto con la cuenta de Perú); sin él se paga desde transfer_url.
     *   En soles ese medio solo se ofrece sobre 500 (PaymentMethods::limitOf):
     *   bajo eso Khipu abre LigoPay aunque se pida la transferencia manual.
     * - Fila en "Embebido" que cayó a redirección porque la cuenta perdió el
     *   medio (o no se pudo consultar): sin restricción, como en 2.7.0.
     * - Cualquier otro caso, embebido o redirección: el medio elegido.
     */
    public function mandatoryPaymentMethod(?string $methodId, string $mode): ?string
    {
        $fila = $this->activeRow($methodId);
        if ($fila === null || PaymentMethods::isRegularTransfer($methodId)) {
            return null;
        }

        if ($mode !== self::MODE_EMBEDDED
            && PaymentMethods::opensInKhipuWeb($methodId)
            && ($fila['mode'] ?? null) === self::MODE_EMBEDDED
        ) {
            return null;
        }

        return $methodId;
    }

    /**
     * Botón único sin tabla: respeta el switch "Pago embebido" que la tienda
     * tenía en 2.7.x (sigue guardado aunque el campo ya no se vea en el admin).
     * No hay medio elegido, así que el cobro va sin medio obligatorio y el modal
     * se abre solo si la cuenta tiene transferencia simplificada, como en 2.7.x.
     */
    private function legacyMode(): string
    {
        if ((string) $this->getConfigData('embedded_payment') !== '1') {
            return self::MODE_REDIRECT;
        }

        return $this->paymentMethods->hasSimplifiedTransfer() ? self::MODE_EMBEDDED : self::MODE_REDIRECT;
    }

    private function activeRow(?string $methodId): ?array
    {
        if ($methodId === null || $methodId === '') {
            return null;
        }

        return $this->methodsTable->findActive($methodId);
    }

    /**
     * Decimales según la moneda. Khipu devuelve los montos con 4 decimales fijos,
     * pero el monto que se le manda debe respetar los de la moneda.
     */
    public function getDecimalPlaces($currencyCode)
    {
        if (in_array($currencyCode, ['CLP', 'COP'], true)) {
            return 0;
        }
        if ($currencyCode === 'CLF') {
            return 4;
        }
        return 2;
    }

    /**
     * Reversa el monto del credit memo contra Khipu.
     *
     * Si lanza LocalizedException, Magento aborta la transacción completa del
     * credit memo: no se crea el asiento, no cambia el estado del pedido, no se
     * muta nada. Ese rollback es justamente lo que queremos ante una reversa
     * fallida — y también es la razón de que el error crudo vaya al log y no a una
     * nota del pedido: la nota se perdería con el rollback.
     *
     * Contrapartida: ese mismo rollback NO puede deshacer lo que ya pasó en
     * Khipu. Khipu no participa de la transacción de BD, y las tres operaciones
     * que Magento hace después de nuestro refund() (guardar el credit memo,
     * guardar el pedido, commit) pueden fallar. Si fallan, el rollback se lleva
     * el credit memo, la nota y la fila de sales_payment_transaction — los
     * cuatro únicos lugares donde quedaba constancia de la reversa. Por eso, en
     * cuanto Khipu responde éxito, se escribe una línea en var/log/khipu.log:
     * Monolog escribe a disco, fuera de la transacción de BD, así que sobrevive
     * al rollback. No hace la operación atómica — es imposible — pero garantiza
     * que nunca se reversen $X sin que quede registro de que se reversaron $X.
     */
    public function refund(\Magento\Payment\Model\InfoInterface $payment, $amount)
    {
        $order = $payment->getOrder();
        $creditmemo = $payment->getCreditmemo();

        $khipuPaymentId = $payment->getAdditionalInformation('khipu_payment_id')
            ?: $payment->getLastTransId();

        if (!$khipuPaymentId) {
            throw new \Magento\Framework\Exception\LocalizedException(
                __('Este pedido no tiene un pago de Khipu asociado, así que no se puede '
                . 'reversar desde Magento. Los pedidos pagados antes de esta versión del '
                . 'plugin no registraron ese dato.')
            );
        }

        if ($creditmemo === null) {
            throw new \Magento\Framework\Exception\LocalizedException(
                __('No se pudo determinar el monto a reversar.')
            );
        }

        // Magento pasa $amount en moneda BASE, pero el pago se creó en Khipu con la
        // moneda del pedido. Si difieren, el monto base reversaría de más o de menos.
        $currency = $order->getOrderCurrencyCode();
        $montoStr = number_format(
            (float) $creditmemo->getGrandTotal(),
            $this->getDecimalPlaces($currency),
            '.',
            ''
        );

        try {
            $resultado = $this->refundService->refund($khipuPaymentId, 'partial', $montoStr);
        } catch (RefundException $e) {
            $this->khipuLogger->error('Reversa Khipu falló', [
                'payment_id' => $khipuPaymentId,
                'order' => $order->getIncrementId(),
                'amount' => $montoStr,
                'currency' => $currency,
                'http_code' => $e->getHttpCode(),
                'raw_body' => $e->getRawBody(),
            ]);

            throw new \Magento\Framework\Exception\LocalizedException(
                __($this->errorTranslator->toAdminMessage($e))
            );
        }

        // PRIMERO el log, ANTES de tocar nada de Magento: ver el docblock. Este
        // registro es lo único que sobrevive a un rollback posterior.
        $this->khipuLogger->info('Reversa Khipu aceptada por Khipu', [
            'payment_id' => $khipuPaymentId,
            'refund_id' => $resultado->id,
            'order' => $order->getIncrementId(),
            'amount' => $montoStr,
            'currency' => $currency,
            'remaining' => $resultado->remaining,
        ]);

        $this->verificarRespuesta($resultado, $khipuPaymentId, $montoStr, $order->getIncrementId(), $currency);

        // La reversa de Khipu queda como la transacción de refund de Magento: su
        // txn_id es el UUID de la reversa. Como la API no permite consultar
        // reversas después, esta fila es el registro permanente.
        $payment->setTransactionId($resultado->id);
        $payment->setTransactionAdditionalInfo('khipu_refund', (array) $resultado);

        $order->addCommentToStatusHistory(
            $this->noticeBuilder->orderNote($resultado, $currency)
        );

        // La plata ya se movió: si no se puede consultar el saldo, no se hace fallar
        // la reversa ni se revierte el credit memo. Se asume el aviso verde.
        $saldo = null;
        $urlRecarga = null;
        try {
            $billetera = $this->refundService->getWalletBalance();
            $saldo = isset($billetera->balance) ? (float) $billetera->balance : null;
            $urlRecarga = $billetera->add_funds_url ?? null;
        } catch (RefundException $e) {
            $this->khipuLogger->warning('No se pudo consultar el saldo de la billetera', [
                'error' => $e->getMessage(),
            ]);
        }

        $aviso = $this->noticeBuilder->successMessage($resultado, $saldo);

        if ($aviso['tipo'] === 'warning') {
            // addWarningMessage() escapa el HTML del mensaje (el renderer por
            // defecto de Magento es EscapeRenderer, sin allowed tags), así que un
            // <a href> saldría como texto literal y rompería justo el camino
            // amarillo. La URL va en texto plano, y como argumento de la Phrase
            // para que un '%' en el querystring no se interprete como placeholder.
            if ($urlRecarga) {
                $this->messageManager->addWarningMessage(
                    __('%1 Recárgala en: %2', $aviso['texto'], (string) $urlRecarga)
                );
            } else {
                $this->messageManager->addWarningMessage(__($aviso['texto']));
            }
        } else {
            $this->messageManager->addSuccessMessage(__($aviso['texto']));
        }

        return $this;
    }

    /**
     * Contrasta lo que Khipu dice haber hecho contra lo que se le pidió.
     *
     * Un 200 bien formado todavía puede corresponder a otro pago, o reversar un
     * monto distinto del solicitado. Magento crea el credit memo por el monto
     * completo sin mirar la respuesta, así que el pedido quedaría diciendo que
     * devolvió más de lo que devolvió. Ante un desajuste se lanza: el rollback
     * deja el pedido sin credit memo, que es la conducta correcta para un estado
     * que no se entiende. La plata que se haya movido ya quedó en el log.
     *
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    private function verificarRespuesta(
        \stdClass $resultado,
        string $khipuPaymentId,
        string $montoStr,
        $incrementId,
        string $currency
    ) {
        $desajuste = null;

        if ((string) $resultado->payment_id !== (string) $khipuPaymentId) {
            $desajuste = sprintf(
                'la respuesta corresponde al pago %s y se pidió reversar el pago %s',
                (string) $resultado->payment_id,
                $khipuPaymentId
            );
        } elseif (abs((float) $resultado->refunded_amount - (float) $montoStr) > self::TOLERANCIA_MONTO) {
            $desajuste = sprintf(
                'se pidió reversar %s %s y Khipu informa %s',
                $montoStr,
                $currency,
                (string) $resultado->refunded_amount
            );
        }

        if ($desajuste === null) {
            return;
        }

        $this->khipuLogger->error('La respuesta de reversa de Khipu no calza con lo solicitado', [
            'payment_id' => $khipuPaymentId,
            'refund_id' => $resultado->id,
            'order' => $incrementId,
            'amount' => $montoStr,
            'currency' => $currency,
            'respuesta' => (array) $resultado,
            'desajuste' => $desajuste,
        ]);

        throw new \Magento\Framework\Exception\LocalizedException(
            __(
                'Khipu respondió algo distinto de lo que se le pidió (%1). No se creó el '
                . 'credit memo. Revisa var/log/khipu.log y el estado del pago en Khipu '
                . 'antes de reintentar.',
                $desajuste
            )
        );
    }
}
