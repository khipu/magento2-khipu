<?php
declare(strict_types=1);

namespace Khipu\Payment\Model\Config;

/**
 * Lógica pura de la tabla de medios de pago: fusiona lo que informa Khipu con lo
 * que el comercio ya configuró y aplica las ediciones del formulario del admin.
 *
 * Las constantes replican PaymentMethods::SIMPLIFIED_TRANSFER,
 * PaymentMethods::KHIPU_WEB_METHODS y Simplified::MODE_* para mantener esta
 * clase sin dependencias.
 */
class MethodsTableMerger
{
    private const SIMPLIFIED_TRANSFER = 'SIMPLIFIED_TRANSFER';

    /**
     * Medios que se pueden pagar embebidos (Khipu Web): la simplificada y el
     * QR. El resto (la transferencia manual, o un medio que el plugin no
     * conoce) siempre redirige, diga lo que diga la tabla guardada o el
     * formulario.
     */
    private const KHIPU_WEB_METHODS = ['SIMPLIFIED_TRANSFER', 'LIGOPAY', 'NAVE'];
    private const MODE_EMBEDDED = 'embedded';
    private const MODE_REDIRECT = 'redirect';

    private const DEFAULT_TITLES = [
        'SIMPLIFIED_TRANSFER' => 'Transferencia simplificada',
        'LIGOPAY' => 'LigoPay',
        'NAVE' => 'Pago por QR',
        'REGULAR' => 'Transferencia manual',
        'REGULAR_TRANSFER' => 'Transferencia manual',
    ];

    /**
     * Nombres por defecto de versiones anteriores, por medio. Una fila guardada
     * con uno de estos nombres no fue personalizada por el comercio.
     */
    private const PREVIOUS_DEFAULT_TITLES = [
        'REGULAR' => ['Transferencia normal'],
        'REGULAR_TRANSFER' => ['Transferencia normal'],
    ];

    /** Medios que Khipu informa pero el plugin no ofrece: no entran a la tabla ni al checkout. */
    public const IGNORED_METHODS = ['DIRECT_DEBIT'];

    /**
     * Marca de una fila que apareció en la cuenta después de la primera
     * conexión y que el comercio todavía no revisó: nace inactiva y la tabla
     * del admin la muestra como nueva hasta que el comercio guarda el formulario.
     */
    public const NEW_FLAG = 'new';

    /**
     * Las filas que ya existían conservan lo que el comercio configuró, incluido
     * el modo: una fila de QR guardada en redirección sigue en redirección.
     *
     * Activa o no: un medio que la cuenta gana
     * después de la primera conexión nace **inactivo** y marcado como nuevo
     * (NEW_FLAG): no se ve en el checkout hasta que el comercio lo active en la
     * tabla. En la primera conexión de una cuenta (sin tabla guardada, o tabla
     * de otro Merchant_ID) las filas nacen activas: el comercio las está viendo
     * en ese momento y la tienda sigue ofreciendo lo mismo que con el botón
     * único. Un medio que desaparece de la cuenta sale de la tabla; si vuelve,
     * es nuevo otra vez.
     *
     * Las filas nuevas parten embebidas siempre que el medio lo admita; la
     * redirección es una opción que el comercio activa en la tabla. La única
     * salvedad es la simplificada, que parte en $modoInicialSimplificada: es
     * redirección solo si el comercio tenía apagado el embebido en 2.7.x. Una
     * fila nueva de QR parte embebida aunque la simplificada esté en
     * redirección o la cuenta no la tenga. Las filas que no admiten embebido
     * (la transferencia manual) quedan siempre en redirección.
     *
     * @param array|null $actual tabla guardada (o null)
     * @param array $deKhipu list<array{id:string,name:string,logo_url:string}>
     */
    public function merge(
        ?array $actual,
        array $deKhipu,
        string $merchantId,
        string $fetchedAt,
        string $modoInicialSimplificada
    ): array {
        $previas = [];
        $primeraConexion = true;
        if ($actual !== null && (string)($actual['merchant_id'] ?? '') === $merchantId) {
            $primeraConexion = false;
            foreach ((array)($actual['methods'] ?? []) as $fila) {
                if (isset($fila['id'])) {
                    $previas[(string)$fila['id']] = $fila;
                }
            }
        }

        $modoInicial = $this->modoValido($modoInicialSimplificada) ?? self::MODE_REDIRECT;

        $methods = [];
        foreach ($deKhipu as $medio) {
            $id = (string)$medio['id'];
            if (in_array($id, self::IGNORED_METHODS, true)) {
                continue;
            }
            $name = (string)($medio['name'] ?? '');
            $previa = $previas[$id] ?? null;

            if ($previa !== null) {
                $active = (bool)($previa['active'] ?? true);
                $title = (string)($previa['title'] ?? '');
                if ($title === '') {
                    $title = $this->defaultTitle($id, $name);
                }
                $mode = (string)($previa['mode'] ?? self::MODE_REDIRECT);
                // Sigue marcada hasta que el comercio guarde el formulario.
                $nueva = ($previa[self::NEW_FLAG] ?? false) === true;
            } else {
                $active = $primeraConexion;
                $title = $this->defaultTitle($id, $name);
                // El modo por defecto no cambia: el QR nace embebido aunque nazca inactivo.
                $mode = $id === self::SIMPLIFIED_TRANSFER ? $modoInicial : self::MODE_EMBEDDED;
                $nueva = !$primeraConexion;
            }

            $fila = [
                'id' => $id,
                'name' => $name,
                'logo_url' => (string)($medio['logo_url'] ?? ''),
                'active' => $active,
                'title' => $title,
                'mode' => self::admiteEmbebido($id) && $this->modoValido($mode) !== null
                    ? $mode
                    : self::MODE_REDIRECT,
            ];
            if ($nueva) {
                $fila[self::NEW_FLAG] = true;
            }
            $methods[] = $fila;
        }

        return ['merchant_id' => $merchantId, 'fetched_at' => $fetchedAt, 'methods' => self::ordenar($methods)];
    }

    /**
     * La simplificada va primero (es el medio principal de Khipu); el resto
     * mantiene el orden en que lo informa Khipu. Ese orden es el del checkout.
     */
    public static function ordenar(array $methods): array
    {
        $primero = [];
        $resto = [];
        foreach ($methods as $fila) {
            if (($fila['id'] ?? null) === self::SIMPLIFIED_TRANSFER) {
                $primero[] = $fila;
            } else {
                $resto[] = $fila;
            }
        }

        return array_merge($primero, $resto);
    }

    /**
     * @param array $filas [id => ['active' => '1'|'0', 'title' => string, 'mode' => string]]
     */
    public function applyEdits(array $tabla, array $filas): array
    {
        foreach ($tabla['methods'] as $i => $fila) {
            $id = (string)$fila['id'];
            if (!isset($filas[$id]) || !is_array($filas[$id])) {
                continue;
            }
            $edit = $filas[$id];

            $tabla['methods'][$i]['active'] = (string)($edit['active'] ?? '0') === '1';
            // El comercio ya vio la fila y guardó: deja de ser nueva, activa o no.
            unset($tabla['methods'][$i][self::NEW_FLAG]);

            $title = trim((string)($edit['title'] ?? ''));
            if ($title !== '') {
                $tabla['methods'][$i]['title'] = $title;
            }

            if (self::admiteEmbebido($id)) {
                // Sin modo válido en el formulario (fila bloqueada) se conserva el guardado.
                $modo = $this->modoValido((string)($edit['mode'] ?? ''));
                if ($modo !== null) {
                    $tabla['methods'][$i]['mode'] = $modo;
                }
            } else {
                $tabla['methods'][$i]['mode'] = self::MODE_REDIRECT;
            }
        }

        return $tabla;
    }

    /**
     * Pasa a embebido las filas de QR de una tabla guardada (todo medio de
     * Khipu Web que no sea la simplificada). Lo usa la migración de 2.8.1
     * (Setup\Patch\Data\EmbedQrRows), una sola vez. No toca nada más.
     */
    public static function qrAEmbebido(array $tabla): array
    {
        foreach ((array)($tabla['methods'] ?? []) as $i => $fila) {
            $id = is_array($fila) ? (string)($fila['id'] ?? '') : '';
            if ($id !== self::SIMPLIFIED_TRANSFER && self::admiteEmbebido($id)) {
                $tabla['methods'][$i]['mode'] = self::MODE_EMBEDDED;
            }
        }

        return $tabla;
    }

    /**
     * Pone el nombre por defecto actual en las filas que todavía tienen el
     * nombre por defecto de una versión anterior. La comparación es exacta: un
     * nombre que el comercio escribió (aunque se parezca) queda como está.
     * Pura: devuelve la tabla, no guarda nada.
     */
    public static function titulosPorDefectoAlDia(array $tabla): array
    {
        foreach ((array)($tabla['methods'] ?? []) as $i => $fila) {
            if (!is_array($fila)) {
                continue;
            }
            $id = (string)($fila['id'] ?? '');
            $titulo = $fila['title'] ?? null;
            if (is_string($titulo) && in_array($titulo, self::PREVIOUS_DEFAULT_TITLES[$id] ?? [], true)) {
                $tabla['methods'][$i]['title'] = self::DEFAULT_TITLES[$id];
            }
        }

        return $tabla;
    }

    /** Si la fila de ese medio puede tener modo embebido (está en Khipu Web). */
    public static function admiteEmbebido(string $id): bool
    {
        return in_array($id, self::KHIPU_WEB_METHODS, true);
    }

    public function defaultTitle(string $id, string $name): string
    {
        if (isset(self::DEFAULT_TITLES[$id])) {
            return self::DEFAULT_TITLES[$id];
        }

        return trim($name) !== '' ? $name : $id;
    }

    private function modoValido(string $modo): ?string
    {
        return in_array($modo, [self::MODE_EMBEDDED, self::MODE_REDIRECT], true) ? $modo : null;
    }
}
