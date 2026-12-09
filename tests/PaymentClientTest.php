<?php

declare(strict_types=1);

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Ktulchu\AlfabankPayment\ClientConfig;
use Ktulchu\AlfabankPayment\ErrorKind;
use Ktulchu\AlfabankPayment\Money;
use Ktulchu\AlfabankPayment\PaymentClient;
use Ktulchu\AlfabankPayment\PaymentException;
use Ktulchu\AlfabankPayment\PaymentState;
use Ktulchu\AlfabankPayment\RegisterPayment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;

final class PaymentClientTest extends TestCase
{
    private const ID = '0ad28b30-5b26-469a-97ec-dddd91fde0a1';
    private const SECRET = 'SYNTH&+@password';
    private const ORDER = 'shop &+1';

    private ?RequestInterface $sentRequest = null;
    private string $expectedMethod;
    private array $expectedFields;

    protected function tearDown(): void
    {
        self::assertNotNull($this->sentRequest);
        $request = $this->sentRequest;
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://gateway.invalid/rest/' . $this->expectedMethod, (string) $request->getUri());
        self::assertSame('application/x-www-form-urlencoded', $request->getHeaderLine('Content-Type'));
        self::assertSame('application/json', $request->getHeaderLine('Accept'));
        $body = (string) $request->getBody();
        self::assertStringContainsString('password=SYNTH%26%2B%40password', $body);
        parse_str($body, $actual);
        self::assertSame(
            ['userName' => 'synthetic-api', 'password' => self::SECRET] + $this->expectedFields,
            $actual
        );
    }

    public function testRegistersOneStagePaymentWithEncodedForm(): void
    {
        $url = 'https://form.invalid/payment?mdOrder=' . self::ID;
        $payment = new RegisterPayment(
            self::ORDER,
            new Money(70005, '036'),
            'https://shop.invalid/return?q=a+b',
            'https://shop.invalid/fail',
            1200,
        );
        $client = $this->client($this->json(['orderId' => strtoupper(self::ID), 'formUrl' => $url]), 'register.do', [
            'orderNumber' => self::ORDER,
            'amount' => '70005',
            'currency' => '036',
            'returnUrl' => $payment->returnUrl,
            'failUrl' => $payment->failUrl,
            'sessionTimeoutSecs' => '1200',
        ]);

        $result = $client->register($payment);

        self::assertSame(self::ID, $result->bankOrderId);
        self::assertSame($url, $result->formUrl);
    }

    #[DataProvider('registrationFailures')]
    public function testRegistrationClassifiesFailureAndDoesNotRetry(
        Response|Closure $response,
        ErrorKind $kind,
        ?ErrorKind $reason,
        ?int $bankCode = null,
        ?int $httpStatus = null,
    ): void {
        $client = $this->client($response, 'register.do', [
            'orderNumber' => self::ORDER, 'amount' => '100', 'currency' => '810',
            'returnUrl' => 'https://shop.invalid/return',
        ]);
        $error = $this->paymentError(static fn () => $client->register(self::payment()));

        self::assertSame($kind, $error->kind);
        self::assertSame($reason, $error->reason);
        self::assertSame($bankCode, $error->bankCode);
        self::assertSame($httpStatus, $error->httpStatus);
        self::assertNull($error->getPrevious());
        self::assertStringNotContainsString(self::SECRET, (string) $error);
    }

    public static function registrationFailures(): iterable
    {
        yield 'definitive rejection' => [
            self::json(['errorCode' => '3', 'errorMessage' => self::SECRET]),
            ErrorKind::BankRejected, null, 3,
        ];
        yield 'same number may have been accepted' => [
            self::json(['errorCode' => '1']), ErrorKind::RegistrationUncertain, ErrorKind::BankError, 1,
        ];
        yield 'authorization or invalid parameters' => [
            self::json(['errorCode' => 5]), ErrorKind::RegistrationUncertain, ErrorKind::AuthorizationOrParameters, 5,
        ];
        yield 'bank system error' => [
            self::json(['errorCode' => 7]), ErrorKind::RegistrationUncertain, ErrorKind::BankError, 7,
        ];
        yield 'unrecognized bank error' => [
            self::json(['errorCode' => 123]), ErrorKind::RegistrationUncertain, ErrorKind::BankError, 123,
        ];
        yield 'conflicting rejection' => [
            self::json(['errorCode' => 4, 'orderId' => self::ID]), ErrorKind::RegistrationUncertain,
            ErrorKind::InvalidResponse, 4,
        ];
        yield 'response lost after send' => [
            static fn (RequestInterface $r) => throw new ConnectException(self::SECRET, $r),
            ErrorKind::RegistrationUncertain, ErrorKind::Transport,
        ];
        yield 'timeout after send' => [
            static fn (RequestInterface $r) => throw new ConnectException(self::SECRET, $r, null, ['errno' => 28]),
            ErrorKind::RegistrationUncertain, ErrorKind::Timeout,
        ];
        yield 'http 503' => [
            new Response(503, [], self::SECRET), ErrorKind::RegistrationUncertain, ErrorKind::Http, null, 503,
        ];
        yield 'http 403' => [
            new Response(403, [], self::SECRET), ErrorKind::RegistrationUncertain, ErrorKind::Authorization, null, 403,
        ];
        yield 'redirect is not followed' => [
            new Response(302, ['Location' => 'http://unexpected.invalid/']), ErrorKind::RegistrationUncertain,
            ErrorKind::Http, null, 302,
        ];
        yield 'empty response' => [new Response(204), ErrorKind::RegistrationUncertain, ErrorKind::InvalidResponse];
        yield 'invalid json' => [
            new Response(200, [], '{"' . self::SECRET), ErrorKind::RegistrationUncertain, ErrorKind::InvalidResponse,
        ];
        yield 'missing form' => [
            self::json(['orderId' => self::ID]), ErrorKind::RegistrationUncertain, ErrorKind::InvalidResponse,
        ];
        foreach ([
            'unexpected form host' => 'https://form.invalid.other.invalid/',
            'cleartext form' => 'http://form.invalid/',
            'userinfo in form URL' => 'https://user@form.invalid/',
            'unexpected form port' => 'https://form.invalid:8443/',
        ] as $name => $url) {
            yield $name => [
                self::json(['orderId' => self::ID, 'formUrl' => $url]),
                ErrorKind::RegistrationUncertain, ErrorKind::InvalidResponse,
            ];
        }
    }

    public function testReadsPaidLegacyStatusUsingDocumentedCase(): void
    {
        $response = self::json([
            'OrderNumber' => self::ORDER, 'OrderStatus' => '2', 'Amount' => '0000100',
            'currency' => 36, 'ErrorCode' => '0', 'cardholderName' => 'SENSITIVE-MARKER',
        ]);
        $status = $this->client($response, 'getOrderStatus.do', ['orderId' => self::ID])->status(strtoupper(self::ID));

        self::assertSame(PaymentState::Paid, $status->state());
        self::assertSame(self::ID, $status->bankOrderId);
        self::assertSame(self::ORDER, $status->orderNumber);
        self::assertSame(100, $status->amountMinor);
        self::assertSame('036', $status->currency);
        self::assertStringNotContainsString('SENSITIVE-MARKER', serialize($status));
    }

    public function testFindsByMerchantNumberAndRecoversBankIdWhenPresent(): void
    {
        $payload = self::statusPayload() + [
            'attributes' => [(object) ['name' => 'mdOrder', 'value' => self::ID]],
            'paymentAmountInfo' => ['depositedAmount' => '100', 'refundedAmount' => 0],
        ];
        $client = $this->client(self::json($payload), 'getOrderStatusExtended.do', ['orderNumber' => self::ORDER]);
        $status = $client->findByOrderNumber(self::ORDER);

        self::assertSame(self::ID, $status->bankOrderId);
        self::assertSame(PaymentState::Paid, $status->state());
        self::assertSame(0, $status->actionCode);
        self::assertSame(100, $status->depositedAmountMinor);
        self::assertSame(0, $status->refundedAmountMinor);
    }

    public function testFindingUnpaidOrderWithoutMdOrderDoesNotRecoverBankId(): void
    {
        $payload = array_replace(self::statusPayload(), ['orderStatus' => 0, 'actionCode' => '-100']);
        unset($payload['currency']);
        $payload['orderId'] = self::ID; // Undocumented top-level field is not recovery evidence.
        $client = $this->client(self::json($payload), 'getOrderStatusExtended.do', ['orderNumber' => self::ORDER]);
        $status = $client->findByOrderNumber(self::ORDER);

        self::assertNull($status->bankOrderId);
        self::assertNull($status->currency);
        self::assertSame(-100, $status->actionCode);
        self::assertSame(PaymentState::Unpaid, $status->state());
    }

    public function testExtendedStatusPreservesUnknownNumericStatus(): void
    {
        $payload = array_replace(self::statusPayload(), ['orderStatus' => '91', 'actionCode' => -2007]);
        $client = $this->client(self::json($payload), 'getOrderStatusExtended.do', ['orderId' => self::ID]);
        $status = $client->extendedStatus(self::ID);

        self::assertSame(91, $status->statusCode);
        self::assertNull($status->state());
        self::assertSame(-2007, $status->actionCode);
        self::assertSame(self::ID, $status->bankOrderId);
    }

    #[DataProvider('statusFailures')]
    public function testReadErrorsRemainDistinct(
        Response|Closure $response,
        ErrorKind $kind,
        ?int $bankCode = null,
        ?int $httpStatus = null,
    ): void {
        $client = $this->client($response, 'getOrderStatusExtended.do', ['orderNumber' => self::ORDER]);
        $error = $this->paymentError(static fn () => $client->findByOrderNumber(self::ORDER));

        self::assertSame($kind, $error->kind);
        self::assertSame($bankCode, $error->bankCode);
        self::assertSame($httpStatus, $error->httpStatus);
        self::assertNull($error->getPrevious());
        self::assertStringNotContainsString(self::SECRET, (string) $error);
    }

    public static function statusFailures(): iterable
    {
        yield 'not found' => [self::json(['errorCode' => '6']), ErrorKind::NotFound, 6];
        yield 'authentication rejected' => [self::json(['errorCode' => 5]), ErrorKind::Authorization, 5];
        yield 'bank error' => [self::json(['errorCode' => 7]), ErrorKind::BankError, 7];
        yield 'HTTP 502' => [new Response(502), ErrorKind::Http, null, 502];
        yield 'HTTP 401' => [new Response(401), ErrorKind::Authorization, null, 401];
        yield 'oversized body' => [new Response(200, [], str_repeat('x', 2 * 1024 * 1024 + 1)), ErrorKind::InvalidResponse];
        yield 'JSON list' => [new Response(200, [], '[{}]'), ErrorKind::InvalidResponse];
        yield 'incorrect status type' => [
            self::json(array_replace(self::statusPayload(), ['orderStatus' => true])), ErrorKind::InvalidResponse,
        ];
        yield 'unexpected merchant order' => [
            self::json(array_replace(self::statusPayload(), ['orderNumber' => 'other'])), ErrorKind::InvalidResponse,
        ];
        yield 'duplicate bank identifier' => [
            self::json(self::statusPayload() + ['attributes' => array_fill(0, 2, ['name' => 'mdOrder', 'value' => self::ID])]),
            ErrorKind::InvalidResponse,
        ];
        yield 'malformed bank identifier' => [
            self::json(self::statusPayload() + ['attributes' => [['name' => 'mdOrder', 'value' => self::SECRET]]]),
            ErrorKind::InvalidResponse,
        ];
        yield 'overflow' => [
            self::json(array_replace(self::statusPayload(), ['amount' => '99999999999999999999'])),
            ErrorKind::InvalidResponse,
        ];
        yield 'decimal minor units' => [
            self::json(array_replace(self::statusPayload(), ['amount' => 1.5])), ErrorKind::InvalidResponse,
        ];
        yield 'invalid currency' => [
            self::json(array_replace(self::statusPayload(), ['currency' => 'RUB'])), ErrorKind::InvalidResponse,
        ];
        yield 'network' => [
            static fn (RequestInterface $r) => throw new ConnectException(self::SECRET, $r),
            ErrorKind::Transport,
        ];
        yield 'timeout' => [
            static fn (RequestInterface $r) => throw new ConnectException(self::SECRET, $r, null, ['errno' => 28]),
            ErrorKind::Timeout,
        ];
    }

    public function testConflictingBankIdCannotBeUsed(): void
    {
        $payload = self::statusPayload() + ['attributes' => [
            ['name' => 'mdOrder', 'value' => '0ad28b30-5b26-469a-97ec-dddd91fde0a2'],
        ]];
        $client = $this->client(self::json($payload), 'getOrderStatusExtended.do', ['orderId' => self::ID]);

        self::assertSame(ErrorKind::InvalidResponse, $this->paymentError(fn () => $client->extendedStatus(self::ID))->kind);
    }

    private function client(Response|Closure $response, string $method, array $fields): PaymentClient
    {
        $this->expectedMethod = $method;
        $this->expectedFields = $fields;
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::once())->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request) use ($response): Response {
                $this->sentRequest = $request;
                return $response instanceof Closure ? $response($request) : $response;
            }
        );
        $factory = new HttpFactory();
        $config = new ClientConfig('https://gateway.invalid/rest', 'synthetic-api', self::SECRET, ['form.invalid']);
        return new PaymentClient(
            $http,
            $factory,
            $factory,
            $config,
            static fn (NetworkExceptionInterface $error): bool =>
                $error instanceof ConnectException && ($error->getHandlerContext()['errno'] ?? null) === 28,
        );
    }

    private static function statusPayload(): array
    {
        return ['orderNumber' => self::ORDER, 'orderStatus' => '2', 'amount' => 100, 'currency' => '810', 'actionCode' => 0];
    }

    private static function payment(): RegisterPayment
    {
        return new RegisterPayment(self::ORDER, new Money(100, '810'), 'https://shop.invalid/return');
    }

    private static function json(array $data): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR));
    }

    private function paymentError(Closure $operation): PaymentException
    {
        try {
            $operation();
        } catch (PaymentException $error) {
            return $error;
        }
        self::fail('Expected a payment exception.');
    }
}
