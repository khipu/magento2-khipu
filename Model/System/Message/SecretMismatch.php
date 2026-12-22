<?php
declare(strict_types=1);

namespace Khipu\Payment\Model\System\Message;

use Khipu\Payment\Model\Credentials\CredentialState;
use Magento\Framework\Escaper;
use Magento\Framework\Notification\MessageInterface;
use Magento\Framework\UrlInterface;

/**
 * Mensaje de sistema del admin cuando varias notificaciones de pago seguidas
 * llegan con una firma que no calza con el Secret configurado. Khipu sigue en el
 * checkout, pero los pedidos pagados pueden quedar pendientes.
 */
class SecretMismatch implements MessageInterface
{
    private ?array $aviso = null;
    private bool $leido = false;

    public function __construct(
        private readonly CredentialState $credentials,
        private readonly UrlInterface $urlBuilder,
        private readonly Escaper $escaper
    ) {
    }

    public function getIdentity()
    {
        return 'khipu_secret_mismatch';
    }

    public function isDisplayed()
    {
        return $this->aviso() !== null;
    }

    public function getText()
    {
        $texto = __(
            'Revisa el Secret de Khipu: las últimas %1 notificaciones de pago recibidas no calzan con el '
            . 'Secret configurado. Los pedidos pagados con Khipu pueden quedar pendientes. El Secret es el '
            . 'de tu cuenta de cobrador de Khipu (no la API Key): pégalo en la configuración de Khipu y guarda.',
            (int) (($this->aviso() ?? [])['count'] ?? 0)
        );

        return $this->escaper->escapeHtml((string) $texto) . ' <a href="'
            . $this->escaper->escapeUrl($this->urlBuilder->getUrl('adminhtml/system_config/edit', ['section' => 'payment']))
            . '">' . $this->escaper->escapeHtml((string) __('Ir a la configuración de Khipu')) . '</a>';
    }

    public function getSeverity()
    {
        return self::SEVERITY_MAJOR;
    }

    private function aviso(): ?array
    {
        if (!$this->leido) {
            $this->aviso = $this->credentials->signatureWarning();
            $this->leido = true;
        }

        return $this->aviso;
    }
}
