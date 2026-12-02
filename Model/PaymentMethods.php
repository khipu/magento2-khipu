<?php
declare(strict_types=1);

namespace Khipu\Payment\Model;

use Khipu\Payment\Model\Refund\RefundException;
use Khipu\Payment\Model\Refund\Service;
use Magento\Framework\App\Cache\Type\Config as ConfigCache;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Psr\Log\LoggerInterface;

/**
 * Reglas de los medios de pago de Khipu y consulta de los que tiene la cuenta.
 *
 * El pago embebido (Khipu Web, kws.js) cubre la transferencia simplificada y el
 * QR (LigoPay en Perú, NAVE en Argentina). La transferencia normal no está en
 * Khipu Web (confirmado por Khipu): siempre redirige. Khipu Web no revisa los
 * medios habilitados de la cuenta, así que antes de abrirlo se confirma aquí
 * que la cuenta todavía tiene el medio elegido.
 *
 * Nunca lanza: cualquier falla (HTTP, caché, errores inesperados) se registra
 * y devuelve false, y el checkout usa la redirección, que funciona con cualquier
 * cuenta. Llega a ejecutarse después de que el cobro y el pedido ya existen,
 * por eso ningún error puede escapar de aquí.
 */
class PaymentMethods
{
    public const SIMPLIFIED_TRANSFER = 'SIMPLIFIED_TRANSFER';
    public const LIGOPAY = 'LIGOPAY';
    public const NAVE = 'NAVE';

    /**
     * Medios que se pueden pagar dentro de Khipu Web (kws.js): solo sus filas
     * tienen el modo embebido. MethodsTableMerger guarda su propia copia de esta
     * lista para no tener dependencias.
     */
    public const KHIPU_WEB_METHODS = [self::SIMPLIFIED_TRANSFER, self::LIGOPAY, self::NAVE];

    /** Ids con que Khipu informa la transferencia normal. */
    public const REGULAR_TRANSFER_METHODS = ['REGULAR_TRANSFER', 'REGULAR'];

    /**
     * Rangos de monto en soles (PEN). Fuera de su rango el medio no se ofrece y
     * el pedido se rechaza (Simplified::validate). En otra moneda no aplican.
     *
     * - LigoPay: tope fijo que Ligo aplica a todos sus QR, no modificable
     *   (confirmado por Khipu). 500,00 PEN exactos sí se pueden pagar (probado
     *   en vivo).
     * - Transferencia normal: solo sobre el corte. Khipu segrega por monto en un
     *   servicio previo al pago («bill»): bajo el corte deja solo LigoPay, sobre
     *   él solo la transferencia manual, y con un único medio posible abre ese
     *   aunque el cobro pida otro (visto en vivo el 2026-12-01: se elegía la
     *   transferencia normal y Khipu abría LigoPay).
     *
     * Borde confirmado por Khipu: LigoPay hasta 500 inclusive (monto <= 500) y
     * transferencia normal solo con más de 500 (monto > 500).
     */
    public const LIGOPAY_MAX_PEN = ['amount' => 500, 'inclusive' => true];            // LigoPay ≤ 500
    public const REGULAR_TRANSFER_MIN_PEN = ['amount' => 500, 'inclusive' => false];  // manual > 500
    private const RANGE_CURRENCY = 'PEN';

    private const MERCHANT_ID_PATH = 'payment/simplified/merchant_id';
    private const CACHE_PREFIX = 'khipu_payment_methods_';
    // Corta a propósito: si el comercio cambia sus medios en Khipu, el checkout lo
    // refleja en a lo más 30 segundos. Sin caché cada pedido sumaría ~1 s de consulta.
    private const CACHE_TTL = 30;
    private const TIMEOUT = 5;

    private Service $service;
    private CacheInterface $cache;
    private ScopeConfigInterface $scopeConfig;
    private LoggerInterface $khipuLogger;

    public function __construct(
        Service $service,
        CacheInterface $cache,
        ScopeConfigInterface $scopeConfig,
        LoggerInterface $khipuLogger
    ) {
        $this->service = $service;
        $this->cache = $cache;
        $this->scopeConfig = $scopeConfig;
        $this->khipuLogger = $khipuLogger;
    }

    /** Si el medio se puede pagar dentro de Khipu Web (modo embebido). */
    public static function opensInKhipuWeb(?string $methodId): bool
    {
        return $methodId !== null && in_array($methodId, self::KHIPU_WEB_METHODS, true);
    }

    /**
     * Si el medio es la transferencia normal: no está en Khipu Web y se cobra
     * distinto (ver Simplified::mandatoryPaymentMethod).
     */
    public static function isRegularTransfer(?string $methodId): bool
    {
        return $methodId !== null && in_array($methodId, self::REGULAR_TRANSFER_METHODS, true);
    }

    /**
     * Rango de monto del medio, o null si no tiene (hoy LigoPay y la
     * transferencia normal, en soles). `min` o `max` en null: sin ese borde.
     *
     * @return array{currency:string,min:?int,min_inclusive:bool,max:?int,max_inclusive:bool}|null
     */
    public static function limitOf(?string $methodId): ?array
    {
        if ($methodId === self::LIGOPAY) {
            return [
                'currency' => self::RANGE_CURRENCY,
                'min' => null,
                'min_inclusive' => true,
                'max' => self::LIGOPAY_MAX_PEN['amount'],
                'max_inclusive' => self::LIGOPAY_MAX_PEN['inclusive'],
            ];
        }
        if (self::isRegularTransfer($methodId)) {
            return [
                'currency' => self::RANGE_CURRENCY,
                'min' => self::REGULAR_TRANSFER_MIN_PEN['amount'],
                'min_inclusive' => self::REGULAR_TRANSFER_MIN_PEN['inclusive'],
                'max' => null,
                'max_inclusive' => true,
            ];
        }

        return null;
    }

    /**
     * Si el total queda fuera del rango del medio en esa moneda. En otra moneda
     * no se inventa una conversión, y un total que no es un número no queda
     * fuera de nada: ante la duda el medio se ofrece.
     *
     * @param mixed $total
     */
    public static function outOfRange(?string $methodId, ?string $currency, $total): bool
    {
        $rango = self::limitOf($methodId);
        if ($rango === null || $currency !== $rango['currency'] || !is_numeric($total)) {
            return false;
        }

        // En céntimos, para que 500.00 no quede de un lado u otro por redondeo.
        $centimos = (int) round(((float) $total) * 100);
        if ($rango['min'] !== null) {
            $min = $rango['min'] * 100;
            if ($rango['min_inclusive'] ? $centimos < $min : $centimos <= $min) {
                return true;
            }
        }
        if ($rango['max'] !== null) {
            $max = $rango['max'] * 100;
            if ($rango['max_inclusive'] ? $centimos > $max : $centimos >= $max) {
                return true;
            }
        }

        return false;
    }

    public function hasSimplifiedTransfer(): bool
    {
        return $this->hasMethod(self::SIMPLIFIED_TRANSFER);
    }

    /**
     * Si la cuenta de cobro configurada todavía tiene ese medio.
     */
    public function hasMethod(string $methodId): bool
    {
        $merchantId = trim((string) $this->scopeConfig->getValue(self::MERCHANT_ID_PATH));
        if ($merchantId === '') {
            $this->khipuLogger->warning('Pago embebido activo sin Merchant_ID configurado; se usará la redirección');
            return false;
        }

        try {
            return in_array($methodId, $this->consultar($merchantId), true);
        } catch (\Throwable $e) {
            // Sin caché: el próximo pedido vuelve a intentar.
            $this->khipuLogger->warning('No se pudieron consultar los medios de pago de Khipu; se usará la redirección', [
                'merchant_id' => $merchantId,
                'http_code' => $e instanceof RefundException ? $e->getHttpCode() : 0,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Ids de los medios de la cuenta, de caché o consultando a Khipu. Puede
     * lanzar; quien la llama debe capturar.
     *
     * @return string[]
     * @throws \Throwable
     */
    private function consultar(string $merchantId): array
    {
        $clave = self::CACHE_PREFIX . $merchantId;

        $enCache = $this->cache->load($clave);
        if ($enCache !== false) {
            $ids = json_decode((string) $enCache, true);
            if (is_array($ids)) {
                return $ids;
            }
        }

        $ids = $this->service->getPaymentMethodIds($merchantId, self::TIMEOUT);

        // Con la etiqueta de configuración, "Flush Magento Cache" también la borra.
        $this->cache->save((string) json_encode($ids), $clave, [ConfigCache::CACHE_TAG], self::CACHE_TTL);

        return $ids;
    }
}
