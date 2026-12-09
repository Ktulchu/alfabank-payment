<?php

declare(strict_types=1);

namespace Ktulchu\AlfabankPayment;

use InvalidArgumentException;

final readonly class Money
{
    public int $minor;
    public string $currency;

    public function __construct(mixed $minor, mixed $currency)
    {
        if (!is_int($minor) || $minor < 0) {
            throw new InvalidArgumentException('Amount must be a non-negative integer in minor units.');
        }
        if (!Protocol::currency($currency)) {
            throw new InvalidArgumentException('Invalid numeric currency code.');
        }
        $this->minor = $minor;
        $this->currency = $currency;
    }
}
