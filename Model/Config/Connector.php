<?php
declare(strict_types=1);

namespace Khipu\Payment\Model\Config;

use Khipu\Payment\Model\Config\Backend\MaskedCredential;
use Khipu\Payment\Model\Refund\RefundException;
use Khipu\Payment\Model\Refund\Service;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

/**
 * Acción del botón "Conectar": consulta a Khipu los medios de pago de la cuenta
 * con las credenciales del formulario (o las guardadas, si el formulario trae
 * la API Key o el Secret enmascarados) y, solo si responde bien, guarda las
 * credenciales y la tabla fusionada con lo que el comercio ya tenía.
 */
class Connector
{
    private const TIMEOUT = 10;
    private const EMBEDDED_PATH = 'payment/simplified/embedded_payment';
    private const API_KEY_PATH = 'payment/simplified/api_key';
    private const SECRET_PATH = 'payment/simplified/merchant_secret';

    public function __construct(
        private readonly Service $service,
        private readonly MethodsTable $methodsTable,
        private readonly MethodsTableMerger $merger,
        private readonly WriterInterface $configWriter,
        private readonly TypeListInterface $cacheTypeList,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly LoggerInterface $khipuLogger
    ) {
    }

    /**
     * @return array tabla guardada
     * @throws LocalizedException
     */
    public function connect(string $apiKey, string $merchantId, string $secret): array
    {
        // El panel muestra la API Key y el Secret enmascarados ("******"): si
        // llega eso, o vacío, se usa el valor guardado; uno nuevo se usa y se guarda.
        [$apiKey, $apiKeyNueva] = $this->credencial($apiKey, self::API_KEY_PATH);
        $merchantId = trim($merchantId);
        [$secret, $secretNuevo] = $this->credencial($secret, self::SECRET_PATH);

        if ($apiKey === '' || $merchantId === '' || $secret === '') {
            throw new LocalizedException(__('Ingresa la API Key, el Merchant_ID y el Secret antes de conectar.'));
        }

        try {
            $deKhipu = $this->service->getPaymentMethods($merchantId, self::TIMEOUT, $apiKey);
        } catch (RefundException $e) {
            $this->khipuLogger->warning(
                'Conectar: no se pudo consultar los medios de pago',
                ['merchant_id' => $merchantId, 'http_code' => $e->getHttpCode(), 'error' => $e->getMessage()]
            );
            throw new LocalizedException(
                __('No pudimos consultar los medios de pago en Khipu: %1', $e->getMessage())
            );
        }

        // Modo inicial de la fila de la simplificada: con el campo embebido ya
        // retirado del admin, solo un '0' guardado antes significa que el comercio
        // tenía el embebido apagado. Las filas nuevas de QR parten embebidas siempre
        // (ver MethodsTableMerger::merge).
        $embebido = $this->scopeConfig->getValue(self::EMBEDDED_PATH);
        $modoInicial = $embebido !== null && (string)$embebido === '0' ? 'redirect' : 'embedded';

        $tabla = $this->merger->merge(
            $this->methodsTable->get(),
            $deKhipu,
            $merchantId,
            gmdate(\DATE_ATOM),
            $modoInicial
        );

        if ($apiKeyNueva) {
            $this->configWriter->save(self::API_KEY_PATH, $apiKey, 'default', 0);
        }
        $this->configWriter->save('payment/simplified/merchant_id', $merchantId, 'default', 0);
        if ($secretNuevo) {
            $this->configWriter->save(self::SECRET_PATH, $secret, 'default', 0);
        }
        $this->methodsTable->save($tabla);
        $this->cacheTypeList->cleanType('config');

        return $tabla;
    }

    /**
     * Valor a usar y si es nuevo (hay que guardarlo). Enmascarado o vacío: el
     * guardado en default, que es donde guarda «Conectar».
     *
     * @return array{0:string,1:bool}
     */
    private function credencial(string $delFormulario, string $path): array
    {
        $valor = trim($delFormulario);
        if ($valor !== '' && !MaskedCredential::esEnmascarado($valor)) {
            return [$valor, true];
        }

        return [trim((string) $this->scopeConfig->getValue($path)), false];
    }
}
