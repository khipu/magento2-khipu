<?php
declare(strict_types=1);

namespace Khipu\Payment\Model\Config;

use Khipu\Payment\Model\Credentials\CredentialState;
use Khipu\Payment\Model\Refund\RefundException;
use Khipu\Payment\Model\Refund\Service;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Psr\Log\LoggerInterface;

/**
 * Conexión con la cuenta de Khipu: consulta los medios de pago de la cuenta con
 * las credenciales guardadas y, si Khipu responde bien, guarda la tabla
 * fusionada con lo que el comercio ya tenía.
 *
 * Corre al guardar la configuración (ver Observer\SyncMethodsOnConfigSave). Las
 * credenciales ya están guardadas cuando se llama: aquí no se guardan ni se
 * deshacen, responda lo que responda Khipu. Si Khipu rechaza la API Key o no
 * responde, la tabla guardada queda como estaba.
 *
 * También arma la tabla que muestra el panel (preview()): la guardada fusionada
 * con la lista de medios de la cuenta, que se consulta a Khipu cada vez que se
 * abre el panel. Así un medio que Khipu habilita después aparece enseguida,
 * apagado y marcado como nuevo, sin que el comercio haga nada; se guarda cuando
 * el comercio guarda. La última lista buena queda en caché: se usa si Khipu no
 * responde y al guardar, que no vuelve a consultar.
 */
class Connector
{
    /** Khipu aceptó las credenciales y la tabla quedó al día. */
    public const ACCEPTED = 'accepted';
    /** Khipu rechazó la API Key. */
    public const REJECTED = 'rejected';
    /** Khipu rechazó la API Key, pero todavía no está marcada: se vuelve a comprobar. */
    public const REJECTED_PENDING = 'rejected_pending';
    /** Khipu no respondió o respondió con otro error. */
    public const UNAVAILABLE = 'unavailable';
    /** Falta alguna de las tres credenciales. */
    public const INCOMPLETE = 'incomplete';
    /** No hay ninguna credencial: Khipu no está configurado. */
    public const NOT_CONFIGURED = 'not_configured';

    private const TIMEOUT = 10;
    // Al abrir el panel se espera menos: la página no puede quedar colgada de Khipu.
    private const TIMEOUT_PREVIEW = 5;
    private const CACHE_PREFIX = 'khipu_account_methods_';
    private const CACHE_TAG = 'khipu_account_methods';
    // La caché no evita consultas: guarda la última lista buena de la cuenta.
    private const CACHE_KEEP = 2592000;
    private const EMBEDDED_PATH = 'payment/simplified/embedded_payment';
    private const API_KEY_PATH = 'payment/simplified/api_key';
    private const MERCHANT_ID_PATH = 'payment/simplified/merchant_id';
    private const SECRET_PATH = 'payment/simplified/merchant_secret';

    /** La última consulta del panel a Khipu falló (ver previewFailed()). */
    private bool $consultaFallida = false;

    public function __construct(
        private readonly Service $service,
        private readonly MethodsTable $methodsTable,
        private readonly MethodsTableMerger $merger,
        private readonly TypeListInterface $cacheTypeList,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly LoggerInterface $khipuLogger,
        private readonly CredentialState $credentials,
        private readonly CacheInterface $cache
    ) {
    }

    /**
     * La tabla para mostrar y editar en el panel: la guardada fusionada con la
     * lista de medios de la cuenta. No guarda nada. Sin lista (sin credenciales,
     * o Khipu no responde y no hay un resultado bueno anterior) es la guardada.
     * Nunca lanza.
     *
     * @param bool $consultar false: solo la última lista buena en caché; no se
     *                        llama a Khipu (ver accountMethods())
     */
    public function preview(bool $consultar = true): ?array
    {
        $guardada = $this->methodsTable->get();
        try {
            $lista = $this->accountMethods($consultar);
            if ($lista === null) {
                return $guardada;
            }

            return $this->fusionar($guardada, $lista['methods'], $this->merchantId(), $lista['fetched_at']);
        } catch (\Throwable $e) {
            $this->khipuLogger->warning(
                'Khipu: no se pudo armar la tabla de medios con la lista de la cuenta',
                ['exception' => get_class($e), 'error' => $e->getMessage()]
            );

            return $guardada;
        }
    }

    /**
     * La última llamada a preview() o accountMethods() quiso consultar a Khipu
     * y no pudo, o Khipu respondió sin ningún medio que ofrecer: lo que entregó
     * es la última lista buena, o nada. El panel lo avisa.
     */
    public function previewFailed(): bool
    {
        return $this->consultaFallida;
    }

    /**
     * La API Key guardada está marcada como rechazada: el panel muestra ese
     * aviso en vez del de «no se pudo consultar».
     */
    public function apiKeyRejected(): bool
    {
        return $this->credentials->isApiKeyRejected();
    }

    /** Hay un rechazo de la API Key guardada anotado, todavía sin marca. */
    public function apiKeyRejectionPending(): bool
    {
        return !$this->credentials->isApiKeyRejected() && $this->credentials->pendingRejection() !== null;
    }

    /**
     * Lista de medios de la cuenta configurada. Se consulta a Khipu en cada
     * llamada; si Khipu falla se entrega la última lista buena de esas mismas
     * credenciales. Con la API Key marcada como rechazada también se consulta:
     * si Khipu ya la acepta, la marca se borra. Null sin credenciales o sin lista.
     *
     * Con $consultar en false nunca se llama a Khipu: se entrega la última
     * lista buena en caché. Lo usa el guardado de la tabla, que corre con las
     * credenciales de antes de guardar y solo necesita la lista que el panel
     * acaba de mostrar.
     *
     * @return array{methods: array, fetched_at: string}|null
     */
    public function accountMethods(bool $consultar = true): ?array
    {
        $this->consultaFallida = false;
        $apiKey = $this->apiKey();
        $merchantId = $this->merchantId();
        if ($apiKey === '' || $merchantId === '') {
            return null;
        }

        $clave = self::cacheKey($merchantId, $apiKey);
        // Con la API Key marcada como rechazada también se consulta: si Khipu
        // ya la acepta, la marca se borra aquí aunque el cron no esté corriendo.
        if (!$consultar) {
            return $this->ultimaBuena($clave);
        }

        try {
            $deKhipu = $this->service->getPaymentMethods($merchantId, self::TIMEOUT_PREVIEW, $apiKey);
            if (self::sinMediosQueOfrecer($deKhipu)) {
                throw new \UnexpectedValueException('Khipu respondió sin medios de pago');
            }

            return $this->guardarLista($clave, $deKhipu);
        } catch (\Throwable $e) {
            $this->consultaFallida = true;
            $this->khipuLogger->warning(
                'Khipu: no se pudo consultar los medios de pago de la cuenta',
                [
                    'merchant_id' => $merchantId,
                    'http_code' => $e instanceof RefundException ? $e->getHttpCode() : 0,
                    'error' => $e->getMessage(),
                ]
            );

            return $this->ultimaBuena($clave);
        }
    }

    /**
     * @return string una de las constantes de resultado
     */
    public function sync(): string
    {
        $apiKey = $this->apiKey();
        $merchantId = $this->merchantId();
        $secret = trim((string) $this->scopeConfig->getValue(self::SECRET_PATH));

        if ($apiKey === '' && $merchantId === '' && $secret === '') {
            return self::NOT_CONFIGURED;
        }
        if ($apiKey === '' || $merchantId === '' || $secret === '') {
            return self::INCOMPLETE;
        }

        $clave = self::cacheKey($merchantId, $apiKey);
        try {
            // El comercio acaba de guardar y espera la respuesta de ahora.
            // La API Key es la configurada, así que un rechazo pasa por la
            // confirmación de Service (segunda consulta) y queda anotado, igual
            // que fuera del panel: la marca la deja otro rechazo más adelante.
            $deKhipu = $this->service->getPaymentMethods($merchantId, self::TIMEOUT, $apiKey);
            if (self::sinMediosQueOfrecer($deKhipu)) {
                // Una respuesta sin medios no reemplaza la tabla ni la última lista buena.
                throw new RefundException('Khipu respondió sin medios de pago', 0);
            }
            $lista = $this->guardarLista($clave, $deKhipu);
        } catch (RefundException $e) {
            $this->khipuLogger->warning(
                'Khipu: no se pudo consultar los medios de pago al guardar la configuración',
                ['merchant_id' => $merchantId, 'http_code' => $e->getHttpCode(), 'error' => $e->getMessage()]
            );

            // Solo cuenta como rechazo el que Service confirmó: una respuesta de
            // rechazo suelta puede ser pasajera. Confirmado, queda anotado; con la
            // marca ya puesta (un rechazo anterior) Khipu ya no se ofrece.
            if (!CredentialState::isRejection($e->getHttpCode(), $e->getRawBody())) {
                return self::UNAVAILABLE;
            }
            if ($this->credentials->isApiKeyRejected()) {
                return self::REJECTED;
            }

            return $this->credentials->pendingRejection() !== null ? self::REJECTED_PENDING : self::UNAVAILABLE;
        }

        $this->methodsTable->save(
            $this->fusionar($this->methodsTable->get(), $lista['methods'], $merchantId, $lista['fetched_at'])
        );
        $this->cacheTypeList->cleanType('config');

        // Khipu aceptó la API Key: se borra el aviso de API Key rechazada.
        $this->credentials->clearApiKeyRejection();

        return self::ACCEPTED;
    }

    private function fusionar(?array $guardada, array $deKhipu, string $merchantId, string $fetchedAt): array
    {
        // Modo inicial de la fila de la simplificada: con el campo embebido ya
        // retirado del admin, solo un '0' guardado antes significa que el comercio
        // tenía el embebido apagado. Las filas nuevas de QR parten embebidas siempre
        // (ver MethodsTableMerger::merge).
        $embebido = $this->scopeConfig->getValue(self::EMBEDDED_PATH);
        $modoInicial = $embebido !== null && (string)$embebido === '0' ? 'redirect' : 'embedded';

        return $this->merger->merge($guardada, $deKhipu, $merchantId, $fetchedAt, $modoInicial);
    }

    private function apiKey(): string
    {
        return trim((string) $this->scopeConfig->getValue(self::API_KEY_PATH));
    }

    private function merchantId(): string
    {
        return trim((string) $this->scopeConfig->getValue(self::MERCHANT_ID_PATH));
    }

    /** La caché de una cuenta no se le sirve a otra: la clave lleva la huella de las credenciales. */
    private static function cacheKey(string $merchantId, string $apiKey): string
    {
        return self::CACHE_PREFIX . CredentialState::fingerprint($merchantId, $apiKey);
    }

    /**
     * Una respuesta sin ningún medio que el plugin ofrezca (vacía, o solo con
     * los que se ignoran) se trata como una consulta fallida: dejaría la tabla
     * sin filas y Khipu fuera del checkout.
     */
    private static function sinMediosQueOfrecer(array $deKhipu): bool
    {
        foreach ($deKhipu as $medio) {
            $id = is_array($medio) ? (string) ($medio['id'] ?? '') : '';
            if ($id !== '' && !in_array($id, MethodsTableMerger::IGNORED_METHODS, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{methods: array, fetched_at: string}|null
     */
    private function ultimaBuena(string $clave): ?array
    {
        try {
            $raw = $this->cache->load($clave);
        } catch (\Throwable $e) {
            return null;
        }
        $entrada = is_string($raw) ? json_decode($raw, true) : null;
        $lista = is_array($entrada) ? ($entrada['last_good'] ?? null) : null;

        return is_array($lista) && is_array($lista['methods'] ?? null) && is_string($lista['fetched_at'] ?? null)
            ? $lista
            : null;
    }

    /**
     * Un fallo de la caché no cambia el resultado: solo falta la lista de respaldo.
     *
     * @return array{methods: array, fetched_at: string}
     */
    private function guardarLista(string $clave, array $deKhipu): array
    {
        $lista = ['methods' => $deKhipu, 'fetched_at' => gmdate(\DATE_ATOM, $this->now())];
        try {
            $this->cache->save((string) json_encode(['last_good' => $lista]), $clave, [self::CACHE_TAG], self::CACHE_KEEP);
        } catch (\Throwable $e) {
            $this->khipuLogger->warning(
                'Khipu: no se pudo guardar en caché la lista de medios de pago',
                ['exception' => get_class($e), 'error' => $e->getMessage()]
            );
        }

        return $lista;
    }

    protected function now(): int
    {
        return time();
    }
}
