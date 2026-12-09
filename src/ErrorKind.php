<?php

declare(strict_types=1);

namespace Ktulchu\AlfabankPayment;

enum ErrorKind: string
{
    case Authorization = 'authorization';
    case AuthorizationOrParameters = 'authorization_or_parameters';
    case BankRejected = 'bank_rejected';
    case BankError = 'bank_error';
    case NotFound = 'not_found';
    case Http = 'http';
    case Transport = 'transport';
    case Timeout = 'timeout';
    case InvalidResponse = 'invalid_response';
    case RegistrationUncertain = 'registration_uncertain';
}
