<?php
declare(strict_types=1);

namespace Khipu\Payment\Test\Unit\Controller\Adminhtml\Order;

use Khipu\Payment\Controller\Adminhtml\Order\View;
use Magento\Backend\Model\View\Result\Redirect;
use Magento\Backend\Model\View\Result\RedirectFactory;
use Magento\Framework\App\RequestInterface;
use PHPUnit\Framework\TestCase;

class ViewTest extends TestCase
{
    private function accion($orderId, Redirect $redirect): View
    {
        $request = $this->createMock(RequestInterface::class);
        $request->method('getParam')->with('order_id')->willReturn($orderId);
        $fabrica = $this->createMock(RedirectFactory::class);
        $fabrica->method('create')->willReturn($redirect);

        $accion = (new \ReflectionClass(View::class))->newInstanceWithoutConstructor();
        foreach (['_request' => $request, 'resultRedirectFactory' => $fabrica] as $prop => $valor) {
            $r = new \ReflectionProperty($accion, $prop);
            $r->setAccessible(true);
            $r->setValue($accion, $valor);
        }

        return $accion;
    }

    public function testRedirigeAlPedido(): void
    {
        $redirect = $this->createMock(Redirect::class);
        $redirect->expects($this->once())->method('setPath')->with('sales/order/view', ['order_id' => 88])->willReturnSelf();

        $this->assertSame($redirect, $this->accion('88', $redirect)->execute());
    }

    public function testSinPedidoVaALaLista(): void
    {
        $redirect = $this->createMock(Redirect::class);
        $redirect->expects($this->once())->method('setPath')->with('sales/order/index')->willReturnSelf();

        $this->accion('abc', $redirect)->execute();
    }

    /** Solo esta acción se salta la clave secreta, y sigue exigiendo el permiso de ver pedidos. */
    public function testSoloSeSaltaLaClaveSecretaYExigeElPermisoDeVerPedidos(): void
    {
        $accion = (new \ReflectionClass(View::class))->newInstanceWithoutConstructor();
        $publicas = new \ReflectionProperty($accion, '_publicActions');
        $publicas->setAccessible(true);

        $this->assertSame(['view'], $publicas->getValue($accion));
        $this->assertSame('Magento_Sales::actions_view', View::ADMIN_RESOURCE);
    }
}
