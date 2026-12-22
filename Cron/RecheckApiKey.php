<?php
declare(strict_types=1);

namespace Khipu\Payment\Cron;

use Khipu\Payment\Model\Credentials\CredentialState;
use Khipu\Payment\Model\Refund\RefundException;
use Khipu\Payment\Model\Refund\Service;
use Magento\Framework\App\Config\ScopeConfigInterface;

/**
 * Vuelve a consultar la API Key con una consulta de medios, cuando está marcada
 * como rechazada o cuando hay un primer rechazo anotado. Corre cada 5 minutos,
 * pero solo consulta a Khipu cuando toca (CredentialState::isRecheckDue):
 *
 * - Con un primer rechazo anotado, pasado el tiempo mínimo: si la API vuelve a
 *   rechazarla queda la marca; si la acepta, lo anotado se borra.
 * - Con la marca: cada 5 minutos durante la primera hora y después cada hora.
 *   Si la API la acepta, la marca se borra y Khipu vuelve al checkout.
 */
class RecheckApiKey
{
    private const TIMEOUT = 10;

    public function __construct(
        private readonly CredentialState $credentials,
        private readonly Service $service,
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    public function execute(): void
    {
        if (!$this->credentials->isRecheckDue()) {
            return;
        }

        $merchantId = trim((string) $this->scopeConfig->getValue('payment/simplified/merchant_id'));
        $apiKey = (string) $this->scopeConfig->getValue('payment/simplified/api_key');
        if ($merchantId === '' || $apiKey === '') {
            // Sin credenciales no hay API Key que la API pueda rechazar.
            $this->credentials->clearApiKeyRejection();
            $this->credentials->clearPendingRejection();
            return;
        }

        try {
            // Una respuesta 2xx borra la marca y lo anotado (Service::request). Un
            // rechazo renueva la marca o, con un primer rechazo anotado, la deja.
            $this->service->getPaymentMethods($merchantId, self::TIMEOUT);
            $this->credentials->clearApiKeyRejection();
            $this->credentials->clearPendingRejection();
            return;
        } catch (RefundException $e) {
            $rechazo = CredentialState::isRejection($e->getHttpCode(), $e->getRawBody());
        }

        $marca = $this->credentials->apiKeyRejection();
        if ($marca === null) {
            // Sin marca: lo anotado se vuelve a consultar en la próxima corrida, hasta que caduque.
            return;
        }
        // Rechazo: cada 5 minutos la primera hora y después cada hora. Otro error
        // (Khipu no respondió, 5xx) no dice nada de la API Key: en 5 minutos.
        $this->credentials->scheduleNextRecheck(
            $rechazo
                ? $this->credentials->recheckDelay((int) ($marca['ts'] ?? 0))
                : CredentialState::RECHECK_FIRST_INTERVAL
        );
    }
}
