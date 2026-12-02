<?php
declare(strict_types=1);

namespace Khipu\Payment\Model\Ui;

use Khipu\Payment\Model\Config\MethodsTable;
use Khipu\Payment\Model\PaymentMethods;
use Magento\Checkout\Model\ConfigProviderInterface;

/**
 * Expone al checkout los medios de pago de Khipu activos, en
 * window.checkoutConfig.payment.khipu: `methods` (id y título de cada uno, más
 * su rango de monto si lo tiene) y `configured` (hay tabla conectada).
 *
 * El rango (`limit`: currency, min, min_inclusive, max, max_inclusive; hoy
 * LigoPay y la transferencia normal en soles, ver PaymentMethods::limitOf) lo
 * aplica el navegador para ocultar la fila cuando el total queda fuera: en el
 * checkout el total cambia sin recargar la página. `configured` le permite distinguir "no queda
 * ningún medio para este monto" de "no hay tabla" (botón único de 2.7.x).
 *
 * En el checkout cada botón se ve como "Khipu - {medio}"; en la tabla del admin
 * el comercio edita solo el nombre del medio.
 */
class ConfigProvider implements ConfigProviderInterface
{
    private const PREFIJO = 'Khipu';

    public function __construct(
        private readonly MethodsTable $methodsTable
    ) {
    }

    public function getConfig(): array
    {
        $medios = array_map(
            fn(array $fila) => $this->medio($fila),
            $this->methodsTable->activeMethods()
        );

        return ['payment' => ['khipu' => [
            'methods' => $medios,
            'configured' => $this->methodsTable->isConfigured(),
        ]]];
    }

    private function medio(array $fila): array
    {
        $id = (string)$fila['id'];
        $medio = [
            'id' => $id,
            'title' => $this->conPrefijo((string)($fila['title'] ?? $id)),
        ];

        $rango = PaymentMethods::limitOf($id);
        if ($rango !== null) {
            $medio['limit'] = $rango;
        }

        return $medio;
    }

    private function conPrefijo(string $medio): string
    {
        if (stripos($medio, self::PREFIJO) === 0) {
            return $medio;
        }

        return self::PREFIJO . ' - ' . $medio;
    }
}
