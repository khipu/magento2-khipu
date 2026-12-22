<?php
declare(strict_types=1);

namespace Khipu\Payment\Model\Refund;

use Khipu\Payment\Model\Credentials\CredentialState;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\HTTP\ClientInterface;

/**
 * Cliente HTTP de la API de Khipu v3.
 *
 * No conoce Sales ni pedidos: solo habla HTTP. Usa el cliente Curl de Magento,
 * que mantiene la verificación TLS activa — no deshabilitarla.
 *
 * Validación de respuestas: un 200 con JSON válido NO es prueba de que la
 * operación ocurrió. Un proxy, un WAF o un portal cautivo pueden responder
 * `200 {"message":"..."}`, y sin validar los campos ese cuerpo pasaría como
 * éxito — dejando el pedido marcado como reembolsado con cero pesos devueltos.
 * Por eso cada método público exige los campos que SU endpoint debe traer: la
 * forma de la respuesta es distinta por endpoint, así que la validación vive en
 * el llamador y no dentro de request().
 */
class Service
{
    private const BASE_URL = 'https://payment-api.khipu.com';
    private const TIMEOUT = 20;

    /** La creación del cobro históricamente usó 30 s; se conserva. */
    private const TIMEOUT_PAGO = 30;

    private const API_KEY_PATH = 'payment/simplified/api_key';
    private const MERCHANT_ID_PATH = 'payment/simplified/merchant_id';

    /** Timeout de la consulta que confirma un rechazo de la API Key. */
    private const TIMEOUT_CONFIRMACION = 10;

    /** Qué significa que Khipu no entregue un cobro guardado (ver classifyPaymentError). */
    public const PAYMENT_NOT_OURS = 'not_ours';
    public const PAYMENT_UNKNOWN = 'unknown';

    /**
     * Códigos HTTP que se leen como "este cobro no es de la cuenta configurada"
     * (p. ej. se cambiaron las credenciales de la tienda). Confirmado por Khipu
     * (anotado el 2026-12-01) para GET /v3/payments/{id}: un cobro de otro comercio responde
     * siempre 400, y un id que no existe también 400. El cuerpo no trae un código
     * que los separe, solo `field: id` y un `message`; el texto de `message` no
     * se usa para decidir. Para la tienda los dos casos son lo mismo: estas
     * credenciales no ven ese cobro, así que no puede cobrarse aquí.
     *
     * El 403 NO va aquí: según Khipu significa API key ausente, inválida o no
     * verificable, y eso pasa igual con un cobro que sí es nuestro y sigue
     * pagable; se trata como "no se sabe". Khipu no responde 401 en esta API.
     */
    public const NOT_OURS_HTTP_CODES = [400];

    private ClientInterface $http;
    private ScopeConfigInterface $scopeConfig;
    private CredentialState $credentials;

    public function __construct(ClientInterface $http, ScopeConfigInterface $scopeConfig, CredentialState $credentials)
    {
        $this->http = $http;
        $this->scopeConfig = $scopeConfig;
        $this->credentials = $credentials;
    }

    /**
     * Una llamada hecha fuera de este cliente (la creación del cobro) recibió un
     * 401 o 403: se confirma con una consulta de medios con la API Key
     * configurada y, si la API también la rechaza, el rechazo se anota (ver
     * CredentialState::noteRejection()). Devuelve true si la API Key quedó
     * marcada. Nunca lanza.
     */
    public function confirmApiKeyRejection(string $endpoint, int $code): bool
    {
        try {
            $apiKey = (string) $this->scopeConfig->getValue(self::API_KEY_PATH);
            $merchantId = trim((string) $this->scopeConfig->getValue(self::MERCHANT_ID_PATH));
            if ($apiKey === '' || $merchantId === '') {
                return false;
            }

            return $this->anotarSiSeConfirma($code, $endpoint, $apiKey, $merchantId, false);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * POST /v3/refunds
     *
     * @param string      $type   'partial' o 'full'
     * @param string|null $amount Requerido si $type === 'partial'; prohibido si 'full'.
     * @throws RefundException
     */
    public function refund(string $paymentId, string $type, ?string $amount = null): \stdClass
    {
        $data = ['type' => $type, 'payment_id' => $paymentId];
        if ($type === 'partial') {
            $data['amount'] = (string) $amount;
        }

        $respuesta = $this->request('POST', '/v3/refunds', $this->encodeBody($data));

        // `id` alimenta la fila de sales_payment_transaction (el registro
        // permanente); los tres montos alimentan la nota del pedido y la
        // heurística de saldo; `payment_id` permite contrastar contra lo pedido.
        $this->exigirCampos(
            $respuesta,
            ['id', 'payment_id', 'refunded_amount', 'total_refunded', 'remaining'],
            'POST /v3/refunds'
        );

        return $respuesta;
    }

    /**
     * GET /v3/refund-wallet/balance
     *
     * @throws RefundException
     */
    public function getWalletBalance(): \stdClass
    {
        $respuesta = $this->request('GET', '/v3/refund-wallet/balance');

        $this->exigirCampos($respuesta, ['balance'], 'GET /v3/refund-wallet/balance');

        return $respuesta;
    }

    /**
     * Qué hacer cuando la consulta de un cobro guardado (getPayment) falla. Se
     * decide solo por el código HTTP; el cuerpo de un error nunca se lee como
     * estado del cobro. Lo usan la reutilización del cobro (Simplified) y la
     * cancelación (FailurePlugin), para que las dos lean lo mismo.
     *
     * - PAYMENT_NOT_OURS (NOT_OURS_HTTP_CODES): estas credenciales no ven el
     *   cobro (es de otra cuenta, o el id no existe). No se toca en Khipu y se
     *   suelta la referencia guardada.
     * - PAYMENT_UNKNOWN (todo lo demás: 403 = API key rechazada, 404, 429, 5xx,
     *   sin respuesta, o un 200 que no trae un cobro): no se sabe si el cobro
     *   sigue vivo. No se crea otro ni se cancela nada.
     *
     * El 404 no dice nada del cobro: Khipu confirmó que un cobro inexistente
     * responde 400 y uno borrado responde 200 con status "deleted", así que un
     * 404 viene de otra parte (una ruta, un proxy).
     *
     * @param int[] $notOursCodes solo para mostrar en un test qué pasaría con otra lista; el código real no lo pasa
     */
    public static function classifyPaymentError(int $httpCode, array $notOursCodes = self::NOT_OURS_HTTP_CODES): string
    {
        return in_array($httpCode, $notOursCodes, true) ? self::PAYMENT_NOT_OURS : self::PAYMENT_UNKNOWN;
    }

    /**
     * GET /v3/payments/{id}
     *
     * Cualquier respuesta que no sea un 200 con un cobro se lanza con su código
     * HTTP (0 = sin respuesta); classifyPaymentError() dice qué significa.
     *
     * @throws RefundException
     */
    public function getPayment(string $paymentId): \stdClass
    {
        $respuesta = $this->request('GET', '/v3/payments/' . rawurlencode($paymentId));

        $this->exigirCampos($respuesta, ['payment_id', 'status'], 'GET /v3/payments/{id}');

        return $respuesta;
    }

    /**
     * DELETE /v3/payments/{id}
     *
     * Khipu solo borra cobros pendientes. Cualquier respuesta fuera de 2xx se
     * lanza con su código HTTP: el llamador solo da el cobro por borrado con un 2xx.
     * Khipu responde 400 si el cobro ya está pagado, ya estaba borrado, no
     * existe o es de otra cuenta.
     *
     * @throws RefundException
     */
    public function deletePayment(string $paymentId): void
    {
        $this->request('DELETE', '/v3/payments/' . rawurlencode($paymentId));
    }

    /**
     * GET /v3/merchants/{id}/paymentMethods
     *
     * @param string|null $apiKey    Si viene, reemplaza la API key de la configuración
     *                               (por ejemplo la que el admin aún no guarda).
     * @param bool        $inmediato true al guardar el panel: un rechazo confirmado
     *                               deja la marca en el momento.
     * @return list<array{id:string,name:string,logo_url:string}> medios en el orden de Khipu.
     * @throws RefundException
     */
    public function getPaymentMethods(
        string $merchantId,
        int $timeout,
        ?string $apiKey = null,
        bool $inmediato = false
    ): array {
        $respuesta = $this->request(
            'GET',
            '/v3/merchants/' . rawurlencode($merchantId) . '/paymentMethods',
            null,
            ['timeout' => $timeout, 'api_key' => $apiKey, 'immediate' => $inmediato]
        );

        $this->exigirCampos($respuesta, ['paymentMethods'], 'GET /v3/merchants/{id}/paymentMethods');

        $medios = [];
        foreach ((array) $respuesta->paymentMethods as $metodo) {
            if (isset($metodo->id)) {
                $medios[] = [
                    'id' => (string) $metodo->id,
                    'name' => (string) ($metodo->name ?? ''),
                    'logo_url' => (string) ($metodo->logo_url ?? ''),
                ];
            }
        }

        return $medios;
    }

    /**
     * @return string[] ids de los medios habilitados, por ejemplo SIMPLIFIED_TRANSFER.
     * @throws RefundException
     */
    public function getPaymentMethodIds(string $merchantId, int $timeout): array
    {
        return array_column($this->getPaymentMethods($merchantId, $timeout), 'id');
    }

    /**
     * `json_encode()` devuelve `false` (no `null`) cuando el arreglo trae bytes que
     * no son UTF-8 válido — por ejemplo un nombre de producto importado con
     * Latin-1 crudo, que termina en el `body` del cobro. `request()` declara
     * `?string $body` bajo `declare(strict_types=1)`, así que pasarle `false` sin
     * chequear lanza un `TypeError` fatal en vez de un error manejable.
     *
     * @throws RefundException
     */
    private function encodeBody(array $data): string
    {
        $body = json_encode($data);
        if ($body === false) {
            throw new RefundException(
                'No se pudo construir la solicitud a Khipu: los datos contienen texto con '
                . 'codificación inválida (' . json_last_error_msg() . ').',
                0
            );
        }

        return $body;
    }

    /**
     * @param array{api_key?:?string,user_agent?:?string,timeout?:int,immediate?:bool} $opciones
     * @throws RefundException
     */
    private function request(string $method, string $path, ?string $body = null, array $opciones = []): \stdClass
    {
        $apiKey = isset($opciones['api_key']) && $opciones['api_key'] !== ''
            ? (string) $opciones['api_key']
            : (string) $this->scopeConfig->getValue(self::API_KEY_PATH);

        $headers = [
            'Content-Type' => 'application/json',
            'x-api-key' => (string) $apiKey,
        ];
        if (!empty($opciones['user_agent'])) {
            $headers['User-Agent'] = (string) $opciones['user_agent'];
        }

        $this->http->setTimeout((int) ($opciones['timeout'] ?? self::TIMEOUT));
        $this->http->setHeaders($headers);

        try {
            if ($method === 'POST') {
                $this->http->post(self::BASE_URL . $path, $body);
            } elseif ($method === 'DELETE') {
                // El cliente de Magento no tiene delete(): se fuerza el método sobre
                // un GET. Las opciones persisten en la instancia, así que se limpian
                // en el finally para que la siguiente llamada no salga como DELETE.
                $this->http->setOption(CURLOPT_CUSTOMREQUEST, 'DELETE');
                $this->http->get(self::BASE_URL . $path);
            } else {
                $this->http->get(self::BASE_URL . $path);
            }
        } catch (\Exception $e) {
            // Sin respuesta HTTP: red, DNS o timeout.
            throw new RefundException($e->getMessage(), 0);
        } finally {
            if ($method === 'DELETE') {
                $this->http->setOptions([]);
            }
        }

        $status = (int) $this->http->getStatus();
        $raw = (string) $this->http->getBody();
        $decoded = json_decode($raw);

        $this->revisarCredenciales($status, $raw, (string) $apiKey, $method, $path, !empty($opciones['immediate']));

        // Khipu puede responder el DELETE con 204 o con 200 sin cuerpo: para ese
        // método cualquier 2xx es éxito y el cuerpo es opcional.
        if ($method === 'DELETE' && $status >= 200 && $status < 300) {
            return $decoded instanceof \stdClass ? $decoded : new \stdClass();
        }

        if ($status === 200) {
            if (!$decoded instanceof \stdClass) {
                throw new RefundException(
                    'Respuesta inválida de Khipu (cuerpo vacío o mal formado).',
                    $status,
                    $raw
                );
            }
            return $decoded;
        }

        throw new RefundException($this->messageFromBody($decoded, $status), $status, $raw);
    }

    /**
     * Si la respuesta rechaza la API Key configurada y una segunda consulta (de
     * medios) lo confirma, anota el rechazo o, al guardar el panel, deja la marca
     * (ver anotarSiSeConfirma()).
     * Si la API la acepta (2xx), borra una marca vigente. Una llamada con otra
     * API Key no marca ni borra nada.
     */
    private function revisarCredenciales(
        int $status,
        string $raw,
        string $apiKey,
        string $method,
        string $path,
        bool $inmediato = false
    ): void {
        try {
            $rechazo = CredentialState::isRejection($status, $raw);
            $aceptada = $status >= 200 && $status < 300;
            if ((!$rechazo && !$aceptada) || !$this->credentials->isConfiguredKey($apiKey)) {
                return;
            }
            if ($aceptada) {
                if ($this->credentials->apiKeyRejection() !== null) {
                    $this->credentials->clearApiKeyRejection();
                }
                // La API aceptó la API Key: un primer rechazo anotado deja de contar.
                $this->credentials->clearPendingRejection();
                return;
            }

            $merchantId = trim((string) $this->scopeConfig->getValue(self::MERCHANT_ID_PATH));
            $endpoint = $method . ' ' . self::rutaSinIds($path);
            // Con la marca ya puesta, un rechazo más solo la renueva.
            if ($this->credentials->apiKeyRejection() !== null) {
                $this->credentials->markApiKeyRejected(
                    $status,
                    $endpoint,
                    CredentialState::fingerprint($merchantId, $apiKey)
                );
                return;
            }
            if ($merchantId !== '') {
                $this->anotarSiSeConfirma($status, $endpoint, $apiKey, $merchantId, $inmediato);
            }
        } catch (\Throwable $e) {
            // El estado de las credenciales nunca cambia el resultado de la llamada.
        }
    }

    /**
     * Un rechazo suelto no cuenta: se confirma siempre con una consulta de
     * medios aparte, con las credenciales configuradas. Si esa consulta acepta
     * la API Key, lo anotado se borra; si no responde o falla por otra cosa, no
     * cambia nada. Si también la rechaza: al guardar el panel ($inmediato) la
     * marca queda en el momento; en el resto de los casos el rechazo se anota
     * y la marca queda con otro rechazo pasado un tiempo mínimo.
     *
     * @return bool true si la API Key quedó marcada como rechazada
     */
    private function anotarSiSeConfirma(int $code, string $endpoint, string $apiKey, string $merchantId, bool $inmediato): bool
    {
        $confirmacion = $this->consultaDeConfirmacion($apiKey, $merchantId);
        if ($confirmacion === false) {
            $this->credentials->clearPendingRejection();
        }
        if ($confirmacion !== true) {
            return false;
        }

        $fp = CredentialState::fingerprint($merchantId, $apiKey);
        if (!$inmediato) {
            return $this->credentials->noteRejection($code, $endpoint, $fp);
        }
        $this->credentials->markApiKeyRejected($code, $endpoint, $fp);

        return $this->credentials->isApiKeyRejected();
    }

    /**
     * Consulta de medios que solo mira qué dice la API de la API Key; no marca
     * nada. true: la rechaza. false: la acepta. null: no se sabe (sin
     * respuesta u otro error).
     */
    private function consultaDeConfirmacion(string $apiKey, string $merchantId): ?bool
    {
        $this->http->setTimeout(self::TIMEOUT_CONFIRMACION);
        $this->http->setHeaders(['Content-Type' => 'application/json', 'x-api-key' => $apiKey]);
        try {
            $this->http->get(self::BASE_URL . '/v3/merchants/' . rawurlencode($merchantId) . '/paymentMethods');
        } catch (\Exception $e) {
            return null;
        }
        $status = (int) $this->http->getStatus();
        if (CredentialState::isRejection($status, (string) $this->http->getBody())) {
            return true;
        }

        return $status >= 200 && $status < 300 ? false : null;
    }

    /** Ruta para el log y el aviso, sin el Merchant_ID ni el id del cobro. */
    private static function rutaSinIds(string $path): string
    {
        return (string) preg_replace('#^/v3/(merchants|payments)/[^/]+#', '/v3/$1/{id}', $path);
    }

    /**
     * Un 200 al que le falta un campo obligatorio NO es un éxito: es una
     * respuesta que no vino de Khipu, o que Khipu cambió sin avisar. En
     * cualquiera de los dos casos hay que fallar, no rellenar con ceros.
     *
     * @param string[] $campos
     * @throws RefundException
     */
    private function exigirCampos(\stdClass $respuesta, array $campos, string $endpoint): void
    {
        foreach ($campos as $campo) {
            $valor = $respuesta->$campo ?? null;

            if ($valor === null || (is_string($valor) && trim($valor) === '')) {
                throw new RefundException(
                    sprintf(
                        'Respuesta inválida de Khipu (%s): falta el campo obligatorio "%s".',
                        $endpoint,
                        $campo
                    ),
                    200,
                    (string) json_encode($respuesta)
                );
            }
        }
    }

    /**
     * El formato de error de Khipu es {status, message, errors:[{field, message}]}.
     * Los errores por campo son más específicos que el `message` general, así que
     * cuando existen se concatenan y se prefieren.
     */
    private function messageFromBody(?object $body, int $status): string
    {
        if ($body !== null && !empty($body->errors) && is_array($body->errors)) {
            $partes = [];
            foreach ($body->errors as $error) {
                $partes[] = $error->message ?? json_encode($error);
            }
            return implode(' ', $partes);
        }

        if ($body !== null && isset($body->message)) {
            return (string) $body->message;
        }

        return 'Error HTTP ' . $status;
    }
}
