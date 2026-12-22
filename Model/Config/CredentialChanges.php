<?php
declare(strict_types=1);

namespace Khipu\Payment\Model\Config;

use Magento\Framework\FlagManager;

/**
 * Qué credenciales de Khipu cambiaron al guardar la configuración, y si quedó
 * pendiente traer los medios de pago de la cuenta.
 *
 * El formulario manda la API Key y el Secret enmascarados cuando el comercio no
 * los toca, así que comparar lo enviado con lo guardado no sirve: el cambio lo
 * anota el backend de cada campo, que es quien sabe si guardó un valor nuevo.
 * Vive lo que dura la solicitud. Lo pendiente sí se guarda (tabla `flag`): si
 * Khipu no respondió, el próximo guardado vuelve a consultar aunque no cambie
 * nada.
 */
class CredentialChanges
{
    public const PENDING_FLAG = 'khipu_methods_sync_pending';
    public const SECRET_PATH = 'payment/simplified/merchant_secret';

    /** @var array<string,true> */
    private array $changed = [];

    public function __construct(private readonly FlagManager $flagManager)
    {
    }

    public function note(string $path): void
    {
        $this->changed[$path] = true;
    }

    public function any(): bool
    {
        return $this->changed !== [];
    }

    public function secretChanged(): bool
    {
        return isset($this->changed[self::SECRET_PATH]);
    }

    public function isPending(): bool
    {
        return $this->flagManager->getFlagData(self::PENDING_FLAG) !== null;
    }

    public function setPending(bool $pendiente): void
    {
        if ($pendiente) {
            $this->flagManager->saveFlag(self::PENDING_FLAG, 1);
        } elseif ($this->isPending()) {
            $this->flagManager->deleteFlag(self::PENDING_FLAG);
        }
    }
}
