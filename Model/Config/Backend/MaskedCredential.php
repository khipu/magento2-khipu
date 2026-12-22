<?php
declare(strict_types=1);

namespace Khipu\Payment\Model\Config\Backend;

use Khipu\Payment\Model\Config\CredentialChanges;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;

/**
 * API Key y Secret de Khipu: el panel los muestra enmascarados (campo
 * "obscure", que pinta "******" en vez del valor). Este backend evita que
 * "******" reemplace la credencial guardada.
 *
 * - Solo asteriscos: el comercio no tocó el campo; no se guarda nada y queda
 *   el valor que había.
 * - Asteriscos y después un valor (se pegó la credencial sin borrar los
 *   asteriscos): se guarda solo el valor.
 * - Un valor nuevo: reemplaza al guardado, sin espacios alrededor.
 * - Vacío: se guarda vacío, es decir, borra la credencial. Es lo que hace el
 *   campo cifrado estándar de Magento, y la única forma de quitarla desde el
 *   panel; con el campo enmascarado solo pasa si el comercio lo vacía a mano.
 *
 * Cuando el valor guardado cambia de verdad, lo anota en CredentialChanges: al
 * terminar de guardar, eso decide si hay que consultar los medios de pago de la
 * cuenta en Khipu.
 */
class MaskedCredential extends Value
{
    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        private readonly CredentialChanges $changes,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = []
    ) {
        parent::__construct($context, $registry, $config, $cacheTypeList, $resource, $resourceCollection, $data);
    }

    public static function esEnmascarado(string $valor): bool
    {
        return preg_match('/^\*+$/', $valor) === 1;
    }

    /**
     * El valor que el comercio quiso ingresar: sin espacios alrededor y sin los
     * asteriscos del campo enmascarado que hayan quedado delante. Un valor que
     * es solo asteriscos se devuelve igual (ver esEnmascarado).
     */
    public static function sinMascara(string $valor): string
    {
        $valor = trim($valor);
        if (self::esEnmascarado($valor)) {
            return $valor;
        }

        return ltrim($valor, '*');
    }

    public function beforeSave()
    {
        $valor = self::sinMascara((string) $this->getValue());
        if (self::esEnmascarado($valor)) {
            $this->_dataSaveAllowed = false;
        } else {
            $this->setValue($valor);
            if ($valor !== (string) $this->getOldValue()) {
                $this->changes->note((string) $this->getPath());
            }
        }

        return parent::beforeSave();
    }
}
