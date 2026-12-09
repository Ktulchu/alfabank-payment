<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\HttpFactory;
use Ktulchu\AlfabankPayment\ClientConfig;
use Ktulchu\AlfabankPayment\Money;
use Ktulchu\AlfabankPayment\PaymentClient;
use Ktulchu\AlfabankPayment\RegisterPayment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;

final class ValidationTest extends TestCase
{
    #[DataProvider('invalidMoney')]
    public function testInvalidMoney(mixed $minor, mixed $currency): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Money($minor, $currency);
    }

    public static function invalidMoney(): iterable
    {
        yield [-1, '810'];
        yield [1.0, '810'];
        yield ['100', '810'];
        yield [true, '810'];
        yield [100, 810];
        yield [100, '000'];
        yield [100, '999'];
        yield [100, 'RUB'];
        yield [100, '81'];
    }

    #[DataProvider('invalidRegistration')]
    public function testInvalidRegistration(string $number, int $amount, string $returnUrl): void
    {
        $this->expectException(InvalidArgumentException::class);
        new RegisterPayment($number, new Money($amount, '810'), $returnUrl);
    }

    public static function invalidRegistration(): iterable
    {
        yield ['', 100, 'https://shop.invalid/return'];
        yield [str_repeat('a', 37), 100, 'https://shop.invalid/return'];
        yield ["a\nb", 100, 'https://shop.invalid/return'];
        yield ['valid', 0, 'https://shop.invalid/return'];
        yield ['valid', 1000000000000, 'https://shop.invalid/return'];
        yield ['valid', 100, 'http://shop.invalid/return'];
        yield ['valid', 100, 'https://user@shop.invalid/return'];
    }

    #[DataProvider('invalidBases')]
    public function testInvalidBaseUrl(string $base): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ClientConfig($base, 'synthetic-user', 'synthetic-secret');
    }

    public static function invalidBases(): iterable
    {
        yield ['http://gateway.invalid/'];
        yield ['https://user:password@gateway.invalid/'];
        yield ['https://gateway.invalid/?token=secret'];
        yield ['https://gateway.invalid/#fragment'];
    }

    public function testRejectsInvalidBankOrderIdBeforeNetwork(): void
    {
        $factory = new HttpFactory();
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::never())->method('sendRequest');
        $config = new ClientConfig('https://gateway.invalid/', 'synthetic-user', 'synthetic-secret');
        $client = new PaymentClient($http, $factory, $factory, $config);

        $this->expectException(InvalidArgumentException::class);
        $client->extendedStatus('not-a-bank-id');
    }

    public function testDebugOutputHidesConfigCredentials(): void
    {
        $config = new ClientConfig('https://gateway.invalid/', 'synthetic-user', 'synthetic-secret');
        ob_start();
        try {
            var_dump($config);
            $dump = ob_get_contents();
        } finally {
            ob_end_clean();
        }

        self::assertStringNotContainsString('synthetic-secret', $dump);
        self::assertStringNotContainsString('synthetic-user', $dump);
    }
}
