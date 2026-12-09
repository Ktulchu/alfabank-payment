<?php

declare(strict_types=1);

namespace Ktulchu\AlfabankPayment;

final readonly class RegisteredPayment
{
    public function __construct(
        public string $bankOrderId,
        public string $formUrl,
    ) {
    }
}
