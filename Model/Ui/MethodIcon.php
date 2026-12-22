<?php
declare(strict_types=1);

namespace Khipu\Payment\Model\Ui;

/**
 * Ícono de cada medio de pago en el checkout, según el país de la tienda.
 *
 * El país sale de la moneda del carro: CLP → Chile, PEN → Perú, ARS →
 * Argentina. Cualquier otra moneda usa los íconos de Chile (supuesto: no hay
 * íconos para otros países). LigoPay y NAVE existen en un solo país, así que
 * su ícono no depende de la moneda.
 *
 * Los archivos están en view/frontend/web/images/methods/: PNG de 320x96 que
 * el checkout muestra a 36 px de alto (28 px en pantallas angostas, ver
 * view/frontend/web/css/khipu-checkout.css). Lógica pura, sin dependencias,
 * para poder probarla sola.
 */
class MethodIcon
{
    public const MODULE = 'Khipu_Payment';
    public const DIR = 'images/methods';

    private const COUNTRY_BY_CURRENCY = ['CLP' => 'cl', 'PEN' => 'pe', 'ARS' => 'ar'];
    private const DEFAULT_COUNTRY = 'cl';

    /** Transferencia simplificada: ícono propio solo en Chile. */
    private const SIMPLIFIED_CL = 'khipu-tef-simplificada-cl.png';

    /** Transferencia simplificada en Perú y Argentina: el ícono anterior. */
    private const SIMPLIFIED_OTHER = 'khipu-transferencia-simplificada.png';

    /** Ids con que Khipu informa la transferencia manual (ver PaymentMethods::REGULAR_TRANSFER_METHODS). */
    private const REGULAR_TRANSFER_METHODS = ['REGULAR_TRANSFER', 'REGULAR'];

    /** Medios de un solo país: el mismo ícono con cualquier moneda. */
    private const FIXED = [
        'LIGOPAY' => 'khipu-qr-pe.png',
        'NAVE' => 'khipu-qr-ar.png',
    ];

    public static function countryFor(?string $currency): string
    {
        return self::COUNTRY_BY_CURRENCY[strtoupper(trim((string) $currency))] ?? self::DEFAULT_COUNTRY;
    }

    /** Nombre del archivo del ícono, o null si el medio no tiene. */
    public static function fileFor(string $methodId, ?string $currency): ?string
    {
        if (isset(self::FIXED[$methodId])) {
            return self::FIXED[$methodId];
        }

        $pais = self::countryFor($currency);
        if ($methodId === 'SIMPLIFIED_TRANSFER') {
            return $pais === 'cl' ? self::SIMPLIFIED_CL : self::SIMPLIFIED_OTHER;
        }
        if (in_array($methodId, self::REGULAR_TRANSFER_METHODS, true)) {
            return 'khipu-tef-manual-' . $pais . '.png';
        }

        return null;
    }

    /** Id del asset para el repositorio de Magento («Khipu_Payment::images/methods/…»), o null. */
    public static function assetIdFor(string $methodId, ?string $currency): ?string
    {
        $archivo = self::fileFor($methodId, $currency);

        return $archivo === null ? null : self::MODULE . '::' . self::DIR . '/' . $archivo;
    }
}
