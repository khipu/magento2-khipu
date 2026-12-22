<?php
declare(strict_types=1);

namespace Khipu\Payment\Model\Credentials;

use Magento\Framework\App\Area;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Translate\Inline\StateInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Correo al comercio cuando la API de Khipu rechaza la API Key (uno por huella de
 * credenciales; ver CredentialState). Va al contacto general de la tienda
 * (Stores › Configuration › General › Store Email Addresses › General Contact)
 * y lo envía esa misma identidad. Sin datos sensibles: ni la API Key ni el
 * Merchant_ID, solo el código HTTP y qué hacer. Un fallo solo queda en el log.
 */
class RejectionMailer
{
    public const TEMPLATE = 'khipu_api_key_rejected';
    private const IDENTITY = 'general';
    private const EMAIL_PATH = 'trans_email/ident_general/email';
    private const NAME_PATH = 'trans_email/ident_general/name';

    public function __construct(
        private readonly TransportBuilder $transportBuilder,
        private readonly StateInterface $inlineTranslation,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly StoreManagerInterface $storeManager,
        private readonly LoggerInterface $khipuLogger
    ) {
    }

    public function send(int $code): void
    {
        $to = trim((string) $this->scopeConfig->getValue(self::EMAIL_PATH));
        if ($to === '') {
            $this->khipuLogger->warning('Khipu: no hay correo de contacto general; no se envió el aviso de API Key rechazada.');
            return;
        }

        $this->inlineTranslation->suspend();
        try {
            $store = $this->storeManager->getDefaultStoreView() ?? $this->storeManager->getStore();
            $this->transportBuilder
                ->setTemplateIdentifier(self::TEMPLATE)
                ->setTemplateOptions(['area' => Area::AREA_FRONTEND, 'store' => (int) $store->getId()])
                ->setTemplateVars(['code' => $code, 'store_name' => (string) $store->getFrontendName()])
                ->setFromByScope(self::IDENTITY, (int) $store->getId())
                ->addTo($to, (string) $this->scopeConfig->getValue(self::NAME_PATH))
                ->getTransport()
                ->sendMessage();
            $this->khipuLogger->info('Khipu: se envió el correo de API Key rechazada al contacto general de la tienda.');
        } catch (\Throwable $e) {
            $this->khipuLogger->warning('Khipu: no se pudo enviar el correo de API Key rechazada', [
                'error' => $e->getMessage(),
            ]);
        } finally {
            $this->inlineTranslation->resume();
        }
    }
}
