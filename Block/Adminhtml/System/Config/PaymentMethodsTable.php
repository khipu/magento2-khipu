<?php
declare(strict_types=1);

namespace Khipu\Payment\Block\Adminhtml\System\Config;

use Khipu\Payment\Model\Config\Connector;
use Khipu\Payment\Model\Config\MethodsTable;
use Khipu\Payment\Model\Config\MethodsTableMerger;
use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;

/**
 * Tabla editable de medios de pago. Muestra la tabla guardada fusionada con la
 * lista de medios de la cuenta (con caché): un medio que Khipu habilitó después
 * aparece apagado y marcado como nuevo, y se guarda cuando el comercio guarda.
 */
class PaymentMethodsTable extends Field
{
    protected $_template = 'Khipu_Payment::system/config/payment-methods-table.phtml';

    public function __construct(
        Context $context,
        private readonly Connector $connector,
        private readonly MethodsTable $methodsTable,
        private readonly MethodsTableMerger $merger,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function render(AbstractElement $element)
    {
        $element->unsScope()->unsCanUseWebsiteValue()->unsCanUseDefaultValue();
        return parent::render($element);
    }

    protected function _getElementHtml(AbstractElement $element)
    {
        $this->setData('field_name', $element->getName());
        return $this->_toHtml();
    }

    public function getFieldName(): string
    {
        return (string)$this->getData('field_name');
    }

    /** Las filas que se muestran: la tabla guardada fusionada con la lista de la cuenta. */
    public function getTabla(): ?array
    {
        return $this->connector->preview();
    }

    /**
     * Khipu no respondió a la consulta de getTabla(): las filas vienen de lo
     * guardado o de la última respuesta buena. Se pregunta después de getTabla().
     */
    public function consultaFallida(): bool
    {
        return $this->connector->previewFailed();
    }

    /** La API Key guardada está marcada como rechazada (también si lo confirmó la consulta de getTabla()). */
    public function apiKeyRechazada(): bool
    {
        return $this->connector->apiKeyRejected();
    }

    /**
     * Khipu rechazó la API Key guardada, pero todavía no está marcada: se va a
     * volver a comprobar. Ese aviso reemplaza al de «no se pudo consultar».
     */
    public function rechazoAnotado(): bool
    {
        return $this->connector->apiKeyRejectionPending();
    }

    /** La tabla tal como está guardada: es la que usa el checkout. Los avisos se calculan con ella. */
    public function getTablaGuardada(): ?array
    {
        return $this->methodsTable->get();
    }

    /**
     * Las filas que se muestran todavía no están guardadas para esta cuenta: no
     * hay tabla guardada, o es de otro Merchant_ID, y lo que se ve es la tabla
     * armada con la lista de la cuenta de ahora. Hasta que el comercio guarde,
     * el checkout no las usa.
     */
    public function tablaSinGuardar(?array $mostrada, ?array $guardada): bool
    {
        return $mostrada !== null
            && !$this->merchantCambio($mostrada)
            && ($guardada === null || $this->merchantCambio($guardada));
    }

    public function getMerchantIdConfigurado(): string
    {
        return trim((string)$this->_scopeConfig->getValue('payment/simplified/merchant_id'));
    }

    public function merchantCambio(?array $tabla): bool
    {
        return $tabla !== null
            && trim((string)($tabla['merchant_id'] ?? '')) !== $this->getMerchantIdConfigurado();
    }

    /**
     * Si la fila puede ir en modo embebido: los medios de Khipu Web
     * (transferencia simplificada, LigoPay y NAVE). La transferencia manual
     * siempre redirige y no tiene switch.
     */
    public function admiteEmbebido(array $fila): bool
    {
        return MethodsTableMerger::admiteEmbebido((string)($fila['id'] ?? ''));
    }

    /** Nombre legible del medio (Khipu manda el id como name). */
    public function getNombreMedio(array $fila): string
    {
        return $this->merger->defaultTitle((string)($fila['id'] ?? ''), (string)($fila['name'] ?? ''));
    }

    /** Fecha de la última consulta en la hora local del admin. */
    public function getFetchedAtLocal(?array $tabla): string
    {
        $raw = (string)($tabla['fetched_at'] ?? '');
        if ($raw === '') {
            return '';
        }
        try {
            return $this->_localeDate->formatDateTime(
                new \DateTime($raw),
                \IntlDateFormatter::MEDIUM,
                \IntlDateFormatter::SHORT
            );
        } catch (\Exception $e) {
            return $raw;
        }
    }
}
