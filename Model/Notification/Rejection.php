<?php
declare(strict_types=1);

namespace Khipu\Payment\Model\Notification;

/**
 * La notificación de pago se entendió y no se acepta (no calza con el pedido), o
 * todavía no se puede decidir (código 503: Khipu reintenta). Cualquier otra
 * excepción al procesarla es un error inesperado de la tienda.
 */
class Rejection extends \Exception
{
}
