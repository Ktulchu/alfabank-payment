<?php

declare(strict_types=1);

namespace Ktulchu\AlfabankPayment;

use Closure;
use InvalidArgumentException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use stdClass;
use Throwable;

final class PaymentClient
{
    private const MAX_RESPONSE_BYTES = 2 * 1024 * 1024;

    /** @param (Closure(NetworkExceptionInterface): bool)|null $isTimeout */
    public function __construct(
        private readonly ClientInterface $http,
        private readonly RequestFactoryInterface $requests,
        private readonly StreamFactoryInterface $streams,
        private readonly ClientConfig $config,
        private readonly ?Closure $isTimeout = null,
    ) {
    }

    public function register(#[\SensitiveParameter] RegisterPayment $payment): RegisteredPayment
    {
        if (!$this->config->canRegister()) {
            throw new InvalidArgumentException('Configure the expected payment form hosts before registration.');
        }

        $fields = array_filter([
            'orderNumber' => $payment->orderNumber,
            'amount' => $payment->amount->minor,
            'currency' => $payment->amount->currency,
            'returnUrl' => $payment->returnUrl,
            'failUrl' => $payment->failUrl,
            'sessionTimeoutSecs' => $payment->sessionTimeoutSecs,
        ], static fn ($value) => $value !== null);

        try {
            $data = $this->post('register.do', $fields);
            $code = self::errorCode($data, 'errorCode');
            if ($code !== 0) {
                if (property_exists($data, 'orderId') || property_exists($data, 'formUrl')) {
                    throw new PaymentException(ErrorKind::InvalidResponse, bankCode: $code);
                }
                $kind = match ($code) {
                    3, 4 => ErrorKind::BankRejected,
                    5 => ErrorKind::AuthorizationOrParameters,
                    default => ErrorKind::BankError,
                };
                throw new PaymentException($kind, bankCode: $code);
            }

            return $this->registrationResult($data);
        } catch (PaymentException $error) {
            if ($error->kind === ErrorKind::BankRejected) {
                throw $error;
            }

            // The request may already have reached the bank. Only read operations may follow.
            throw new PaymentException(
                ErrorKind::RegistrationUncertain,
                $error->bankCode,
                $error->httpStatus,
                $error->kind,
            );
        }
    }

    public function status(string $bankOrderId): PaymentStatus
    {
        $bankOrderId = self::validateBankOrderId($bankOrderId);
        $data = $this->post('getOrderStatus.do', ['orderId' => $bankOrderId]);
        self::assertStatusSuccess($data, 'ErrorCode');
        return new PaymentStatus(
            self::readOrderNumber($data->OrderNumber ?? null),
            $bankOrderId,
            Protocol::integer($data->OrderStatus ?? null),
            Protocol::integer($data->Amount ?? null),
            self::readCurrency($data),
        );
    }

    public function extendedStatus(string $bankOrderId): PaymentStatus
    {
        $bankOrderId = self::validateBankOrderId($bankOrderId);
        return $this->readExtendedStatus(['orderId' => $bankOrderId]);
    }

    public function findByOrderNumber(string $orderNumber): PaymentStatus
    {
        if (!Protocol::merchantOrderNumber($orderNumber)) {
            throw new InvalidArgumentException('Invalid merchant order number.');
        }

        return $this->readExtendedStatus(['orderNumber' => $orderNumber]);
    }

    private function registrationResult(#[\SensitiveParameter] stdClass $data): RegisteredPayment
    {
        $id = $data->orderId ?? null;
        $url = $data->formUrl ?? null;
        if (!Protocol::bankOrderId($id) || !is_string($url) || strlen($url) > 512) {
            throw new PaymentException(ErrorKind::InvalidResponse);
        }

        try {
            $parts = Protocol::httpsUrl($url);
        } catch (InvalidArgumentException) {
            throw new PaymentException(ErrorKind::InvalidResponse);
        }
        if (($parts['port'] ?? 443) !== 443 || !$this->config->acceptsFormHost($parts['host'])) {
            throw new PaymentException(ErrorKind::InvalidResponse);
        }

        return new RegisteredPayment(strtolower($id), $url);
    }

    private function readExtendedStatus(array $selector): PaymentStatus
    {
        $data = $this->post('getOrderStatusExtended.do', $selector);
        self::assertStatusSuccess($data, 'errorCode');

        $orderNumber = self::readOrderNumber($data->orderNumber ?? null);
        $bankId = self::readMdOrder($data);
        if ((isset($selector['orderNumber']) && $orderNumber !== $selector['orderNumber'])
            || (isset($selector['orderId']) && $bankId !== null && $bankId !== $selector['orderId'])
        ) {
            throw new PaymentException(ErrorKind::InvalidResponse);
        }

        $amountInfo = $data->paymentAmountInfo ?? new stdClass();
        if (!$amountInfo instanceof stdClass) {
            throw new PaymentException(ErrorKind::InvalidResponse);
        }

        return new PaymentStatus(
            $orderNumber,
            $bankId ?? $selector['orderId'] ?? null,
            Protocol::integer($data->orderStatus ?? null),
            Protocol::integer($data->amount ?? null),
            self::readCurrency($data),
            Protocol::integer($data->actionCode ?? null, signed: true),
            property_exists($amountInfo, 'depositedAmount') ? Protocol::integer($amountInfo->depositedAmount) : null,
            property_exists($amountInfo, 'refundedAmount') ? Protocol::integer($amountInfo->refundedAmount) : null,
        );
    }

    private function post(string $method, #[\SensitiveParameter] array $fields): stdClass
    {
        try {
            $body = http_build_query($this->config->credentials() + $fields, '', '&', PHP_QUERY_RFC3986);
            $request = $this->requests->createRequest('POST', $this->config->baseUrl . $method)
                ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
                ->withHeader('Accept', 'application/json')
                ->withBody($this->streams->createStream($body));
            $response = $this->http->sendRequest($request);
            $status = $response->getStatusCode();
        } catch (NetworkExceptionInterface $error) {
            throw new PaymentException($this->classifyNetworkError($error));
        } catch (Throwable) {
            throw new PaymentException(ErrorKind::Transport);
        }

        if ($status < 200 || $status >= 300) {
            $kind = in_array($status, [401, 403], true) ? ErrorKind::Authorization : ErrorKind::Http;
            throw new PaymentException($kind, httpStatus: $status);
        }

        $json = '';
        $chunk = null;
        try {
            $stream = $response->getBody();
            while (!$stream->eof() && strlen($json) <= self::MAX_RESPONSE_BYTES) {
                $chunk = $stream->read(8192);
                if ($chunk === '' && !$stream->eof()) {
                    break;
                }
                $json .= $chunk;
                $chunk = null;
            }
        } catch (Throwable) {
            throw new PaymentException(ErrorKind::Transport);
        }

        if (strlen($json) > self::MAX_RESPONSE_BYTES || $chunk === '') {
            throw new PaymentException(ErrorKind::InvalidResponse);
        }

        $data = json_decode($json, false, 32, JSON_BIGINT_AS_STRING);
        if (!$data instanceof stdClass) {
            throw new PaymentException(ErrorKind::InvalidResponse);
        }
        return $data;
    }

    private function classifyNetworkError(#[\SensitiveParameter] NetworkExceptionInterface $error): ErrorKind
    {
        try {
            if ($this->isTimeout !== null && ($this->isTimeout)($error)) {
                return ErrorKind::Timeout;
            }
        } catch (Throwable) {
            // A transport-specific classifier may fail. Its exception is not safe to expose.
        }
        return ErrorKind::Transport;
    }

    private static function validateBankOrderId(string $value): string
    {
        if (!Protocol::bankOrderId($value)) {
            throw new InvalidArgumentException('Invalid bank order identifier.');
        }
        return strtolower($value);
    }

    private static function readMdOrder(#[\SensitiveParameter] stdClass $data): ?string
    {
        if (!property_exists($data, 'attributes')) {
            return null;
        }
        if (!is_array($data->attributes)) {
            throw new PaymentException(ErrorKind::InvalidResponse);
        }

        $id = null;
        foreach ($data->attributes as $attribute) {
            if (($attribute->name ?? null) !== 'mdOrder') {
                continue;
            }
            $value = $attribute->value ?? null;
            if ($id !== null || !Protocol::bankOrderId($value)) {
                throw new PaymentException(ErrorKind::InvalidResponse);
            }
            $id = strtolower($value);
        }
        return $id;
    }

    private static function readOrderNumber(#[\SensitiveParameter] mixed $value): string
    {
        if (!Protocol::merchantOrderNumber($value)) {
            throw new PaymentException(ErrorKind::InvalidResponse);
        }
        return $value;
    }

    private static function readCurrency(#[\SensitiveParameter] stdClass $data): ?string
    {
        if (!property_exists($data, 'currency')) {
            return null;
        }

        $code = $data->currency;
        if (is_int($code) && $code > 0 && $code < 999) {
            $code = str_pad((string) $code, 3, '0', STR_PAD_LEFT);
        }
        if (!Protocol::currency($code)) {
            throw new PaymentException(ErrorKind::InvalidResponse);
        }
        return $code;
    }

    private static function errorCode(#[\SensitiveParameter] stdClass $data, string $field): int
    {
        return property_exists($data, $field) ? Protocol::integer($data->{$field}) : 0;
    }

    private static function assertStatusSuccess(#[\SensitiveParameter] stdClass $data, string $field): void
    {
        $code = self::errorCode($data, $field);
        if ($code !== 0) {
            $kind = match ($code) {
                2 => $field === 'ErrorCode' ? ErrorKind::BankRejected : ErrorKind::BankError,
                5 => $field === 'ErrorCode' ? ErrorKind::AuthorizationOrParameters : ErrorKind::Authorization,
                6 => ErrorKind::NotFound,
                default => ErrorKind::BankError,
            };
            throw new PaymentException($kind, bankCode: $code);
        }
    }
}
