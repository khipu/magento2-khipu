<?php
declare(strict_types=1);

namespace Khipu\Payment\Test\Unit\Model\Config;

use Khipu\Payment\Model\Config\CredentialChanges;
use Magento\Framework\FlagManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CredentialChangesTest extends TestCase
{
    private FlagManager&MockObject $flags;
    /** @var array<string,mixed> */
    private array $guardado = [];

    protected function setUp(): void
    {
        $this->flags = $this->createMock(FlagManager::class);
        $this->flags->method('getFlagData')->willReturnCallback(fn($c) => $this->guardado[$c] ?? null);
        $this->flags->method('saveFlag')->willReturnCallback(function ($c, $v) {
            $this->guardado[$c] = $v;
            return true;
        });
        $this->flags->method('deleteFlag')->willReturnCallback(function ($c) {
            unset($this->guardado[$c]);
            return true;
        });
    }

    public function testSinNadaAnotadoNoHayCambios(): void
    {
        $cambios = new CredentialChanges($this->flags);

        $this->assertFalse($cambios->any());
        $this->assertFalse($cambios->secretChanged());
    }

    public function testAnotaLaApiKeySinContarlaComoSecret(): void
    {
        $cambios = new CredentialChanges($this->flags);
        $cambios->note('payment/simplified/api_key');

        $this->assertTrue($cambios->any());
        $this->assertFalse($cambios->secretChanged());
    }

    public function testAnotaElSecret(): void
    {
        $cambios = new CredentialChanges($this->flags);
        $cambios->note('payment/simplified/merchant_secret');

        $this->assertTrue($cambios->any());
        $this->assertTrue($cambios->secretChanged());
    }

    /** Lo pendiente se guarda: otra solicitud lo ve. Los cambios anotados no. */
    public function testLoPendienteSeGuardaYLosCambiosNo(): void
    {
        $primera = new CredentialChanges($this->flags);
        $primera->note('payment/simplified/api_key');
        $primera->setPending(true);

        $segunda = new CredentialChanges($this->flags);
        $this->assertTrue($segunda->isPending());
        $this->assertFalse($segunda->any());

        $segunda->setPending(false);
        $this->assertFalse((new CredentialChanges($this->flags))->isPending());
    }

    public function testQuitarLoPendienteSinNadaGuardadoNoBorra(): void
    {
        $this->flags->expects($this->never())->method('deleteFlag');

        (new CredentialChanges($this->flags))->setPending(false);
    }
}
