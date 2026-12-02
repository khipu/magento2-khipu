<?php
declare(strict_types=1);

namespace Khipu\Payment\Block\Adminhtml\System\Config\Form\Element;

use Magento\Framework\Data\Form\Element\Obscure;

/**
 * Campo de la API Key y el Secret: el "obscure" de Magento (pinta "******",
 * nunca el valor) con autocomplete="new-password", para que el navegador no
 * ofrezca meter ahí la clave guardada del admin. Obscure no deja pasar el
 * atributo autocomplete, por eso esta clase.
 */
class MaskedCredential extends Obscure
{
    public function getHtmlAttributes()
    {
        return array_merge(parent::getHtmlAttributes(), ['autocomplete']);
    }

    public function getElementHtml()
    {
        $this->setData('autocomplete', 'new-password');

        return parent::getElementHtml();
    }
}
