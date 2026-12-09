<?php

declare(strict_types=1);

namespace Ktulchu\AlfabankPayment;

final readonly class PaymentStatus
{
    public function __construct(
        public string $orderNumber,
        public ?string $bankOrderId,
        public int $statusCode,
        public int $amountMinor,
        public ?string $currency,
        public ?int $actionCode = null,
        public ?int $depositedAmountMinor = null,
        public ?int $refundedAmountMinor = null,
    ) {
    }

    public function state(): ?PaymentState
    {
        return PaymentState::tryFrom($this->statusCode);
    }
}
