<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Ktulchu\AlfabankPayment\ClientConfig;
use Ktulchu\AlfabankPayment\ErrorKind;
use Ktulchu\AlfabankPayment\PaymentClient;
use Ktulchu\AlfabankPayment\PaymentException;
use Ktulchu\AlfabankPayment\PaymentState;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

function client(string $host, string|true $ca): PaymentClient
{
    $factory = new HttpFactory();
    return new PaymentClient(
        new Client(['verify' => $ca, 'proxy' => '', 'connect_timeout' => 2, 'timeout' => 4]),
        $factory,
        $factory,
        new ClientConfig('https://' . $host . ':18742/', 'synthetic-api', 'synthetic-only'),
    );
}

function check(bool $ok, string $test): void
{
    if (!$ok) {
        throw new RuntimeException('Loopback check failed: ' . $test);
    }
}

function checkError(PaymentClient $client, string $order, ErrorKind $expected): void
{
    try {
        $client->findByOrderNumber($order);
    } catch (PaymentException $error) {
        check($error->kind === $expected, 'error category ' . $expected->value);
        return;
    }
    throw new RuntimeException('Expected loopback exception: ' . $expected->value);
}

$certificate = $argv[1];
$client = client('127.0.0.1', $certificate);
$found = $client->findByOrderNumber('SYNTH-PAID');
check($found->state() === PaymentState::Paid, 'paid');
check($found->bankOrderId === '0ad28b30-5b26-469a-97ec-dddd91fde0a1', 'recovered id');
check($found->amountMinor === 100 && $found->currency === '810', 'money');
check($client->findByOrderNumber('SYNTH-NO-ID')->bankOrderId === null, 'found without id');
checkError($client, 'SYNTH-UNKNOWN', ErrorKind::NotFound);
checkError(client('127.0.0.1', true), 'SYNTH-PAID', ErrorKind::Transport);
checkError(client('localhost', $certificate), 'SYNTH-PAID', ErrorKind::Transport);
echo "Loopback TLS: paid, bank ID, missing ID, not found, untrusted certificate and hostname mismatch passed.\n";
