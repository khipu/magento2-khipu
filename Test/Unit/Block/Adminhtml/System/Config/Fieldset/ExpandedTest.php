<?php
declare(strict_types=1);

namespace Khipu\Payment\Test\Unit\Block\Adminhtml\System\Config\Fieldset;

use Khipu\Payment\Block\Adminhtml\System\Config\Fieldset\Expanded;
use Magento\Config\Block\System\Config\Form\Fieldset;
use PHPUnit\Framework\TestCase;

/**
 * El grupo de Khipu sale desplegado para quien nunca lo tocó. La elección
 * guardada de cada usuario la sigue resolviendo el core.
 */
class ExpandedTest extends TestCase
{
    private function porDefecto(string $clase): bool
    {
        $bloque = (new \ReflectionClass($clase))->newInstanceWithoutConstructor();
        $prop = new \ReflectionProperty($bloque, 'isCollapsedDefault');
        $prop->setAccessible(true);

        return $prop->getValue($bloque);
    }

    public function testSinEleccionGuardadaElGrupoSaleDesplegado(): void
    {
        $this->assertFalse($this->porDefecto(Fieldset::class), 'el core cambió su valor por defecto');
        $this->assertTrue($this->porDefecto(Expanded::class));
    }

    /** No se redefine la decisión del core: así se conserva lo que el core mira (elección guardada, expanded, dependencias). */
    public function testNoRedefineLaDecisionDelCore(): void
    {
        $metodo = new \ReflectionMethod(Expanded::class, '_isCollapseState');

        $this->assertSame(Fieldset::class, $metodo->getDeclaringClass()->getName());
    }
}
