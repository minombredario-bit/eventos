<?php

declare(strict_types=1);

namespace App\Service\Payment;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Servicio de bajo nivel para construir y validar mensajes Redsys.
 *
 * Implementa:
 * - HMAC-SHA256 con clave diversificada por número de pedido
 * - Construcción del formulario de redirección (TPV Hosted)
 * - Construcción de petición REST para MIT/COF (pago por referencia)
 * - Validación de firma en notificaciones/respuestas
 *
 * Documentación Redsys:
 * https://pagosonline.redsys.es/conexion-basica.html
 */
final class RedsysService
{
    private const ENCODE_UTF8 = 'UTF-8';

    public function __construct(
        #[Autowire('%app.redsys.merchant_code%')]
        private readonly string $merchantCode,
        #[Autowire('%app.redsys.merchant_terminal%')]
        private readonly string $merchantTerminal,
        #[Autowire('%app.redsys.secret_key%')]
        private readonly string $secretKey,
        #[Autowire('%app.redsys.endpoint_url%')]
        private readonly string $endpointUrl,
        #[Autowire('%app.redsys.rest_url%')]
        private readonly string $restUrl,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Construye los parámetros para el formulario de redirección al TPV de Redsys.
     *
     * @param array{
     *   order: string,
     *   amountCents: int,
     *   currency: string,
     *   description: string,
     *   urlOk: string,
     *   urlKo: string,
     *   urlNotification: string,
     *   clientIp: string,
     *   requestToken?: bool,
     *   cofTransactionId?: string|null,
     * } $params
     *
     * @return array{Ds_SignatureVersion: string, Ds_MerchantParameters: string, Ds_Signature: string}
     */
    public function buildRedirectParams(array $params): array
    {
        $merchantParams = [
            'DS_MERCHANT_AMOUNT'           => (string) $params['amountCents'],
            'DS_MERCHANT_ORDER'            => $params['order'],
            'DS_MERCHANT_MERCHANTCODE'     => $this->merchantCode,
            'DS_MERCHANT_CURRENCY'         => $params['currency'],
            'DS_MERCHANT_TRANSACTIONTYPE'  => '0', // Autorización
            'DS_MERCHANT_TERMINAL'         => $this->merchantTerminal,
            'DS_MERCHANT_MERCHANTURL'      => $params['urlNotification'],
            'DS_MERCHANT_URLOK'            => $params['urlOk'],
            'DS_MERCHANT_URLKO'            => $params['urlKo'],
            'DS_MERCHANT_PRODUCTDESCRIPTION' => mb_substr($params['description'], 0, 125, self::ENCODE_UTF8),
            'DS_MERCHANT_CLIENTIP'         => $params['clientIp'],
        ];

        // Tokenización: solicitar que Redsys guarde la tarjeta y devuelva referencia
        if (!empty($params['requestToken'])) {
            $merchantParams['DS_MERCHANT_COF_INI']  = 'S'; // S = inicio de serie COF
            $merchantParams['DS_MERCHANT_COF_TYPE'] = 'R'; // R = Recurring (recurrente)
        }

        // COF: si ya tenemos ID de serie (raro en redirect, pero posible en reinscripción)
        if (!empty($params['cofTransactionId'])) {
            $merchantParams['DS_MERCHANT_COF_TXNID'] = $params['cofTransactionId'];
        }

        $encodedParams = base64_encode(json_encode($merchantParams, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $signature = $this->sign($encodedParams, $params['order']);

        return [
            'Ds_SignatureVersion'   => 'HMAC_SHA256_V1',
            'Ds_MerchantParameters' => $encodedParams,
            'Ds_Signature'          => $signature,
        ];
    }

    /**
     * Envía una petición MIT (Merchant Initiated Transaction) a Redsys via REST.
     * Usa el token/referencia guardado del primer pago.
     *
     * @param array{
     *   order: string,
     *   amountCents: int,
     *   currency: string,
     *   description: string,
     *   cardToken: string,
     *   cofTransactionId: string,
     *   clientIp: string,
     * } $params
     *
     * @return array{success: bool, responseCode: string|null, authCode: string|null, errorMessage: string|null, rawResponse: array}
     */
    public function chargeWithToken(array $params): array
    {
        $merchantParams = [
            'DS_MERCHANT_AMOUNT'            => (string) $params['amountCents'],
            'DS_MERCHANT_ORDER'             => $params['order'],
            'DS_MERCHANT_MERCHANTCODE'      => $this->merchantCode,
            'DS_MERCHANT_CURRENCY'          => $params['currency'],
            'DS_MERCHANT_TRANSACTIONTYPE'   => '0',
            'DS_MERCHANT_TERMINAL'          => $this->merchantTerminal,
            'DS_MERCHANT_PRODUCTDESCRIPTION' => mb_substr($params['description'], 0, 125, self::ENCODE_UTF8),
            'DS_MERCHANT_IDENTIFIER'        => $params['cardToken'],     // Token de tarjeta
            'DS_MERCHANT_COF_INI'           => 'N',                      // N = no es la primera transacción
            'DS_MERCHANT_COF_TYPE'          => 'R',
            'DS_MERCHANT_COF_TXNID'         => $params['cofTransactionId'],
            'DS_MERCHANT_DIRECTPAYMENT'     => 'true',
            'DS_MERCHANT_CLIENTIP'          => $params['clientIp'],
        ];

        $encodedParams = base64_encode(json_encode($merchantParams, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $signature = $this->sign($encodedParams, $params['order']);

        $body = json_encode([
            'DS_SIGNATUREVERSION'   => 'HMAC_SHA256_V1',
            'DS_MERCHANTPARAMETERS' => $encodedParams,
            'DS_SIGNATURE'          => $signature,
        ], JSON_THROW_ON_ERROR);

        try {
            $ch = curl_init($this->restUrl);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $body,
                CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
                CURLOPT_TIMEOUT        => 30,
            ]);

            $rawBody = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);

            if ($rawBody === false || $curlError) {
                throw new \RuntimeException('cURL error: ' . $curlError);
            }

            $response = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
            return $this->parseRestResponse($response, $params['order']);

        } catch (\Throwable $e) {
            $this->logger->error('Redsys REST request failed', [
                'order' => $params['order'],
                'error' => $e->getMessage(),
            ]);

            return [
                'success'      => false,
                'responseCode' => null,
                'authCode'     => null,
                'errorMessage' => $e->getMessage(),
                'rawResponse'  => [],
            ];
        }
    }

    /**
     * Valida la firma de una notificación/respuesta recibida de Redsys.
     * Siempre validar ANTES de procesar cualquier dato de la notificación.
     */
    public function validateNotification(string $merchantParameters, string $signature): bool
    {
        // Extraer el número de pedido de los parámetros
        $decoded = json_decode(base64_decode($merchantParameters), true);
        $order   = $decoded['Ds_Order'] ?? $decoded['DS_MERCHANT_ORDER'] ?? '';

        if (empty($order)) {
            $this->logger->warning('Redsys notification missing order number');
            return false;
        }

        $expectedSignature = $this->sign($merchantParameters, $order);

        // Comparación en tiempo constante para evitar timing attacks
        return hash_equals(
            base64_encode(hash_hmac('sha256', $merchantParameters, $this->diversifyKey($order), true)),
            base64_decode($signature . str_repeat('=', (4 - strlen($signature) % 4) % 4))
        );
    }

    /**
     * Decodifica los parámetros de una notificación Redsys.
     */
    public function decodeNotificationParams(string $merchantParameters): array
    {
        $decoded = base64_decode($merchantParameters);
        return json_decode($decoded, true, 512, JSON_THROW_ON_ERROR) ?? [];
    }

    /**
     * Determina si una respuesta de Redsys indica éxito.
     * Códigos de respuesta: 0000–0099 = autorizado. El resto = denegado/error.
     */
    public function isSuccessResponse(string $responseCode): bool
    {
        $code = (int) $responseCode;
        return $code >= 0 && $code <= 99;
    }

    public function getEndpointUrl(): string
    {
        return $this->endpointUrl;
    }

    // -------------------------------------------------------------------------
    // Implementación de firma HMAC-SHA256 con clave diversificada
    // -------------------------------------------------------------------------

    private function sign(string $merchantParameters, string $order): string
    {
        $key = $this->diversifyKey($order);
        return base64_encode(hash_hmac('sha256', $merchantParameters, $key, true));
    }

    /**
     * Diversifica la clave secreta con el número de pedido usando 3DES.
     * Esto es lo que Redsys llama "clave diversificada por pedido".
     */
    private function diversifyKey(string $order): string
    {
        $key    = base64_decode($this->secretKey);
        $order  = str_pad($order, 8, "\0"); // Redsys: padding a 8 bytes

        $cipher = 'des-ede3-cbc';
        $iv     = str_repeat("\0", 8);

        $diversified = openssl_encrypt(
            $order,
            $cipher,
            $key,
            OPENSSL_RAW_DATA,
            $iv,
        );

        if ($diversified === false) {
            throw new \RuntimeException('Redsys key diversification failed: ' . openssl_error_string());
        }

        return $diversified;
    }

    private function parseRestResponse(array $response, string $order): array
    {
        // Validar firma de la respuesta REST
        $params    = $response['Ds_MerchantParameters'] ?? '';
        $signature = $response['Ds_Signature'] ?? '';

        if ($params && $signature && !$this->validateNotification($params, $signature)) {
            $this->logger->error('Redsys REST response signature invalid', ['order' => $order]);
            return [
                'success'      => false,
                'responseCode' => null,
                'authCode'     => null,
                'errorMessage' => 'Firma de respuesta inválida',
                'rawResponse'  => $response,
            ];
        }

        $decoded      = $params ? $this->decodeNotificationParams($params) : $response;
        $responseCode = (string) ($decoded['Ds_Response'] ?? $decoded['DS_RESPONSE'] ?? '9999');
        $authCode     = (string) ($decoded['Ds_AuthorisationCode'] ?? '');
        $success      = $this->isSuccessResponse($responseCode);

        $this->logger->info('Redsys REST response', [
            'order'        => $order,
            'responseCode' => $responseCode,
            'success'      => $success,
        ]);

        return [
            'success'      => $success,
            'responseCode' => $responseCode,
            'authCode'     => $authCode,
            'errorMessage' => $success ? null : "Redsys code: {$responseCode}",
            'rawResponse'  => $decoded,
        ];
    }
}
