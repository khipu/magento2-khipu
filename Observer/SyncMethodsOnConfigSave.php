<?php
declare(strict_types=1);

namespace Khipu\Payment\Observer;

use Khipu\Payment\Model\Config\Connector;
use Khipu\Payment\Model\Config\CredentialChanges;
use Khipu\Payment\Model\Config\MethodsTable;
use Khipu\Payment\Model\Credentials\CredentialState;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Message\ManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Al guardar la configuración de medios de pago en el admin, trae los medios de
 * pago de la cuenta de Khipu y le dice al comercio cómo le fue.
 *
 * Consulta a Khipu cuando cambió una credencial (API Key, Merchant_ID o
 * Secret), cuando todavía no hay tabla de medios para la cuenta, cuando la
 * consulta anterior no terminó bien o cuando la API Key está marcada como
 * rechazada. Si nada de eso pasa, no hay llamada.
 *
 * Las credenciales ya quedaron guardadas antes de llegar aquí, y así se quedan
 * aunque Khipu las rechace o no responda. Nada de lo que pase aquí impide
 * guardar la configuración.
 *
 * Solo corre al guardar en el alcance por defecto, que es donde vive la tabla
 * de medios.
 */
class SyncMethodsOnConfigSave implements ObserverInterface
{
    private const MERCHANT_ID_PATH = 'payment/simplified/merchant_id';

    public function __construct(
        private readonly Connector $connector,
        private readonly CredentialChanges $changes,
        private readonly MethodsTable $methodsTable,
        private readonly CredentialState $credentials,
        private readonly ManagerInterface $messageManager,
        private readonly LoggerInterface $khipuLogger
    ) {
    }

    public function execute(Observer $observer): void
    {
        try {
            $this->sincronizar($observer);
        } catch (\Throwable $e) {
            // Solo clase y mensaje: nunca las credenciales.
            $this->khipuLogger->error(
                'Khipu: error inesperado al traer los medios de pago',
                ['exception' => get_class($e), 'error' => $e->getMessage()]
            );
            $this->messageManager->addWarningMessage((string) __(
                'Khipu: la configuración quedó guardada, pero no pudimos traer los medios de pago de tu cuenta. '
                . 'Revisa var/log/khipu.log y guarda de nuevo.'
            ));
        }
    }

    private function sincronizar(Observer $observer): void
    {
        $event = $observer->getEvent();
        if ((string) $event->getData('website') !== '' || (string) $event->getData('store') !== '') {
            return;
        }

        $cambio = $this->changes->any()
            || in_array(self::MERCHANT_ID_PATH, (array) $event->getData('changed_paths'), true);

        // El conteo de firmas que no calzan era del Secret anterior.
        if ($this->changes->secretChanged()) {
            $this->credentials->recordSignatureMatch();
        }

        if (!$cambio
            && !$this->changes->isPending()
            && $this->methodsTable->isConfigured()
            && !$this->credentials->isApiKeyRejected()
        ) {
            return;
        }

        $resultado = $this->connector->sync();
        $this->changes->setPending(in_array(
            $resultado,
            [Connector::REJECTED, Connector::REJECTED_PENDING, Connector::UNAVAILABLE],
            true
        ));

        switch ($resultado) {
            case Connector::ACCEPTED:
                $this->messageManager->addSuccessMessage((string) __(
                    'Khipu aceptó la API Key y el Merchant_ID; los medios de pago de tu cuenta están al día. '
                    . 'El Secret se comprueba con la primera notificación de pago.'
                ));
                break;
            case Connector::REJECTED:
                $this->messageManager->addErrorMessage((string) __(
                    'Khipu: las credenciales quedaron guardadas, pero la API de Khipu rechazó la API Key. '
                    . 'Revisa que sea una API Key vigente de tu cuenta de Khipu (no el Secret) y guarda de nuevo.'
                ));
                break;
            case Connector::REJECTED_PENDING:
                $this->messageManager->addErrorMessage((string) __(
                    'Khipu: las credenciales quedaron guardadas, pero la API de Khipu rechazó la API Key. '
                    . 'La volveremos a comprobar en unos minutos: si sigue rechazada, Khipu dejará de ofrecerse '
                    . 'en el checkout. Revisa que sea una API Key vigente de tu cuenta de Khipu (no el Secret) '
                    . 'y guarda de nuevo.'
                ));
                break;
            case Connector::UNAVAILABLE:
                $this->messageManager->addWarningMessage((string) __(
                    'Khipu: las credenciales quedaron guardadas, pero Khipu no respondió y no pudimos traer '
                    . 'los medios de pago. La tabla de medios queda como estaba. Guarda de nuevo en unos minutos.'
                ));
                break;
            case Connector::INCOMPLETE:
                if ($cambio) {
                    $this->messageManager->addWarningMessage((string) __(
                        'Khipu: ingresa la API Key, el Merchant_ID y el Secret para traer los medios de pago de tu cuenta.'
                    ));
                }
                break;
        }
    }
}
