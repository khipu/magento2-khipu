<?php
declare(strict_types=1);

namespace Khipu\Payment\Model\System\Message;

use Khipu\Payment\Model\Credentials\CredentialState;
use Magento\Framework\Escaper;
use Magento\Framework\Notification\MessageInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Framework\UrlInterface;

/**
 * Mensaje de sistema del admin mientras la API de Khipu rechace la API Key
 * configurada. No se puede descartar: desaparece cuando la API la acepta.
 */
class ApiKeyRejected implements MessageInterface
{
    private ?array $marca = null;
    private bool $leida = false;

    public function __construct(
        private readonly CredentialState $credentials,
        private readonly UrlInterface $urlBuilder,
        private readonly Escaper $escaper,
        private readonly TimezoneInterface $timezone
    ) {
    }

    public function getIdentity()
    {
        return 'khipu_api_key_rejected';
    }

    public function isDisplayed()
    {
        return $this->marca() !== null;
    }

    public function getText()
    {
        $marca = $this->marca() ?? [];
        $desde = $this->timezone->formatDateTime(
            (new \DateTime('@' . (int) ($marca['ts'] ?? time()))),
            \IntlDateFormatter::MEDIUM,
            \IntlDateFormatter::SHORT
        );
        $texto = __(
            'Khipu está deshabilitado en tu checkout: desde el %1 la API de Khipu rechaza la API Key '
            . 'configurada (HTTP %2). Revisa la API Key y guarda la configuración: Khipu vuelve a aparecer '
            . 'cuando la API la acepte.',
            $desde,
            (int) ($marca['code'] ?? 0)
        );

        return $this->escaper->escapeHtml((string) $texto) . ' <a href="'
            . $this->escaper->escapeUrl($this->urlBuilder->getUrl('adminhtml/system_config/edit', ['section' => 'payment']))
            . '">' . $this->escaper->escapeHtml((string) __('Ir a la configuración de Khipu')) . '</a>';
    }

    public function getSeverity()
    {
        return self::SEVERITY_CRITICAL;
    }

    private function marca(): ?array
    {
        if (!$this->leida) {
            $this->marca = $this->credentials->apiKeyRejection();
            $this->leida = true;
        }

        return $this->marca;
    }
}
