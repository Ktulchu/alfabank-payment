<?php

declare(strict_types=1);

namespace Ktulchu\AlfabankPayment;

enum PaymentState: int
{
    case Unpaid = 0;
    case Held = 1;
    case Paid = 2;
    case Reversed = 3;
    case Refunded = 4;
    case AwaitingAuthentication = 5;
    case Declined = 6;
}
