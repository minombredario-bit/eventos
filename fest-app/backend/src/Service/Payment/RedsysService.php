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
        private readonly RedsysTransport $transport = new RedsysTransport(),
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
            $merchantParams['DS_MERCHANT_IDENTIFIER'] = 'REQUIRED';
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

        return $this->sendRest($merchantParams);
    }

    private function sendRest(array $merchantParams): array
    {
        $order = $merchantParams['DS_MERCHANT_ORDER'];
        $encoded = base64_encode(json_encode($merchantParams, JSON_THROW_ON_ERROR));
        $body = json_encode([
            'Ds_SignatureVersion' => 'HMAC_SHA256_V1',
            'Ds_MerchantParameters' => $encoded,
            'Ds_Signature' => $this->sign($encoded, $order),
        ], JSON_THROW_ON_ERROR);

        try {
            $raw = $this->transport->post($this->restUrl, $body);
            return $this->parseRestResponse(json_decode($raw, true, 32, JSON_THROW_ON_ERROR), $merchantParams);
        } catch (\Throwable) {
            $this->logger->warning('Redsys operation requires reconciliation', ['order' => $order]);
            return [
                'success' => false, 'responseCode' => null, 'authCode' => null,
                'errorMessage' => 'Resultado pendiente de conciliación', 'rawResponse' => [],
            ];
        }
    }

    public function validateNotification(string $merchantParameters, string $signature): bool
    {
        try {
            $decoded = $this->decodeNotificationParams($merchantParameters);
            $order = $decoded['Ds_Order'] ?? null;
            if (!is_string($order) || !preg_match('/^\d{4}[a-zA-Z0-9]{0,8}$/D', $order)) {
                return false;
            }
            $received = base64_decode(strtr($signature, '-_', '+/'), true);
            return is_string($received) && hash_equals($this->sign($merchantParameters, $order), base64_encode($received));
        } catch (\JsonException|\UnexpectedValueException) {
            return false;
        }
    }

    public function decodeNotificationParams(string $merchantParameters): array
    {
        $json = base64_decode(strtr($merchantParameters, '-_', '+/'), true);
        $data = $json === false ? null : json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($data) || array_is_list($data)) {
            throw new \UnexpectedValueException('Invalid Redsys payload');
        }
        return $data;
    }

    public function isSuccessResponse(string $responseCode): bool
    {
        return preg_match('/^00\d{2}$/D', $responseCode) === 1;
    }

    public function matchesOperation(array $data, string $order, int $amount, string $currency, string $type): bool
    {
        foreach (['Ds_Order', 'Ds_Amount', 'Ds_Currency', 'Ds_MerchantCode', 'Ds_Terminal', 'Ds_TransactionType', 'Ds_Response'] as $name) {
            if (!isset($data[$name]) || !(is_string($data[$name]) || is_int($data[$name]))) {
                return false;
            }
        }
        return $data['Ds_Order'] === $order
            && $amount > 0 && preg_match('/^\d{1,12}$/D', (string) $data['Ds_Amount'])
            && (int) $data['Ds_Amount'] === $amount
            && (string) $data['Ds_Currency'] === $currency
            && (string) $data['Ds_MerchantCode'] === $this->merchantCode
            && preg_match('/^\d{1,3}$/D', (string) $data['Ds_Terminal'])
            && (int) $data['Ds_Terminal'] === (int) $this->merchantTerminal
            && (string) $data['Ds_TransactionType'] === $type
            && preg_match('/^\d{4}$/D', (string) $data['Ds_Response']);
    }

    public function refund(array $params): array
    {
        $merchantParams = [
            'DS_MERCHANT_AMOUNT' => (string) $params['amountCents'],
            'DS_MERCHANT_ORDER' => $params['originalOrder'],
            'DS_MERCHANT_MERCHANTCODE' => $this->merchantCode,
            'DS_MERCHANT_CURRENCY' => $params['currency'],
            'DS_MERCHANT_TRANSACTIONTYPE' => '3',
            'DS_MERCHANT_TERMINAL' => $this->merchantTerminal,
            'DS_MERCHANT_AUTHORISATIONCODE' => $params['authorizationCode'],
            'DS_MERCHANT_PRODUCTDESCRIPTION' => mb_substr($params['description'] ?? 'Devolución', 0, 125, self::ENCODE_UTF8),
        ];
        return $this->sendRest($merchantParams) + ['refundOrder' => $params['originalOrder']];
    }

    public function getEndpointUrl(): string
    {
        return $this->endpointUrl;
    }

    private function sign(string $merchantParameters, string $order): string
    {
        $key = base64_decode($this->secretKey, true);
        if ($key === false || strlen($key) !== 24) {
            throw new \RuntimeException('Invalid Redsys configuration');
        }
        $padded = str_pad($order, (int) ceil(strlen($order) / 8) * 8, "\0");
        $diversified = openssl_encrypt($padded, 'des-ede3-cbc', $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, str_repeat("\0", 8));
        if ($diversified === false) {
            throw new \RuntimeException('Redsys key diversification failed');
        }
        return base64_encode(hash_hmac('sha256', $merchantParameters, $diversified, true));
    }

    private function parseRestResponse(array $response, array $request): array
    {
        $params = $response['Ds_MerchantParameters'] ?? '';
        if (($response['Ds_SignatureVersion'] ?? '') !== 'HMAC_SHA256_V1'
            || !$this->validateNotification($params, $response['Ds_Signature'] ?? '')) {
            throw new \UnexpectedValueException('Invalid Redsys signature');
        }

        $data = $this->decodeNotificationParams($params);
        $type = $request['DS_MERCHANT_TRANSACTIONTYPE'];
        if (!$this->matchesOperation($data, $request['DS_MERCHANT_ORDER'], (int) $request['DS_MERCHANT_AMOUNT'], $request['DS_MERCHANT_CURRENCY'], $type)) {
            throw new \UnexpectedValueException('Mismatched Redsys operation');
        }
        $code = (string) $data['Ds_Response'];
        $success = $type === '3' ? $code === '0900' : $this->isSuccessResponse($code);
        return [
            'success' => $success,
            'responseCode' => $code,
            'authCode' => (string) ($data['Ds_AuthorisationCode'] ?? ''),
            'errorMessage' => $success ? null : "Redsys code: {$code}",
            'rawResponse' => array_intersect_key($data, array_flip(['Ds_Order','Ds_Amount','Ds_Currency','Ds_Response','Ds_TransactionType'])),
        ];
    }
}
