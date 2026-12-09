# ktulchu/alfabank-payment

[![CI](https://github.com/Ktulchu/alfabank-payment/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/Ktulchu/alfabank-payment/actions/workflows/ci.yml)

[![Packagist Version](https://img.shields.io/packagist/v/ktulchu/alfabank-payment)](https://packagist.org/packages/ktulchu/alfabank-payment)
[![Total Downloads](https://img.shields.io/packagist/dt/ktulchu/alfabank-payment)](https://packagist.org/packages/ktulchu/alfabank-payment)
[![PHP](https://img.shields.io/badge/PHP-8.2%2B-777BB4)](https://www.php.net/)
[![License: MIT](https://img.shields.io/badge/License-MIT-green)](LICENSE)

Независимый REST-клиент для одностадийного интернет-эквайринга Альфа-Банка. PHP 8.2+, PSR-18 для HTTP-клиента, PSR-17 для фабрик сообщений. Сторонняя библиотека под лицензией MIT.

## Установка

Пакет доступен на [Packagist](https://packagist.org/packages/ktulchu/alfabank-payment). Для установки стабильной версии:

~~~sh
composer require ktulchu/alfabank-payment:^0.1
~~~

Библиотека принимает PSR-18 HTTP-клиент и фабрики PSR-17. Для приведённого ниже примера с Guzzle (требуется PHP OpenSSL):

~~~sh
composer require "ktulchu/alfabank-payment:^0.1" "guzzlehttp/guzzle:^7.10"
~~~

Для разработки самой библиотеки:

~~~sh
composer install
composer test
bash tests/loopback/run.sh
~~~

Для HTTPS-теста нужны Python 3 и OpenSSL. CI запускает основную матрицу на PHP 8.2–8.5 с lock-файлом и отдельную проверку точных нижних границ PSR-пакетов на PHP 8.2. См. [архитектуру и совместимость](docs/architecture.md).

## Публичный контракт

| Метод | Назначение |
| --- | --- |
| `register(RegisterPayment)` | Одностадийная регистрация. Результат содержит банковский ID и проверенный HTTPS URL платёжной формы |
| `status(string $bankOrderId)` | Базовый REST-статус по ID банка |
| `extendedStatus(string $bankOrderId)` | Расширенный REST-статус по ID банка |
| `findByOrderNumber(string $orderNumber)` | Поиск по номеру продавца. Найденный платёж может не содержать восстановленного банковского ID |

`Money` принимает целые минимальные единицы и строковый трёхзначный код валюты. Для регистрации сумма положительна и ограничена 12 цифрами. При чтении неизвестный числовой статус доступен в `statusCode`, а `state()` возвращает `null`. Отсутствующая в ответе валюта представлена `null`. [Контракт REST](docs/api-contract.md)

## Пример с Guzzle

Для API, платёжной формы и URL возврата в реальном приложении используйте адреса своего подтверждённого профиля. Здесь приведены условные адреса. Реквизиты передаются через среду процесса. Путь к PEM-файлу CA должен задаваться владельцем окружения, без пользовательского ввода. При отсутствии собственного PEM Guzzle использует системное хранилище доверенных CA.

~~~php
<?php

declare(strict_types=1);

require 'vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Handler\StreamHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\HttpFactory;
use Ktulchu\AlfabankPayment\ClientConfig;
use Ktulchu\AlfabankPayment\PaymentClient;

$login = getenv('ALFABANK_LOGIN');
$password = getenv('ALFABANK_PASSWORD');
if ($login === false || $password === false) {
    throw new RuntimeException('Configure the Alfa-Bank credentials.');
}

$caBundle = getenv('ALFABANK_CA_BUNDLE');
if ($caBundle !== false && (!is_file($caBundle) || !is_readable($caBundle))) {
    throw new RuntimeException('Configure a readable trusted CA bundle.');
}

$http = new Client([
    'handler' => HandlerStack::create(new StreamHandler()),
    'verify' => $caBundle === false ? true : $caBundle,
    'timeout' => 10.0,
    'read_timeout' => 5.0,
    'stream' => true,
    'proxy' => '',
    'allow_redirects' => false,
    'http_errors' => false,
    'debug' => false,
]);
$factory = new HttpFactory();
$client = new PaymentClient(
    $http,
    $factory,
    $factory,
    new ClientConfig(
        'https://gateway.example.invalid/payment/rest/',
        $login,
        $password,
        ['form.example.invalid'],
    ),
);
~~~

`verify` включает проверку цепочки сертификатов и имени хоста. Для прямого HTTPS выбран `StreamHandler` без механизма повторной отправки cURL. `timeout` задаёт ожидание потока, `read_timeout` ограничивает отдельное чтение тела. Эти настройки не являются суммарным дедлайном запроса. В стеке нет повторов POST, перенаправлений, резервного endpoint или сетевого журнала. `sendRequest()` по PSR-18 возвращает ответы HTTP приложению, и библиотека сама классифицирует их. [Настройки Guzzle](https://docs.guzzlephp.org/en/stable/request-options.html) · [PSR-18](https://www.php-fig.org/psr/psr-18/)

## Регистрация и восстановление

Ниже `$payments` обозначает хранилище приложения. Оно возвращает ранее созданную запись при повторном обращении. До сетевого вызова сохраните неизменяемый уникальный номер продавца, сумму и валюту. Затем в отдельной короткой транзакции установите признак начала регистрации и назначьте будущий поиск. Второй исполнитель должен получить отказ от `beginRegistrationIfNew()`, если попытка уже началась. Транзакция должна завершиться до вызова банка, чтобы поиск оставался запланированным даже при остановке PHP сразу после запроса.

~~~php
use Ktulchu\AlfabankPayment\ErrorKind;
use Ktulchu\AlfabankPayment\Money;
use Ktulchu\AlfabankPayment\PaymentException;
use Ktulchu\AlfabankPayment\RegisterPayment;

// Приложение генерирует этот номер один раз и переиспользует сохранённое значение.
$attempt = $payments->loadOrCreate($checkoutId, $candidateOrderNumber, new Money(70005, '810'));
$registration = new RegisterPayment(
    $attempt->orderNumber,
    $attempt->amount,
    'https://shop.example.invalid/payment/return',
);

if ($payments->beginRegistrationIfNew($attempt->id)) {
    try {
        $payment = $client->register($registration);
        $payments->saveRegistration($attempt->id, $payment);
    } catch (PaymentException $failure) {
        if ($failure->kind === ErrorKind::BankRejected) {
            $payments->recordRejection($attempt->id, $failure->bankCode);
        } elseif ($failure->kind !== ErrorKind::RegistrationUncertain) {
            throw $failure;
        }
        // При RegistrationUncertain запись остаётся в очереди поиска.
    }
}
~~~

В следующей задаче чтения разделяйте результат поиска и восстановление связи. Даже при полученном ID приложение проверяет профиль, номер, сумму и валюту до привязки и финансовой обработки.

~~~php
try {
    $found = $client->findByOrderNumber($attempt->orderNumber);
} catch (PaymentException $failure) {
    if ($failure->kind !== ErrorKind::NotFound) {
        throw $failure;
    }
    $found = null;
}

if ($found === null) {
    $payments->keepUnresolved($attempt->id);
} elseif ($found->bankOrderId === null) {
    $payments->recordFoundWithoutBankId($attempt->id, $found->statusCode);
} else {
    $payments->verifyAndLink($attempt->id, $found);
}
~~~

`NotFound` не доказывает, что запрос регистрации не дошёл. Автоматический повтор регистрации отсутствует. Поиск без однозначного `attributes[name=mdOrder].value` не восстанавливает ID и не возвращает новую ссылку на форму. Возможность автоматического восстановления зависит от проверенного ответа конкретного профиля.

Для проверки известного банковского платежа:

~~~php
use Ktulchu\AlfabankPayment\PaymentState;

$status = $client->extendedStatus($storedBankOrderId);
$bankIndicatesPaid = $status->state() === PaymentState::Paid;
// Перед финализацией приложение проверяет профиль, оба ID, сумму и валюту.
~~~

[Модель ошибок](docs/error-handling.md) · [Изменения и ограничения будущей версии](CHANGELOG.md)
