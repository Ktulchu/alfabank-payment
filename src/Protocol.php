<?php

declare(strict_types=1);

namespace Ktulchu\AlfabankPayment;

use InvalidArgumentException;

/** @internal */
final class Protocol
{
    public static function merchantOrderNumber(mixed $value): bool
    {
        return is_string($value) && trim($value) !== ''
            && preg_match('/\A[\x20-\x7e]{1,36}\z/D', $value) === 1;
    }

    public static function bankOrderId(mixed $value): bool
    {
        return is_string($value) && $value !== '00000000-0000-0000-0000-000000000000'
            && preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/iD', $value) === 1;
    }

    public static function currency(mixed $value): bool
    {
        return is_string($value) && $value !== '000' && $value !== '999'
            && preg_match('/\A[0-9]{3}\z/D', $value) === 1;
    }

    public static function httpsUrl(#[\SensitiveParameter] string $url): array
    {
        if (str_contains($url, '\\') || preg_match('/[\x00-\x20\x7f]/', $url)
            || filter_var($url, FILTER_VALIDATE_URL) === false
        ) {
            throw new InvalidArgumentException('Invalid HTTPS URL.');
        }

        $parts = parse_url($url);
        if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https'
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['fragment']) || ($parts['port'] ?? 443) < 1
        ) {
            throw new InvalidArgumentException('Invalid HTTPS URL.');
        }

        return $parts;
    }

    public static function integer(#[\SensitiveParameter] mixed $value, bool $signed = false): int
    {
        if (is_int($value) && ($signed || $value >= 0)) {
            return $value;
        }

        if (is_string($value) && preg_match($signed ? '/\A-?[0-9]+\z/D' : '/\A[0-9]+\z/D', $value)) {
            $negative = $value[0] === '-';
            $digits = ltrim($negative ? substr($value, 1) : $value, '0');
            $normalized = $digits === '' ? '0' : ($negative ? '-' : '') . $digits;
            $result = filter_var($normalized, FILTER_VALIDATE_INT);
            if ($result !== false) {
                return $result;
            }
        }

        throw new PaymentException(ErrorKind::InvalidResponse);
    }
}
