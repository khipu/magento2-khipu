<?php
declare(strict_types=1);

namespace Khipu\Payment\Test\Unit\Model\Config;

use Khipu\Payment\Model\Config\MethodsTableMerger;
use PHPUnit\Framework\TestCase;

class MethodsTableMergerTest extends TestCase
{
    private const FECHA = '2026-10-21T15:47:00+00:00';

    private function deKhipu(array $ids): array
    {
        return array_map(
            static fn(string $id) => ['id' => $id, 'name' => 'Nombre ' . $id, 'logo_url' => 'https://logo/' . $id],
            $ids
        );
    }

    private function fila(string $id, bool $active = true, ?string $title = null, string $mode = 'redirect'): array
    {
        return ['id' => $id, 'name' => 'Viejo', 'logo_url' => 'viejo', 'active' => $active,
            'title' => $title ?? $id, 'mode' => $mode];
    }

    private function porId(array $tabla): array
    {
        $res = [];
        foreach ($tabla['methods'] as $m) {
            $res[$m['id']] = $m;
        }
        return $res;
    }

    public function testSinTablaPreviaTodosEntranActivosConTituloPorDefecto(): void
    {
        $tabla = (new MethodsTableMerger())->merge(
            null,
            $this->deKhipu(['SIMPLIFIED_TRANSFER', 'LIGOPAY', 'REGULAR']),
            '505127',
            self::FECHA,
            'embedded'
        );

        $this->assertSame('505127', $tabla['merchant_id']);
        $this->assertSame(self::FECHA, $tabla['fetched_at']);
        $m = $this->porId($tabla);
        $this->assertTrue($m['SIMPLIFIED_TRANSFER']['active']);
        $this->assertTrue($m['LIGOPAY']['active']);
        $this->assertTrue($m['REGULAR']['active']);
        $this->assertSame('Transferencia simplificada', $m['SIMPLIFIED_TRANSFER']['title']);
        $this->assertSame('LigoPay', $m['LIGOPAY']['title']);
        $this->assertSame('Transferencia normal', $m['REGULAR']['title']);
        $this->assertSame('embedded', $m['SIMPLIFIED_TRANSFER']['mode']);
        $this->assertSame('embedded', $m['LIGOPAY']['mode']);
        $this->assertSame('redirect', $m['REGULAR']['mode']);
    }

    public function testLaSimplificadaVaPrimeroYElRestoEnElOrdenDeKhipu(): void
    {
        $tabla = (new MethodsTableMerger())->merge(
            null,
            $this->deKhipu(['REGULAR_TRANSFER', 'LIGOPAY', 'SIMPLIFIED_TRANSFER']),
            '501986',
            self::FECHA,
            'embedded'
        );

        $this->assertSame(
            ['SIMPLIFIED_TRANSFER', 'REGULAR_TRANSFER', 'LIGOPAY'],
            array_column($tabla['methods'], 'id')
        );
        $this->assertSame('Transferencia normal', $tabla['methods'][1]['title']);
    }

    public function testDebitoDirectoNoEntraALaTabla(): void
    {
        $tabla = (new MethodsTableMerger())->merge(
            null,
            $this->deKhipu(['REGULAR_TRANSFER', 'DIRECT_DEBIT', 'SIMPLIFIED_TRANSFER']),
            '501986',
            self::FECHA,
            'embedded'
        );

        $this->assertSame(['SIMPLIFIED_TRANSFER', 'REGULAR_TRANSFER'], array_column($tabla['methods'], 'id'));
    }

    public function testModoInicialRedireccionSeAplicaSoloALaSimplificada(): void
    {
        $tabla = (new MethodsTableMerger())->merge(
            null,
            $this->deKhipu(['SIMPLIFIED_TRANSFER', 'LIGOPAY']),
            '505127',
            self::FECHA,
            'redirect'
        );

        $m = $this->porId($tabla);
        $this->assertSame('redirect', $m['SIMPLIFIED_TRANSFER']['mode']);
        // El QR parte embebido aunque la simplificada parta en redirección.
        $this->assertSame('embedded', $m['LIGOPAY']['mode']);
    }

    /** Cuenta sin simplificada (por ejemplo Perú): el QR nace embebido igual. */
    public function testFilaNuevaDeQrParteEmbebidaEnUnaCuentaSinSimplificada(): void
    {
        foreach (['embedded', 'redirect'] as $modoInicial) {
            $tabla = (new MethodsTableMerger())->merge(
                null,
                $this->deKhipu(['LIGOPAY', 'NAVE', 'REGULAR_TRANSFER']),
                '505127',
                self::FECHA,
                $modoInicial
            );

            $m = $this->porId($tabla);
            $this->assertSame('embedded', $m['LIGOPAY']['mode']);
            $this->assertSame('embedded', $m['NAVE']['mode']);
            $this->assertSame('redirect', $m['REGULAR_TRANSFER']['mode']);
        }
    }

    /**
     * Embebido es el valor por defecto de todo medio que lo admite; la
     * redirección es una opción del comercio. La transferencia normal siempre
     * redirige.
     */
    public function testFilaNuevaParteEmbebidaSiElMedioLoAdmite(): void
    {
        $tabla = (new MethodsTableMerger())->merge(
            null,
            $this->deKhipu(['SIMPLIFIED_TRANSFER', 'LIGOPAY', 'NAVE', 'REGULAR_TRANSFER']),
            '505127',
            self::FECHA,
            'embedded'
        );

        $m = $this->porId($tabla);
        $this->assertSame('embedded', $m['SIMPLIFIED_TRANSFER']['mode']);
        $this->assertSame('embedded', $m['LIGOPAY']['mode']);
        $this->assertSame('embedded', $m['NAVE']['mode']);
        $this->assertSame('redirect', $m['REGULAR_TRANSFER']['mode']);
    }

    /**
     * La redirección guardada en una fila de QR sobrevive a un reconectar: después
     * de la migración de 2.8.1 (EmbedQrRows) es una elección del comercio. Solo
     * las filas nuevas parten embebidas.
     */
    public function testReconectarConservaLaRedireccionGuardada(): void
    {
        $previa = ['merchant_id' => '505127', 'fetched_at' => 'antes', 'methods' => [
            $this->fila('SIMPLIFIED_TRANSFER', true, 'Transferencia simplificada', 'embedded'),
            $this->fila('LIGOPAY', true, 'LigoPay', 'redirect'),
            $this->fila('REGULAR_TRANSFER', true, 'Transferencia normal', 'redirect'),
        ]];

        $tabla = (new MethodsTableMerger())->merge(
            $previa,
            $this->deKhipu(['SIMPLIFIED_TRANSFER', 'LIGOPAY', 'REGULAR_TRANSFER', 'NAVE']),
            '505127',
            self::FECHA,
            'embedded'
        );

        $m = $this->porId($tabla);
        $this->assertSame('embedded', $m['SIMPLIFIED_TRANSFER']['mode']);
        $this->assertSame('redirect', $m['LIGOPAY']['mode']);
        $this->assertSame('redirect', $m['REGULAR_TRANSFER']['mode']);
        // NAVE es nueva en la cuenta: parte embebida.
        $this->assertSame('embedded', $m['NAVE']['mode']);
    }

    /**
     * Y al revés: el embebido que el comercio eligió para el QR sobrevive a un
     * reconectar. El de la transferencia normal no: esa fila vuelve a redirección.
     */
    public function testReconectarConservaElEmbebidoDelQrYCorrigeElDeLaTransferenciaNormal(): void
    {
        $previa = ['merchant_id' => '505127', 'fetched_at' => 'antes', 'methods' => [
            $this->fila('LIGOPAY', true, 'LigoPay', 'embedded'),
            $this->fila('NAVE', true, 'Pago por QR', 'embedded'),
            $this->fila('REGULAR_TRANSFER', true, 'Transferencia normal', 'embedded'),
        ]];

        $tabla = (new MethodsTableMerger())->merge(
            $previa,
            $this->deKhipu(['LIGOPAY', 'NAVE', 'REGULAR_TRANSFER']),
            '505127',
            self::FECHA,
            'redirect'
        );

        $m = $this->porId($tabla);
        $this->assertSame('embedded', $m['LIGOPAY']['mode']);
        $this->assertSame('embedded', $m['NAVE']['mode']);
        $this->assertSame('redirect', $m['REGULAR_TRANSFER']['mode']);
    }

    /** Un modo guardado que no es ninguno de los dos se lee como redirección. */
    public function testReconectarConModoGuardadoInvalidoQuedaEnRedireccion(): void
    {
        $previa = ['merchant_id' => '505127', 'fetched_at' => 'antes', 'methods' => [
            $this->fila('REGULAR_TRANSFER', true, 'Transferencia normal', 'otro'),
            $this->fila('LIGOPAY', true, 'LigoPay', 'otro'),
        ]];

        $tabla = (new MethodsTableMerger())->merge(
            $previa,
            $this->deKhipu(['REGULAR_TRANSFER', 'LIGOPAY']),
            '505127',
            self::FECHA,
            'embedded'
        );

        $this->assertSame('redirect', $this->porId($tabla)['REGULAR_TRANSFER']['mode']);
        $this->assertSame('redirect', $this->porId($tabla)['LIGOPAY']['mode']);
    }

    public function testNaveSeLlamaPagoPorQrPorDefecto(): void
    {
        $merger = new MethodsTableMerger();

        // Khipu manda el id como name: sin título propio el botón diría «Khipu - NAVE».
        $this->assertSame('Pago por QR', $merger->defaultTitle('NAVE', 'NAVE'));

        $tabla = $merger->merge(null, $this->deKhipu(['NAVE']), '505127', self::FECHA, 'embedded');
        $this->assertSame('Pago por QR', $this->porId($tabla)['NAVE']['title']);
    }

    public function testReconectarConservaLoQueElComercioConfiguro(): void
    {
        $previa = ['merchant_id' => '505127', 'fetched_at' => 'antes', 'methods' => [
            $this->fila('SIMPLIFIED_TRANSFER', true, 'Transferencia simplificada', 'redirect'),
            $this->fila('LIGOPAY', false, 'Paga con QR'),
        ]];

        $tabla = (new MethodsTableMerger())->merge(
            $previa,
            $this->deKhipu(['SIMPLIFIED_TRANSFER', 'LIGOPAY']),
            '505127',
            self::FECHA,
            'embedded'
        );

        $m = $this->porId($tabla);
        $this->assertSame('redirect', $m['SIMPLIFIED_TRANSFER']['mode']);
        $this->assertFalse($m['LIGOPAY']['active']);
        $this->assertSame('Paga con QR', $m['LIGOPAY']['title']);
        $this->assertSame('Nombre LIGOPAY', $m['LIGOPAY']['name']);
        $this->assertSame('https://logo/LIGOPAY', $m['LIGOPAY']['logo_url']);
        $this->assertSame(self::FECHA, $tabla['fetched_at']);
    }

    // ------------------------------------------------------------------
    // Medio que la cuenta gana después de conectar:
    // nace inactivo y marcado como nuevo hasta que el comercio lo habilite.
    // ------------------------------------------------------------------

    /** El caso de la cuenta «PE prod»: tenía LigoPay y normal, Khipu le habilita la simplificada. */
    public function testMedioNuevoNaceInactivoYMarcadoComoNuevo(): void
    {
        $previa = ['merchant_id' => '505127', 'fetched_at' => 'antes', 'methods' => [
            $this->fila('LIGOPAY', true, 'LigoPay', 'embedded'),
            $this->fila('REGULAR_TRANSFER', true, 'Transferencia normal'),
        ]];

        $tabla = (new MethodsTableMerger())->merge(
            $previa,
            $this->deKhipu(['LIGOPAY', 'REGULAR_TRANSFER', 'SIMPLIFIED_TRANSFER']),
            '505127',
            self::FECHA,
            'embedded'
        );

        $m = $this->porId($tabla);
        $this->assertFalse($m['SIMPLIFIED_TRANSFER']['active'], 'la simplificada nueva no se ofrece');
        $this->assertTrue($m['SIMPLIFIED_TRANSFER'][MethodsTableMerger::NEW_FLAG]);
        // El modo por defecto no cambia: nace embebida aunque nazca inactiva.
        $this->assertSame('embedded', $m['SIMPLIFIED_TRANSFER']['mode']);
        // Las que ya estaban siguen activas y sin marca.
        $this->assertTrue($m['LIGOPAY']['active']);
        $this->assertTrue($m['REGULAR_TRANSFER']['active']);
        $this->assertArrayNotHasKey(MethodsTableMerger::NEW_FLAG, $m['LIGOPAY']);
        $this->assertArrayNotHasKey(MethodsTableMerger::NEW_FLAG, $m['REGULAR_TRANSFER']);
    }

    public function testQrNuevoNaceInactivoPeroEmbebido(): void
    {
        $previa = ['merchant_id' => '505127', 'fetched_at' => 'antes', 'methods' => [
            $this->fila('SIMPLIFIED_TRANSFER', true, null, 'redirect'),
        ]];

        $m = $this->porId((new MethodsTableMerger())->merge(
            $previa, $this->deKhipu(['SIMPLIFIED_TRANSFER', 'LIGOPAY']), '505127', self::FECHA, 'redirect'
        ));

        $this->assertFalse($m['LIGOPAY']['active']);
        $this->assertSame('embedded', $m['LIGOPAY']['mode']);
        $this->assertTrue($m['LIGOPAY'][MethodsTableMerger::NEW_FLAG]);
    }

    public function testTransferenciaNormalNuevaNaceInactivaYEnRedireccion(): void
    {
        $previa = ['merchant_id' => '505127', 'fetched_at' => 'antes', 'methods' => [$this->fila('SIMPLIFIED_TRANSFER')]];

        $m = $this->porId((new MethodsTableMerger())->merge(
            $previa, $this->deKhipu(['SIMPLIFIED_TRANSFER', 'REGULAR_TRANSFER']), '505127', self::FECHA, 'embedded'
        ));

        $this->assertFalse($m['REGULAR_TRANSFER']['active']);
        $this->assertSame('redirect', $m['REGULAR_TRANSFER']['mode']);
        $this->assertTrue($m['REGULAR_TRANSFER'][MethodsTableMerger::NEW_FLAG]);
    }

    /** Volver a conectar sin haber guardado: la fila sigue nueva e inactiva. */
    public function testReconectarSinGuardarMantieneLaMarca(): void
    {
        $merger = new MethodsTableMerger();
        $previa = ['merchant_id' => '505127', 'fetched_at' => 'antes', 'methods' => [$this->fila('LIGOPAY')]];
        $una = $merger->merge($previa, $this->deKhipu(['LIGOPAY', 'SIMPLIFIED_TRANSFER']), '505127', self::FECHA, 'embedded');
        $dos = $merger->merge($una, $this->deKhipu(['LIGOPAY', 'SIMPLIFIED_TRANSFER']), '505127', self::FECHA, 'embedded');

        $m = $this->porId($dos);
        $this->assertFalse($m['SIMPLIFIED_TRANSFER']['active']);
        $this->assertTrue($m['SIMPLIFIED_TRANSFER'][MethodsTableMerger::NEW_FLAG]);
    }

    /** Guardar el formulario quita la marca, la active o no; volver a conectar no la repone. */
    public function testGuardarQuitaLaMarcaActivandoONo(): void
    {
        $merger = new MethodsTableMerger();
        $previa = ['merchant_id' => '505127', 'fetched_at' => 'antes', 'methods' => [$this->fila('LIGOPAY')]];
        $tabla = $merger->merge($previa, $this->deKhipu(['LIGOPAY', 'SIMPLIFIED_TRANSFER']), '505127', self::FECHA, 'embedded');

        $activada = $this->porId($merger->applyEdits($tabla, [
            'LIGOPAY' => ['active' => '1'],
            'SIMPLIFIED_TRANSFER' => ['active' => '1', 'mode' => 'embedded'],
        ]));
        $this->assertTrue($activada['SIMPLIFIED_TRANSFER']['active']);
        $this->assertArrayNotHasKey(MethodsTableMerger::NEW_FLAG, $activada['SIMPLIFIED_TRANSFER']);

        $dejadaApagada = $merger->applyEdits($tabla, ['LIGOPAY' => ['active' => '1'], 'SIMPLIFIED_TRANSFER' => ['active' => '0']]);
        $m = $this->porId($dejadaApagada);
        $this->assertFalse($m['SIMPLIFIED_TRANSFER']['active']);
        $this->assertArrayNotHasKey(MethodsTableMerger::NEW_FLAG, $m['SIMPLIFIED_TRANSFER']);

        $reconectada = $this->porId($merger->merge($dejadaApagada, $this->deKhipu(['LIGOPAY', 'SIMPLIFIED_TRANSFER']), '505127', self::FECHA, 'embedded'));
        $this->assertFalse($reconectada['SIMPLIFIED_TRANSFER']['active']);
        $this->assertArrayNotHasKey(MethodsTableMerger::NEW_FLAG, $reconectada['SIMPLIFIED_TRANSFER']);
    }

    /** Un medio que desaparece de la cuenta sale de la tabla; si vuelve, es nuevo otra vez (inactivo, título por defecto). */
    public function testMedioQueDesapareceYVuelveEsNuevoOtraVez(): void
    {
        $merger = new MethodsTableMerger();
        $previa = ['merchant_id' => '505127', 'fetched_at' => 'antes', 'methods' => [
            $this->fila('SIMPLIFIED_TRANSFER'),
            $this->fila('LIGOPAY', true, 'Paga con QR', 'redirect'),
        ]];

        $sin = $merger->merge($previa, $this->deKhipu(['SIMPLIFIED_TRANSFER']), '505127', self::FECHA, 'embedded');
        $this->assertSame(['SIMPLIFIED_TRANSFER'], array_column($sin['methods'], 'id'));

        $m = $this->porId($merger->merge($sin, $this->deKhipu(['SIMPLIFIED_TRANSFER', 'LIGOPAY']), '505127', self::FECHA, 'embedded'));
        $this->assertFalse($m['LIGOPAY']['active']);
        $this->assertTrue($m['LIGOPAY'][MethodsTableMerger::NEW_FLAG]);
        $this->assertSame('LigoPay', $m['LIGOPAY']['title']);
        $this->assertSame('embedded', $m['LIGOPAY']['mode']);
    }

    /** Tabla de 2.8.0 (sin la marca): sus filas activas siguen activas al reconectar. */
    public function testFilasDe280SiguenComoEstaban(): void
    {
        $previa = ['merchant_id' => '505127', 'fetched_at' => 'antes', 'methods' => [
            $this->fila('SIMPLIFIED_TRANSFER', true),
            $this->fila('LIGOPAY', false),
        ]];

        $m = $this->porId((new MethodsTableMerger())->merge(
            $previa, $this->deKhipu(['SIMPLIFIED_TRANSFER', 'LIGOPAY']), '505127', self::FECHA, 'embedded'
        ));

        $this->assertTrue($m['SIMPLIFIED_TRANSFER']['active']);
        $this->assertFalse($m['LIGOPAY']['active']);
        $this->assertArrayNotHasKey(MethodsTableMerger::NEW_FLAG, $m['SIMPLIFIED_TRANSFER']);
        $this->assertArrayNotHasKey(MethodsTableMerger::NEW_FLAG, $m['LIGOPAY']);
    }

    /** Primera conexión: el comercio está viendo la tabla; las filas nacen activas y sin marca. */
    public function testPrimeraConexionNaceActivaYSinMarca(): void
    {
        $tabla = (new MethodsTableMerger())->merge(
            null, $this->deKhipu(['SIMPLIFIED_TRANSFER', 'LIGOPAY', 'REGULAR_TRANSFER']), '505127', self::FECHA, 'embedded'
        );

        foreach ($tabla['methods'] as $fila) {
            $this->assertTrue($fila['active'], $fila['id']);
            $this->assertArrayNotHasKey(MethodsTableMerger::NEW_FLAG, $fila);
        }
    }

    public function testOtraCuentaEmpiezaDeCero(): void
    {
        $previa = ['merchant_id' => '111', 'fetched_at' => 'antes', 'methods' => [
            $this->fila('LIGOPAY', false, 'Paga con QR'),
        ]];

        $tabla = (new MethodsTableMerger())->merge(
            $previa,
            $this->deKhipu(['LIGOPAY']),
            '505127',
            self::FECHA,
            'embedded'
        );

        $m = $this->porId($tabla);
        $this->assertSame('505127', $tabla['merchant_id']);
        // Otra cuenta es una primera conexión: activa y sin marca de nueva.
        $this->assertTrue($m['LIGOPAY']['active']);
        $this->assertArrayNotHasKey(MethodsTableMerger::NEW_FLAG, $m['LIGOPAY']);
        $this->assertSame('LigoPay', $m['LIGOPAY']['title']);
    }

    public function testTituloPorDefectoDeIdDesconocidoUsaNameYSiNoElId(): void
    {
        $merger = new MethodsTableMerger();
        $this->assertSame('Yape', $merger->defaultTitle('YAPE', 'Yape'));
        $this->assertSame('YAPE', $merger->defaultTitle('YAPE', ''));
    }

    public function testApplyEditsCambiaActivoTituloYModo(): void
    {
        $tabla = ['merchant_id' => '505127', 'fetched_at' => self::FECHA, 'methods' => [
            $this->fila('LIGOPAY', true, 'LigoPay'),
        ]];

        $res = (new MethodsTableMerger())->applyEdits($tabla, [
            'LIGOPAY' => ['active' => '0', 'title' => ' QR ', 'mode' => 'embedded'],
        ]);

        $fila = $res['methods'][0];
        $this->assertFalse($fila['active']);
        $this->assertSame('QR', $fila['title']);
        // El QR está en Khipu Web: su fila acepta el modo embebido.
        $this->assertSame('embedded', $fila['mode']);
    }

    /** @dataProvider mediosDeKhipuWeb */
    public function testApplyEditsAceptaElModoDeLosMediosDeKhipuWeb(string $id): void
    {
        $tabla = ['merchant_id' => '505127', 'fetched_at' => self::FECHA, 'methods' => [
            $this->fila($id, true, 'T', 'redirect'),
        ]];
        $merger = new MethodsTableMerger();

        $embebido = $merger->applyEdits($tabla, [$id => ['active' => '1', 'title' => 'T', 'mode' => 'embedded']]);
        $this->assertSame('embedded', $embebido['methods'][0]['mode']);

        $redireccion = $merger->applyEdits($embebido, [$id => ['active' => '1', 'title' => 'T', 'mode' => 'redirect']]);
        $this->assertSame('redirect', $redireccion['methods'][0]['mode']);
    }

    public static function mediosDeKhipuWeb(): array
    {
        return [
            'simplificada' => ['SIMPLIFIED_TRANSFER'],
            'LigoPay' => ['LIGOPAY'],
            'NAVE' => ['NAVE'],
        ];
    }

    /**
     * La transferencia normal no está en Khipu Web: su fila queda en redirección
     * aunque la tabla guardada o el formulario digan "embedded" (por ejemplo,
     * una tabla guardada mientras el switch existió en esa fila).
     *
     * @dataProvider mediosQueSiempreRedirigen
     */
    public function testApplyEditsFuerzaRedireccionEnLosMediosFueraDeKhipuWeb(string $id): void
    {
        $tabla = ['merchant_id' => '505127', 'fetched_at' => self::FECHA, 'methods' => [
            $this->fila($id, true, 'T', 'embedded'),
        ]];
        $merger = new MethodsTableMerger();

        $conModo = $merger->applyEdits($tabla, [$id => ['active' => '1', 'title' => 'T', 'mode' => 'embedded']]);
        $this->assertSame('redirect', $conModo['methods'][0]['mode']);

        // La fila ya no manda el modo (no tiene switch): igual se corrige al guardar.
        $sinModo = $merger->applyEdits($tabla, [$id => ['active' => '1', 'title' => 'T']]);
        $this->assertSame('redirect', $sinModo['methods'][0]['mode']);
    }

    public static function mediosQueSiempreRedirigen(): array
    {
        return [
            'transferencia normal' => ['REGULAR_TRANSFER'],
            'transferencia normal (id corto)' => ['REGULAR'],
            'medio desconocido' => ['YAPE'],
        ];
    }

    /** Una fila bloqueada (inactiva) no manda el modo: se conserva el guardado. */
    public function testApplyEditsSinModoConservaElDelQr(): void
    {
        $tabla = ['merchant_id' => '505127', 'fetched_at' => self::FECHA, 'methods' => [
            $this->fila('LIGOPAY', true, 'LigoPay', 'embedded'),
        ]];

        $res = (new MethodsTableMerger())->applyEdits($tabla, ['LIGOPAY' => ['active' => '0']]);

        $this->assertFalse($res['methods'][0]['active']);
        $this->assertSame('embedded', $res['methods'][0]['mode']);
    }

    public function testSoloLosMediosDeKhipuWebAdmitenEmbebido(): void
    {
        $this->assertTrue(MethodsTableMerger::admiteEmbebido('SIMPLIFIED_TRANSFER'));
        $this->assertTrue(MethodsTableMerger::admiteEmbebido('LIGOPAY'));
        $this->assertTrue(MethodsTableMerger::admiteEmbebido('NAVE'));
        $this->assertFalse(MethodsTableMerger::admiteEmbebido('REGULAR_TRANSFER'));
        $this->assertFalse(MethodsTableMerger::admiteEmbebido('REGULAR'));
        $this->assertFalse(MethodsTableMerger::admiteEmbebido('YAPE'));
        $this->assertFalse(MethodsTableMerger::admiteEmbebido(''));
    }

    /** La misma lista vive en PaymentMethods; esta clase guarda su copia para no depender de ella. */
    public function testLaListaDeKhipuWebCoincideConLaDePaymentMethods(): void
    {
        foreach (['SIMPLIFIED_TRANSFER', 'LIGOPAY', 'NAVE', 'REGULAR_TRANSFER', 'REGULAR', 'DIRECT_DEBIT'] as $id) {
            $this->assertSame(
                \Khipu\Payment\Model\PaymentMethods::opensInKhipuWeb($id),
                MethodsTableMerger::admiteEmbebido($id),
                $id
            );
        }
    }

    public function testApplyEditsCambiaModoDeLaSimplificada(): void
    {
        $tabla = ['merchant_id' => '505127', 'fetched_at' => self::FECHA, 'methods' => [
            $this->fila('SIMPLIFIED_TRANSFER', true, 'T', 'embedded'),
        ]];

        $res = (new MethodsTableMerger())->applyEdits($tabla, [
            'SIMPLIFIED_TRANSFER' => ['active' => '1', 'title' => 'T', 'mode' => 'redirect'],
        ]);

        $this->assertSame('redirect', $res['methods'][0]['mode']);
    }

    public function testApplyEditsIgnoraIdsDesconocidosYTituloVacio(): void
    {
        $tabla = ['merchant_id' => '505127', 'fetched_at' => self::FECHA, 'methods' => [
            $this->fila('LIGOPAY', true, 'LigoPay'),
        ]];

        $res = (new MethodsTableMerger())->applyEdits($tabla, [
            'LIGOPAY' => ['active' => '1', 'title' => '', 'mode' => 'redirect'],
            'OTRO' => ['active' => '1', 'title' => 'X', 'mode' => 'redirect'],
        ]);

        $this->assertCount(1, $res['methods']);
        $this->assertSame('LigoPay', $res['methods'][0]['title']);
    }

    public function testApplyEditsRechazaModoInvalido(): void
    {
        $tabla = ['merchant_id' => '505127', 'fetched_at' => self::FECHA, 'methods' => [
            $this->fila('SIMPLIFIED_TRANSFER', true, 'T', 'embedded'),
        ]];

        $res = (new MethodsTableMerger())->applyEdits($tabla, [
            'SIMPLIFIED_TRANSFER' => ['active' => '1', 'title' => 'T', 'mode' => 'otro'],
        ]);

        $this->assertSame('embedded', $res['methods'][0]['mode']);
    }

    /** Lo que aplica la migración de 2.8.1: solo el modo de las filas de QR. */
    public function testQrAEmbebidoSoloCambiaElModoDeLasFilasDeQr(): void
    {
        $tabla = ['merchant_id' => '505127', 'fetched_at' => 'antes', 'methods' => [
            $this->fila('SIMPLIFIED_TRANSFER', true, 'S', 'redirect'),
            $this->fila('LIGOPAY', false, 'L', 'redirect'),
            $this->fila('NAVE', true, 'N', 'redirect'),
            $this->fila('REGULAR_TRANSFER', true, 'R', 'redirect'),
            $this->fila('OTRO', true, 'O', 'redirect'),
        ]];

        $esperada = $tabla;
        $esperada['methods'][1]['mode'] = 'embedded';
        $esperada['methods'][2]['mode'] = 'embedded';

        $this->assertSame($esperada, MethodsTableMerger::qrAEmbebido($tabla));
        // Aplicarla de nuevo no cambia nada.
        $this->assertSame($esperada, MethodsTableMerger::qrAEmbebido($esperada));
        $this->assertSame(['methods' => []], MethodsTableMerger::qrAEmbebido(['methods' => []]));
    }

    /** El data patch de 2.8.1 solo toca el modo: una fila de QR nueva sigue inactiva y marcada. */
    public function testQrAEmbebidoNoActivaNiDesmarcaUnaFilaNueva(): void
    {
        $nueva = $this->fila('LIGOPAY', false, 'LigoPay', 'redirect') + [MethodsTableMerger::NEW_FLAG => true];
        $res = MethodsTableMerger::qrAEmbebido(['methods' => [$nueva]]);

        $this->assertFalse($res['methods'][0]['active']);
        $this->assertTrue($res['methods'][0][MethodsTableMerger::NEW_FLAG]);
        $this->assertSame('embedded', $res['methods'][0]['mode']);
    }
}
