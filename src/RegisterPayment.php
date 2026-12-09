<?php

declare(strict_types=1);

namespace Ktulchu\AlfabankPayment;

use InvalidArgumentException;

final readonly class RegisterPayment
{
    public function __construct(
        public string $orderNumber,
        public Money $amount,
        #[\SensitiveParameter] public string $returnUrl,
        #[\SensitiveParameter] public ?string $failUrl = null,
        public ?int $sessionTimeoutSecs = null,
    ) {
        if (!Protocol::merchantOrderNumber($orderNumber)) {
            throw new InvalidArgumentException('Invalid merchant order number.');
        }
        if ($amount->minor < 1 || $amount->minor > 999999999999) {
            throw new InvalidArgumentException('Invalid registration amount.');
        }
        foreach ([$returnUrl, $failUrl] as $url) {
            if ($url !== null) {
                if (strlen($url) > 512) {
                    throw new InvalidArgumentException('Return URL exceeds the supported length.');
                }
                Protocol::httpsUrl($url);
            }
        }
        if ($sessionTimeoutSecs !== null && ($sessionTimeoutSecs < 1 || $sessionTimeoutSecs > 999999999)) {
            throw new InvalidArgumentException('Invalid payment session duration.');
        }
    }
}
