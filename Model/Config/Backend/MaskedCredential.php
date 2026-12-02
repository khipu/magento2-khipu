<?php
declare(strict_types=1);

namespace Khipu\Payment\Model\Config\Backend;

use Magento\Framework\App\Config\Value;

/**
 * API Key y Secret de Khipu: el panel los muestra enmascarados (campo
 * "obscure", que pinta "******" en vez del valor) y se guardan en plano, como
 * siempre. Este backend evita que "******" reemplace la credencial guardada.
 *
 * - Solo asteriscos: el comercio no tocó el campo; no se guarda nada y queda
 *   el valor que había.
 * - Un valor nuevo: se guarda tal cual (sin cifrar; las lecturas no cambian).
 * - Vacío: se guarda vacío, es decir, borra la credencial. Es lo que hace el
 *   campo cifrado estándar de Magento, y la única forma de quitarla desde el
 *   panel; con el campo enmascarado solo pasa si el comercio lo vacía a mano.
 */
class MaskedCredential extends Value
{
    public static function esEnmascarado(string $valor): bool
    {
        return preg_match('/^\*+$/', $valor) === 1;
    }

    public function beforeSave()
    {
        if (self::esEnmascarado((string) $this->getValue())) {
            $this->_dataSaveAllowed = false;
        }

        return parent::beforeSave();
    }
}
