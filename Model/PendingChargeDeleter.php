<?php
declare(strict_types=1);

namespace Khipu\Payment\Model;

use Khipu\Payment\Model\Refund\RefundException;
use Khipu\Payment\Model\Refund\Service as RefundService;
use Magento\Sales\Model\Order;
use Psr\Log\LoggerInterface;

/**
 * Borra en Khipu el cobro pendiente de un pedido. Lo usan el regreso sin pagar
 * (FailurePlugin, que decide con esto si cancela) y la cancelación desde el
 * panel o la API (Observer\DeleteChargeOnCancel, que nunca impide cancelar).
 *
 * Primero consulta el cobro, porque la respuesta del borrado no alcanza para
 * decidir: Khipu responde 400 tanto si el cobro ya está pagado como si es de
 * otra cuenta. Mismo criterio que el conector de VTEX (abandonPayment).
 *
 * - Sin cobro de Khipu (otro medio, o sin id guardado): NO_CHARGE.
 * - El cobro ya está borrado o venció: GONE, sin pedir el borrado (Khipu
 *   responde 400 al borrar un cobro ya borrado).
 * - Esta cuenta no lo reconoce (p. ej. se cambiaron las credenciales de la
 *   tienda): NOT_OURS. No se puede borrar ni pagarse a esta cuenta; se suelta
 *   la referencia con una nota en el pedido.
 * - Pagado o en verificación: PAID. No se borra; el webhook resuelve.
 * - Pendiente: se borra. DELETED solo si Khipu respondió 2xx; si no, DELETE_FAILED.
 * - No se pudo saber (403, 404, 429, 5xx, sin respuesta): UNKNOWN, no se toca
 *   nada. Un 404 no dice nada del cobro: Khipu responde 400 para uno
 *   inexistente y 200 "deleted" para uno borrado.
 *
 * Qué significa cada error de la consulta lo decide
 * RefundService::classifyPaymentError(), igual que al reutilizar un cobro.
 */
class PendingChargeDeleter
{
    public const NO_CHARGE = 'no_charge';
    public const DELETED = 'deleted';
    public const GONE = 'gone';
    public const NOT_OURS = 'not_ours';
    public const PAID = 'paid';
    public const UNKNOWN = 'unknown';
    public const DELETE_FAILED = 'delete_failed';

    /**
     * Marca en el pedido (no se guarda en la base) de que el cobro ya se
     * resolvió antes de cancelar, para que el observer de cancelación no lo
     * consulte otra vez.
     */
    public const RESOLVED_FLAG = 'khipu_charge_resolved';

    private RefundService $refundService;
    private LoggerInterface $khipuLogger;

    public function __construct(RefundService $refundService, LoggerInterface $khipuLogger)
    {
        $this->refundService = $refundService;
        $this->khipuLogger = $khipuLogger;
    }

    /** El pedido se puede cancelar sin dejar un cobro que el comprador aún pueda pagar. */
    public static function allowsCancel(string $resultado): bool
    {
        return in_array($resultado, [self::NO_CHARGE, self::DELETED, self::GONE, self::NOT_OURS], true);
    }

    public function delete(Order $order): string
    {
        $payment = $order->getPayment();
        if (!$payment || $payment->getMethod() !== 'simplified') {
            return self::NO_CHARGE;
        }

        $khipuPaymentId = (string) $payment->getAdditionalInformation('khipu_payment_id');
        if ($khipuPaymentId === '') {
            return self::NO_CHARGE;
        }

        return $this->deleteCharge($order, $khipuPaymentId, true);
    }

    /**
     * Misma regla, para un cobro dado. Con $esElGuardado = false (el cobro
     * guardado que quedó atrás cuando el pedido se pagó con un cobro anterior),
     * un cobro que la cuenta no reconoce solo se anota en el log: no se suelta
     * la referencia del pedido ni se deja nota.
     */
    public function deleteCharge(Order $order, string $khipuPaymentId, bool $esElGuardado = false): string
    {
        $payment = $order->getPayment();

        try {
            $cobro = $this->refundService->getPayment($khipuPaymentId);
        } catch (\Throwable $e) {
            $httpCode = $e instanceof RefundException ? $e->getHttpCode() : 0;
            $caso = $e instanceof RefundException
                ? RefundService::classifyPaymentError($httpCode)
                : RefundService::PAYMENT_UNKNOWN;

            if ($caso === RefundService::PAYMENT_NOT_OURS && !$esElGuardado) {
                $this->khipuLogger->warning('Esta cuenta de Khipu no reconoce el cobro; no se borra', [
                    'order' => $order->getIncrementId(),
                    'payment_id' => $khipuPaymentId,
                    'http_code' => $httpCode,
                ]);

                return self::NOT_OURS;
            }
            if ($caso === RefundService::PAYMENT_NOT_OURS) {
                $this->khipuLogger->warning('Esta cuenta de Khipu no reconoce el cobro guardado; la orden se cancela sin borrarlo', [
                    'order' => $order->getIncrementId(),
                    'payment_id' => $khipuPaymentId,
                    'http_code' => $httpCode,
                    'error' => $e->getMessage(),
                ]);
                $payment->unsAdditionalInformation('khipu_payment_id');
                $order->addCommentToStatusHistory(__(
                    'Khipu: la cuenta de Khipu configurada no reconoce el cobro %1 guardado en este pedido '
                    . '(HTTP %2): es de otra cuenta o ya no existe. No se tocó en Khipu; el pedido se cancela sin borrarlo.',
                    $khipuPaymentId,
                    $httpCode
                ));

                return self::NOT_OURS;
            }

            $this->khipuLogger->error('No se pudo consultar el cobro en Khipu; no se borra', [
                'order' => $order->getIncrementId(),
                'payment_id' => $khipuPaymentId,
                'http_code' => $httpCode,
                'error' => $e->getMessage(),
            ]);

            return self::UNKNOWN;
        }

        $estado = (string) ($cobro->status ?? '');
        if (in_array($estado, ['verifying', 'done'], true)) {
            $this->khipuLogger->info('El cobro ya está pagado o en verificación; no se borra', [
                'order' => $order->getIncrementId(),
                'payment_id' => $khipuPaymentId,
                'status' => $estado,
            ]);

            return self::PAID;
        }
        if (in_array($estado, ['deleted', 'expired'], true) || $this->vencido($cobro->expires_date ?? null)) {
            return self::GONE;
        }

        // Pendiente (o un estado que no conocemos): Khipu solo borra cobros
        // pendientes, así que el resultado del borrado decide.
        try {
            $this->refundService->deletePayment($khipuPaymentId);
            return self::DELETED;
        } catch (\Throwable $e) {
            $httpCode = $e instanceof RefundException ? $e->getHttpCode() : 0;

            // Cualquier error (no solo RefundException, y también un 404) cuenta
            // como no borrado: nunca se da por borrado sin un 2xx.
            $this->khipuLogger->error('No se pudo borrar el cobro en Khipu', [
                'order' => $order->getIncrementId(),
                'payment_id' => $khipuPaymentId,
                'http_code' => $httpCode,
                'error' => $e->getMessage(),
            ]);

            return self::DELETE_FAILED;
        }
    }

    private function vencido($expiresDate): bool
    {
        if (!is_string($expiresDate) || $expiresDate === '') {
            return false;
        }

        try {
            return new \DateTimeImmutable($expiresDate) <= new \DateTimeImmutable('now');
        } catch (\Exception $e) {
            return false;
        }
    }
}
