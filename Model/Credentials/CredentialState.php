<?php
declare(strict_types=1);

namespace Khipu\Payment\Model\Credentials;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\FlagManager;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Notification\NotifierInterface;
use Psr\Log\LoggerInterface;

/**
 * Estado de las credenciales de Khipu en la tienda.
 *
 * - API Key rechazada: cuando la API de Khipu dice que la API Key no sirve, Khipu
 *   deja de ofrecerse en el checkout y se avisa en el admin (mensaje de sistema,
 *   campana y un correo). La marca vale solo para las credenciales con las que
 *   se hizo la llamada (huella de Merchant_ID + API Key): si cambian, deja de
 *   contar. Un cron la vuelve a probar cada 5 minutos durante la primera hora y
 *   después cada hora; se borra al guardar la configuración con una API Key
 *   aceptada o cuando la API vuelve a aceptar la API Key.
 * - Primer rechazo anotado: un rechazo no deja la marca en el momento, tampoco
 *   al guardar la configuración. Queda anotado, Khipu se sigue ofreciendo y la marca queda con otro
 *   rechazo al menos un minuto después (del cron o de la siguiente llamada a
 *   la API). Si la API acepta la API Key, lo anotado se borra; también caduca
 *   solo y deja de contar si cambian las credenciales. Quien guarda la
 *   configuración ve un aviso de que la API Key fue rechazada y puede corregir.
 * - Secret desactualizado: cuando varias notificaciones de pago seguidas llegan
 *   con una firma que no calza con el Secret, se avisa en el admin. Khipu sigue
 *   disponible.
 *
 * El ajuste «Enabled» del comercio no se toca: al corregir la credencial, Khipu
 * vuelve tal como estaba. El estado vive en la tabla `flag` (FlagManager), fuera
 * de la configuración y de su caché.
 */
class CredentialState
{
    /**
     * Marca de API Key rechazada: [
     *   'ts' => int (primer rechazo), 'last_ts' => int, 'code' => int,
     *   'endpoint' => string, 'fp' => string (huella), 'next_check' => int,
     *   'notified' => string (huella ya avisada por campana y correo)].
     */
    public const API_KEY_FLAG = 'khipu_api_key_rejected';

    /** Primer rechazo, todavía sin marca: ['ts' => int, 'code' => int, 'endpoint' => string, 'fp' => string]. */
    public const PENDING_FLAG = 'khipu_api_key_pending';

    /** Tiempo mínimo entre el primer rechazo y el que deja la marca, y vigencia del primero. */
    public const PENDING_MIN_INTERVAL = 60;
    public const PENDING_TTL = 900;

    /** Firmas seguidas que no calzan: ['count' => int, 'ts' => int]. */
    public const SIGNATURE_FLAG = 'khipu_signature_mismatch';

    public const SIGNATURE_THRESHOLD = 3;
    public const SIGNATURE_MIN_INTERVAL = 60;
    public const SIGNATURE_WARNING_TTL = 604800; // 7 días

    /** Una API Key marcada se prueba cada RECHECK_FIRST_INTERVAL durante RECHECK_FAST_WINDOW y después cada RECHECK_INTERVAL. */
    public const RECHECK_FIRST_INTERVAL = 300;
    public const RECHECK_INTERVAL = 3600;
    public const RECHECK_FAST_WINDOW = 3600;

    private const LOCK = 'khipu_api_key_rejected';
    private const LOCK_TIMEOUT = 5;

    private const MERCHANT_ID_PATH = 'payment/simplified/merchant_id';
    private const API_KEY_PATH = 'payment/simplified/api_key';

    public function __construct(
        private readonly FlagManager $flagManager,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly NotifierInterface $notifier,
        private readonly LockManagerInterface $lockManager,
        private readonly RejectionMailer $mailer,
        private readonly LoggerInterface $khipuLogger
    ) {
    }

    /**
     * ¿Dice esta respuesta que la API Key no sirve? 401 (sin cuerpo o con JSON) o
     * 403 sin cuerpo o exactamente «Forbidden» (sin distinguir mayúsculas). Otro
     * 403 con cuerpo no cuenta. Una key vigente nunca recibe 403.
     */
    public static function isRejection(int $code, ?string $body): bool
    {
        $body = trim((string) $body);
        if ($code === 403) {
            return $body === '' || strcasecmp($body, 'Forbidden') === 0;
        }
        if ($code === 401) {
            return $body === '' || $body[0] === '{' || $body[0] === '[';
        }

        return false;
    }

    /** Huella de un par de credenciales; no guarda la API Key. */
    public static function fingerprint(string $merchantId, string $apiKey): string
    {
        return substr(hash('sha256', trim($merchantId) . '|' . $apiKey), 0, 16);
    }

    /** Huella de las credenciales configuradas ahora (scope default). */
    public function currentFingerprint(): string
    {
        return self::fingerprint(
            (string) $this->scopeConfig->getValue(self::MERCHANT_ID_PATH),
            (string) $this->scopeConfig->getValue(self::API_KEY_PATH)
        );
    }

    /** ¿Es esta la API Key configurada? (una llamada con otra key no marca ni borra nada) */
    public function isConfiguredKey(string $apiKey): bool
    {
        return hash_equals(
            $this->currentFingerprint(),
            self::fingerprint((string) $this->scopeConfig->getValue(self::MERCHANT_ID_PATH), $apiKey)
        );
    }

    /** La marca vigente para las credenciales configuradas; una de otras credenciales se borra. */
    public function apiKeyRejection(): ?array
    {
        $marca = $this->flagManager->getFlagData(self::API_KEY_FLAG);
        if (!is_array($marca)) {
            return null;
        }
        if (empty($marca['fp']) || !hash_equals((string) $marca['fp'], $this->currentFingerprint())) {
            $this->clearApiKeyRejection();
            return null;
        }

        return $marca;
    }

    public function isApiKeyRejected(): bool
    {
        return $this->apiKeyRejection() !== null;
    }

    /**
     * ¿Es la marca vigente de estas credenciales? Una tienda que cobra con
     * otra API Key (configurada en su sitio web) no queda marcada por el
     * rechazo de la API Key del alcance por defecto.
     */
    public function isApiKeyRejectedFor(string $merchantId, string $apiKey): bool
    {
        $marca = $this->apiKeyRejection();

        return $marca !== null && hash_equals((string) $marca['fp'], self::fingerprint($merchantId, $apiKey));
    }

    /**
     * El primer rechazo vigente de las credenciales configuradas, todavía sin
     * marca. Uno de otras credenciales o caducado se borra.
     */
    public function pendingRejection(): ?array
    {
        $anotado = $this->flagManager->getFlagData(self::PENDING_FLAG);
        if (!is_array($anotado)) {
            return null;
        }
        $edad = $this->now() - (int) ($anotado['ts'] ?? 0);
        if (empty($anotado['fp'])
            || !hash_equals((string) $anotado['fp'], $this->currentFingerprint())
            || $edad < 0
            || $edad > self::PENDING_TTL
        ) {
            $this->clearPendingRejection();
            return null;
        }

        return $anotado;
    }

    /** La API aceptó la API Key, o lo anotado ya no vale: se borra. */
    public function clearPendingRejection(): void
    {
        if ($this->flagManager->getFlagData(self::PENDING_FLAG) !== null) {
            $this->flagManager->deleteFlag(self::PENDING_FLAG);
        }
    }

    /**
     * Anota un rechazo de la API Key hecho con estas credenciales. El primero no deja la marca: queda anotado y Khipu se sigue
     * ofreciendo. La marca queda con un rechazo que llega al menos
     * PENDING_MIN_INTERVAL después del primero, o si ya estaba marcada.
     *
     * @return bool true si la API Key quedó marcada como rechazada
     */
    public function noteRejection(int $code, string $endpoint, string $fp): bool
    {
        if (!hash_equals($this->currentFingerprint(), $fp)) {
            return false;
        }
        if ($this->isApiKeyRejected()) {
            $this->markApiKeyRejected($code, $endpoint, $fp);
            return true;
        }

        $anotado = $this->pendingRejection();
        if ($anotado === null) {
            $this->flagManager->saveFlag(self::PENDING_FLAG, [
                'ts' => $this->now(),
                'code' => $code,
                'endpoint' => $endpoint,
                'fp' => $fp,
            ]);
            $this->khipuLogger->warning(sprintf(
                'Khipu: la API respondió HTTP %d en %s; Khipu se sigue ofreciendo y la API Key se vuelve a consultar en unos minutos.',
                $code,
                $endpoint
            ));

            return false;
        }
        if ($this->now() - (int) $anotado['ts'] < self::PENDING_MIN_INTERVAL) {
            return false;
        }
        $this->markApiKeyRejected($code, $endpoint, $fp);

        return $this->isApiKeyRejected();
    }

    /** Segundos hasta la próxima prueba de una API Key marcada desde $since. */
    public function recheckDelay(int $since): int
    {
        return $since > 0 && ($this->now() - $since) < self::RECHECK_FAST_WINDOW
            ? self::RECHECK_FIRST_INTERVAL
            : self::RECHECK_INTERVAL;
    }

    /**
     * Marca la API Key de estas credenciales como rechazada. La primera vez para
     * una huella avisa en la campana y por correo, y agenda la primera prueba a
     * los 5 minutos; las siguientes solo actualizan la fecha y el código.
     */
    public function markApiKeyRejected(int $code, string $endpoint, string $fp): void
    {
        // Una respuesta que llega tarde, de credenciales que ya se cambiaron, no marca nada.
        if (!hash_equals($this->currentFingerprint(), $fp)) {
            return;
        }

        $conCandado = $this->lockManager->lock(self::LOCK, self::LOCK_TIMEOUT);
        try {
            $ahora = $this->now();
            $previa = $this->flagManager->getFlagData(self::API_KEY_FLAG);
            $misma = is_array($previa) && ($previa['fp'] ?? '') === $fp;
            $yaAvisada = $misma && ($previa['notified'] ?? '') === $fp;
            // Sin candado no se avisa: otro request puede estar avisando ahora.
            $avisar = !$yaAvisada && $conCandado;

            $this->flagManager->saveFlag(self::API_KEY_FLAG, [
                'ts' => $misma && !empty($previa['ts']) ? (int) $previa['ts'] : $ahora,
                'last_ts' => $ahora,
                'code' => $code,
                'endpoint' => $endpoint,
                'fp' => $fp,
                'next_check' => $misma && !empty($previa['next_check'])
                    ? (int) $previa['next_check']
                    : $ahora + self::RECHECK_FIRST_INTERVAL,
                'notified' => $avisar || $yaAvisada ? $fp : '',
            ]);
            // Con la marca, el primer rechazo anotado ya no hace falta.
            $this->clearPendingRejection();
        } finally {
            if ($conCandado) {
                $this->lockManager->unlock(self::LOCK);
            }
        }

        $this->khipuLogger->error(sprintf(
            'Khipu: la API respondió HTTP %d en %s; Khipu deja de ofrecerse hasta que la API acepte la API Key.',
            $code,
            $endpoint
        ));

        if ($avisar) {
            $this->avisarRechazo($code);
        }
    }

    /**
     * ¿Toca volver a consultar la API Key? Con la marca, cuando llega la hora
     * agendada. Con un primer rechazo anotado, pasado el tiempo mínimo.
     */
    public function isRecheckDue(): bool
    {
        $marca = $this->apiKeyRejection();
        if ($marca !== null) {
            return $this->now() >= (int) ($marca['next_check'] ?? 0);
        }
        $anotado = $this->pendingRejection();

        return $anotado !== null && $this->now() - (int) $anotado['ts'] >= self::PENDING_MIN_INTERVAL;
    }

    /** La prueba no la aceptó (o no se pudo hacer): se agenda la próxima. */
    public function scheduleNextRecheck(int $segundos = self::RECHECK_INTERVAL): void
    {
        $marca = $this->flagManager->getFlagData(self::API_KEY_FLAG);
        if (!is_array($marca)) {
            return;
        }
        $marca['next_check'] = $this->now() + $segundos;
        $this->flagManager->saveFlag(self::API_KEY_FLAG, $marca);
    }

    public function clearApiKeyRejection(): void
    {
        if ($this->flagManager->getFlagData(self::API_KEY_FLAG) === null) {
            return;
        }
        $this->flagManager->deleteFlag(self::API_KEY_FLAG);
        $this->khipuLogger->info('Khipu: la marca de API Key rechazada se borró; Khipu vuelve a ofrecerse.');
    }

    /**
     * ¿Tiene la cabecera la forma de una firma de Khipu? `t` en milisegundos, no
     * del futuro (más de 5 minutos) ni de hace más de 7 días (Khipu reintenta),
     * y `s` un HMAC-SHA256 en base64. Lo que no tiene esa forma no cuenta.
     */
    public function isWellFormedSignature(string $t, string $s): bool
    {
        if (!preg_match('/^\d{13}$/', $t) || !preg_match('#^[A-Za-z0-9+/]{43}=$#', $s)) {
            return false;
        }
        $segundos = (int) substr($t, 0, 10);
        $ahora = $this->now();

        return $segundos <= $ahora + 300 && $segundos >= $ahora - self::SIGNATURE_WARNING_TTL;
    }

    /** Una notificación bien formada no calzó con el Secret. Cuenta como mucho una por minuto. */
    public function recordSignatureMismatch(): void
    {
        $valor = $this->flagManager->getFlagData(self::SIGNATURE_FLAG);
        $cuenta = is_array($valor) ? (int) ($valor['count'] ?? 0) : 0;
        $ts = is_array($valor) ? (int) ($valor['ts'] ?? 0) : 0;
        $ahora = $this->now();
        if ($ts > 0 && ($ahora - $ts) < self::SIGNATURE_MIN_INTERVAL) {
            return;
        }
        // Pasados 7 días sin firmas que no calcen, se empieza a contar de nuevo.
        if ($ts > 0 && ($ahora - $ts) > self::SIGNATURE_WARNING_TTL) {
            $cuenta = 0;
        }
        $this->flagManager->saveFlag(self::SIGNATURE_FLAG, ['count' => $cuenta + 1, 'ts' => $ahora]);
        $this->khipuLogger->warning(sprintf(
            'Khipu: la firma de la notificación de pago no calza con el Secret configurado (%d seguidas).',
            $cuenta + 1
        ));
    }

    /** Una notificación llegó con la firma correcta, o se conectó con credenciales nuevas. */
    public function recordSignatureMatch(): void
    {
        if ($this->flagManager->getFlagData(self::SIGNATURE_FLAG) !== null) {
            $this->flagManager->deleteFlag(self::SIGNATURE_FLAG);
        }
    }

    /** ['count', 'ts'] si hay que avisar, o null. */
    public function signatureWarning(): ?array
    {
        $valor = $this->flagManager->getFlagData(self::SIGNATURE_FLAG);
        if (!is_array($valor) || (int) ($valor['count'] ?? 0) < self::SIGNATURE_THRESHOLD) {
            return null;
        }
        if (empty($valor['ts']) || ($this->now() - (int) $valor['ts']) > self::SIGNATURE_WARNING_TTL) {
            return null;
        }

        return $valor;
    }

    /** Campana y correo; un fallo solo queda en el log. */
    private function avisarRechazo(int $code): void
    {
        try {
            $this->notifier->addCritical(
                (string) __('Khipu está deshabilitado en tu checkout'),
                (string) __(
                    'La API de Khipu rechaza la API Key configurada (HTTP %1), así que Khipu dejó de ofrecerse '
                    . 'en las tiendas que usan esta API Key. Revisa la API Key en '
                    . 'Stores › Configuration › Sales › Payment Methods › Khipu y guarda la configuración: '
                    . 'Khipu vuelve a aparecer cuando la API la acepte.',
                    $code
                )
            );
        } catch (\Throwable $e) {
            $this->khipuLogger->warning('Khipu: no se pudo dejar el aviso de API Key rechazada en la campana', [
                'error' => $e->getMessage(),
            ]);
        }

        $this->mailer->send($code);
    }

    /** Hora actual (aparte para las pruebas). */
    protected function now(): int
    {
        return time();
    }
}
