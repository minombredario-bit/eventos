<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\Payment\RedsysService;
use App\Service\Payment\RedsysTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class RedsysRestTest extends TestCase
{
    public static function operations(): iterable
    {
        yield 'charge' => ['0', '0000', true];
        yield 'denied' => ['0', '0190', false];
        yield 'refund' => ['3', '0900', true];
        yield 'wrong refund code' => ['3', '0000', false];
        yield 'different amount' => ['3', '0900', false, 'amount'];
        yield 'different order' => ['0', '0000', false, 'order'];
        yield 'invalid signature' => ['0', '0000', false, 'signature'];
        yield 'timeout' => ['3', '0900', false, 'timeout'];
    }

    #[DataProvider('operations')]
    public function testOperation(string $type, string $code, bool $success, string $fault = ''): void
    {
        $key = random_bytes(24);
        $order = '1234ABCD';
        $url = 'https://example.invalid';
        $transport = $this->createMock(RedsysTransport::class);
        $transport->expects(self::once())->method('post')->with($url, self::callback(
            static function (string $body) use ($type, $order): bool {
                $request = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
                $params = json_decode(base64_decode($request['Ds_MerchantParameters']), true, flags: JSON_THROW_ON_ERROR);
                return $params['DS_MERCHANT_TRANSACTIONTYPE'] === $type
                    && $params['DS_MERCHANT_AMOUNT'] === '525'
                    && $params['DS_MERCHANT_ORDER'] === $order;
            }
        ))->willReturnCallback(static function () use ($key, $order, $type, $code, $fault): string {
            if ($fault === 'timeout') {
                throw new \RuntimeException('timeout');
            }
            $reference = $fault === 'order' ? '1234EFGH' : $order;
            $payload = base64_encode(json_encode([
                'Ds_Order' => $reference, 'Ds_Amount' => $fault === 'amount' ? '526' : '525',
                'Ds_Currency' => '978', 'Ds_MerchantCode' => '000000000', 'Ds_Terminal' => '1',
                'Ds_Response' => $code, 'Ds_TransactionType' => $type,
                'Ds_Merchant_Identifier' => bin2hex(random_bytes(8)),
            ], JSON_THROW_ON_ERROR));
            $operationKey = openssl_encrypt($reference, 'des-ede3-cbc', $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, str_repeat("\0", 8));
            return json_encode([
                'Ds_SignatureVersion' => 'HMAC_SHA256_V1',
                'Ds_MerchantParameters' => $payload,
                'Ds_Signature' => $fault === 'signature' ? '' : base64_encode(hash_hmac('sha256', $payload, $operationKey, true)),
            ], JSON_THROW_ON_ERROR);
        });
        $service = new RedsysService('000000000', '001', base64_encode($key), $url, $url, new NullLogger(), $transport);
        $common = ['amountCents' => 525, 'currency' => '978'];
        $response = $type === '3'
            ? $service->refund($common + ['originalOrder' => $order, 'authorizationCode' => 'TEST'])
            : $service->chargeWithToken($common + [
                'order' => $order, 'description' => 'Test', 'clientIp' => '127.0.0.1',
                'cardToken' => bin2hex(random_bytes(8)), 'cofTransactionId' => $order,
            ]);

        self::assertSame($success, $response['success']);
        self::assertSame($fault === '' ? $code : null, $response['responseCode']);
        self::assertArrayNotHasKey('Ds_Merchant_Identifier', $response['rawResponse']);
    }
}
