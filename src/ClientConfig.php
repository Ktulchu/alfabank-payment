<?php

declare(strict_types=1);

namespace Ktulchu\AlfabankPayment;

use InvalidArgumentException;

final readonly class ClientConfig
{
    public string $baseUrl;

    /** @param list<string> $formHosts Exact HTTPS hosts expected in registration responses. */
    public function __construct(
        #[\SensitiveParameter] string $baseUrl,
        #[\SensitiveParameter] private string $userName,
        #[\SensitiveParameter] private string $password,
        private array $formHosts = [],
    ) {
        $parts = Protocol::httpsUrl($baseUrl);
        if (isset($parts['query'])) {
            throw new InvalidArgumentException('The API base URL must not have a query.');
        }
        if ($userName === '' || $password === '' || strpbrk($userName . $password, "\r\n\0") !== false) {
            throw new InvalidArgumentException('Invalid bank credentials configuration.');
        }
        foreach ($formHosts as $host) {
            if (!is_string($host) || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
                throw new InvalidArgumentException('Invalid payment form host configuration.');
            }
        }
        $this->baseUrl = rtrim($baseUrl, '/') . '/';
    }

    /** @internal */
    public function credentials(): array
    {
        return ['userName' => $this->userName, 'password' => $this->password];
    }

    /** @internal */
    public function acceptsFormHost(string $host): bool
    {
        foreach ($this->formHosts as $allowed) {
            if (strcasecmp($host, $allowed) === 0) {
                return true;
            }
        }
        return false;
    }

    /** @internal */
    public function canRegister(): bool
    {
        return $this->formHosts !== [];
    }

    public function __debugInfo(): array
    {
        return ['baseUrl' => $this->baseUrl, 'formHosts' => $this->formHosts];
    }
}
