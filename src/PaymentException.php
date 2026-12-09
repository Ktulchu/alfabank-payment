<?php

declare(strict_types=1);

namespace Ktulchu\AlfabankPayment;

use RuntimeException;

final class PaymentException extends RuntimeException
{
    public function __construct(
        public readonly ErrorKind $kind,
        public readonly ?int $bankCode = null,
        public readonly ?int $httpStatus = null,
        public readonly ?ErrorKind $reason = null,
    ) {
        parent::__construct('Alfa-Bank payment operation failed: ' . $kind->value);
    }
}
