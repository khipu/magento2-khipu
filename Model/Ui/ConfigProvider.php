<?php
declare(strict_types=1);

namespace Khipu\Payment\Model\Ui;

use Khipu\Payment\Model\Config\MethodsTable;
use Khipu\Payment\Model\PaymentMethods;
use Magento\Checkout\Model\ConfigProviderInterface;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\View\Asset\Repository as AssetRepository;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Expone al checkout los medios de pago de Khipu activos, en
 * window.checkoutConfig.payment.khipu: `methods` (id y título de cada uno, más
 * su rango de monto si lo tiene) y `configured` (hay tabla conectada).
 *
 * El rango (`limit`: currency, min, min_inclusive, max, max_inclusive; hoy
 * LigoPay y la transferencia manual en soles, ver PaymentMethods::limitOf) lo
 * aplica el navegador para ocultar la fila cuando el total queda fuera: en el
 * checkout el total cambia sin recargar la página. `configured` le permite distinguir "no queda
 * ningún medio para este monto" de "no hay tabla" (botón único de 2.7.x).
 *
 * En el checkout cada botón se ve como "Khipu - {medio}"; en la tabla del admin
 * el comercio edita solo el nombre del medio.
 *
 * `icon` es la URL del ícono del medio para el país de la tienda, que sale de
 * la moneda del carro (ver MethodIcon). Un medio sin ícono, o un ícono que no
 * se pudo resolver, va sin el campo: el checkout muestra solo el título.
 */
class ConfigProvider implements ConfigProviderInterface
{
    private const PREFIJO = 'Khipu';

    public function __construct(
        private readonly MethodsTable $methodsTable,
        private readonly AssetRepository $assetRepo,
        private readonly CheckoutSession $checkoutSession,
        private readonly StoreManagerInterface $storeManager,
        private readonly RequestInterface $request,
        private readonly LoggerInterface $khipuLogger
    ) {
    }

    public function getConfig(): array
    {
        $activos = $this->methodsTable->activeMethods();
        $moneda = $activos === [] ? null : $this->moneda();
        $medios = array_map(
            fn(array $fila) => $this->medio($fila, $moneda),
            $activos
        );

        return ['payment' => ['khipu' => [
            'methods' => $medios,
            'configured' => $this->methodsTable->isConfigured(),
        ]]];
    }

    private function medio(array $fila, ?string $moneda): array
    {
        $id = (string)$fila['id'];
        $medio = [
            'id' => $id,
            'title' => $this->conPrefijo((string)($fila['title'] ?? $id)),
        ];

        $icono = $this->icono($id, $moneda);
        if ($icono !== null) {
            $medio['icon'] = $icono;
        }

        $rango = PaymentMethods::limitOf($id);
        if ($rango !== null) {
            $medio['limit'] = $rango;
        }

        return $medio;
    }

    /**
     * Moneda del carro; si no hay carro, la moneda actual de la tienda. Null si
     * no se pudo saber (MethodIcon usa entonces los íconos de Chile).
     */
    private function moneda(): ?string
    {
        try {
            $moneda = (string) $this->checkoutSession->getQuote()->getQuoteCurrencyCode();
            if ($moneda !== '') {
                return $moneda;
            }
        } catch (\Throwable $e) {
            // Sin carro: se usa la moneda de la tienda.
        }

        try {
            $moneda = (string) $this->storeManager->getStore()->getCurrentCurrencyCode();
            return $moneda !== '' ? $moneda : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** URL del ícono, o null. Nunca lanza: sin ícono el checkout sigue funcionando. */
    private function icono(string $id, ?string $moneda): ?string
    {
        $asset = MethodIcon::assetIdFor($id, $moneda);
        if ($asset === null) {
            return null;
        }

        try {
            return $this->assetRepo->getUrlWithParams($asset, ['_secure' => $this->request->isSecure()]);
        } catch (\Throwable $e) {
            $this->khipuLogger->warning('No se pudo resolver el ícono del medio de pago', [
                'method' => $id,
                'asset' => $asset,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    private function conPrefijo(string $medio): string
    {
        if (stripos($medio, self::PREFIJO) === 0) {
            return $medio;
        }

        return self::PREFIJO . ' - ' . $medio;
    }
}
