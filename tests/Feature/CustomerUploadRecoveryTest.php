<?php

use App\Jobs\UploadCustomersToUnas;
use App\Models\Customer;
use App\Services\UnasCustomerUploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'services.unas.api_key' => 'test-api-key',
        'services.unas.base_url' => 'https://api.unas.eu/shop/',
    ]);
});

function recoveryCustomer(int $id, string $email, array $attributes = []): Customer
{
    return Customer::query()->create($attributes + ['legacy_id' => $id, 'email' => $email, 'unas_status' => Customer::UNAS_QUEUED]);
}

/**
 * Фейковый setCustomer: $responder(номер вызова, [email => action]) → [HTTP-статус, [email => ok|текст ошибки]].
 */
function recoveryFakeUnas(callable $responder): void
{
    $calls = [];
    $ids = ['a@example.com' => 11, 'b@example.com' => 12, 'c@example.com' => 13];

    Http::fake(function (Request $request) use (&$calls, $responder, $ids) {
        if (str_ends_with($request->url(), '/login')) {
            return Http::response('<Params><Token>t</Token></Params>');
        }

        preg_match_all('~<Customer><Action>(\w+)</Action>(?:<Id>\d+</Id>)?<Email>([^<]+)</Email>~', $request->body(), $matches, PREG_SET_ORDER);
        $call = [];

        foreach ($matches as $match) {
            $call[$match[2]] = $match[1];
        }

        $calls[] = $call;
        [$status, $items] = $responder(count($calls), $call);
        $xml = '';

        foreach ($items as $email => $result) {
            $xml .= "<Customer><Email>{$email}</Email>".($result === 'ok'
                ? '<Id>'.($ids[$email] ?? 99).'</Id><Status>ok</Status>'
                : "<Status>error</Status><Error>{$result}</Error>").'</Customer>';
        }

        return Http::response("<Customers>{$xml}</Customers>", $status);
    });
}

test('after a batch-wide HTTP 400 the other customers are resent as modify by e-mail, not marked as errors', function () {
    $a = recoveryCustomer(1, 'a@example.com', ['reward' => 50]);
    $b = recoveryCustomer(2, 'b@example.com', ['tax_number' => '12345678-1-12']);
    $c = recoveryCustomer(3, 'c@example.com');

    $responder = function (int $n, array $call) {
        // 1-й вызов (add всех): UNAS создал a и c, но ответил 400 из-за b
        return $n === 1
            ? [400, ['b@example.com' => 'Invalid vat number: 12345678-1-12']]
            : [200, array_map(fn () => 'ok', $call)];
    };
    $GLOBALS['recoveryCalls'] = [];
    Http::fake(function (Request $request) use ($responder) {
        if (str_ends_with($request->url(), '/login')) {
            return Http::response('<Params><Token>t</Token></Params>');
        }

        preg_match_all('~<Customer><Action>(\w+)</Action>(?:<Id>\d+</Id>)?<Email>([^<]+)</Email>~', $request->body(), $matches, PREG_SET_ORDER);
        $call = [];

        foreach ($matches as $match) {
            $call[$match[2]] = $match[1];
        }

        $GLOBALS['recoveryCalls'][] = ['call' => $call, 'points' => str_contains($request->body(), '<PointsAccount><Balance>50</Balance>')];
        [$status, $items] = $responder(count($GLOBALS['recoveryCalls']), $call);
        $ids = ['a@example.com' => 11, 'b@example.com' => 12, 'c@example.com' => 13];
        $xml = '';

        foreach ($items as $email => $result) {
            $xml .= "<Customer><Email>{$email}</Email>".($result === 'ok'
                ? "<Id>{$ids[$email]}</Id><Status>ok</Status>"
                : "<Status>error</Status><Error>{$result}</Error>").'</Customer>';
        }

        return Http::response("<Customers>{$xml}</Customers>", $status);
    });

    UploadCustomersToUnas::dispatchSync([$a->id, $b->id, $c->id]);

    $recorded = array_column($GLOBALS['recoveryCalls'], 'call');

    expect($recorded)->toBe([
        ['a@example.com' => 'add', 'b@example.com' => 'add', 'c@example.com' => 'add'],
        ['a@example.com' => 'modify', 'c@example.com' => 'modify'],
    ])
        // Баллы уходят в том же modify, отдельный вызов для баллов не нужен
        ->and($GLOBALS['recoveryCalls'][1]['points'])->toBeTrue()
        ->and($a->fresh()->only(['unas_status', 'unas_id']))->toBe(['unas_status' => Customer::UNAS_UPLOADED, 'unas_id' => 11])
        ->and($c->fresh()->only(['unas_status', 'unas_id']))->toBe(['unas_status' => Customer::UNAS_UPLOADED, 'unas_id' => 13])
        ->and($b->fresh()->unas_status)->toBe(Customer::UNAS_ERROR)
        ->and($b->fresh()->unas_error)->toContain('Invalid vat number');
});

test('a batch that already exists in UNAS (earlier failed run) is resent as modify instead of failing one by one', function () {
    $a = recoveryCustomer(1, 'a@example.com');
    $c = recoveryCustomer(3, 'c@example.com');

    recoveryFakeUnas(fn (int $n, array $call) => $n === 1
        ? [400, ['a@example.com' => 'Email address already exists: a@example.com']]
        : [200, array_map(fn () => 'ok', $call)]);

    UploadCustomersToUnas::dispatchSync([$a->id, $c->id]);

    expect($a->fresh()->unas_status)->toBe(Customer::UNAS_UPLOADED)
        ->and($c->fresh()->unas_status)->toBe(Customer::UNAS_UPLOADED)
        ->and($a->fresh()->unas_id)->toBe(11);
});

test('modify by e-mail that UNAS does not know is retried as add', function () {
    $a = recoveryCustomer(1, 'a@example.com');
    $c = recoveryCustomer(3, 'c@example.com');

    $GLOBALS['recoveryActions'] = [];
    Http::fake(function (Request $request) {
        if (str_ends_with($request->url(), '/login')) {
            return Http::response('<Params><Token>t</Token></Params>');
        }

        preg_match_all('~<Customer><Action>(\w+)</Action><Email>([^<]+)</Email>~', $request->body(), $matches, PREG_SET_ORDER);
        $GLOBALS['recoveryActions'][] = array_column($matches, 1, 2);
        $xml = '';

        foreach ($matches as [, $action, $email]) {
            $xml .= $action === 'modify' && $email === 'c@example.com'
                ? "<Customer><Email>{$email}</Email><Status>error</Status><Error>Customer not found</Error></Customer>"
                : "<Customer><Email>{$email}</Email><Id>".($email === 'a@example.com' ? 11 : 13).'</Id><Status>ok</Status></Customer>';
        }

        return Http::response("<Customers>{$xml}</Customers>");
    });

    $results = app(UnasCustomerUploadService::class)->upload(Customer::query()->whereKey([$a->id, $c->id])->get(), [$a->id, $c->id]);

    expect($GLOBALS['recoveryActions'])->toBe([
        ['a@example.com' => 'modify', 'c@example.com' => 'modify'],
        ['c@example.com' => 'add'],
    ])
        ->and($results[$c->id]['status'])->toBe('ok')
        ->and($results[$c->id]['id'])->toBe(13);
});

test('normalizes Hungarian tax numbers and drops values UNAS would reject', function (?string $raw, ?string $expected) {
    expect(UnasCustomerUploadService::normalizeTaxNumber($raw))->toBe($expected);
})->with([
    'without dashes' => ['22039619207', '22039619-2-07'],
    'already formatted' => ['22039619-2-07', '22039619-2-07'],
    'spaces' => ['22039619 2 07', '22039619-2-07'],
    'bad check digit' => ['22039618-2-07', null],
    'bad VAT code' => ['22039619-7-07', null],
    'city name' => ['Budapest', null],
    'phone number' => ['0620123456', null],
    'empty' => [null, null],
]);

test('invalid tax number is not sent but kept in the admin comment', function () {
    $customer = recoveryCustomer(1, 'a@example.com', [
        'tax_number' => 'Budapest',
        'billing_name' => 'A', 'billing_zip' => '1111', 'billing_city' => 'Budapest', 'billing_street' => 'Fő utca 1',
    ]);

    $payload = app(UnasCustomerUploadService::class)->payload($customer, 'add');

    expect($payload['Addresses']['Invoice'])->not->toHaveKey('TaxNumber')
        ->and($payload['Addresses']['Invoice']['CustomerType'])->toBe('private')
        ->and($payload['Comment'])->toBe('Régi adószám mező (nem érvényes adószám): Budapest');
});

test('fixes common phone typos and drops values UNAS rejects', function (?string $raw, ?string $expected) {
    expect(UnasCustomerUploadService::normalizePhone($raw))->toBe($expected);
})->with([
    'plain' => ['06202985206', '06202985206'],
    'plus-minus sign' => ['±36204620481', '+36204620481'],
    'division sign' => ['÷36303478216', '+36303478216'],
    'letter o' => ['062o49o4167', '06204904167'],
    'leading O with spaces' => ['o6 30 7976469', '06 30 7976469'],
    'backslash' => ['0630\4968135', '0630/4968135'],
    'e-mail' => ['binh@azur.hu', null],
    'extension text' => ['0629423001/20 mellék', null],
    'too short' => ['0620377', null],
    'short international' => ['001234567', null],
    'Budapest landline' => ['06 1 234 5678', '06 1 234 5678'],
    'empty' => [null, null],
]);

test('invalid address data is cleaned or moved to the comment instead of failing the batch', function () {
    $service = app(UnasCustomerUploadService::class);
    $address = ['billing_name' => 'A', 'billing_city' => 'Albertirsa', 'billing_street' => 'Baross u 3', 'billing_country' => 'Magyarország'];

    // Невалидный индекс → адрес не отправляется, исходные данные в комментарии
    $badZip = $service->payload(recoveryCustomer(1, 'a@example.com', $address + ['billing_zip' => '273', 'phone' => 'binh@azur.hu']), 'add');
    expect($badZip['Addresses'])->toBe(['Invoice' => [], 'Shipping' => []])
        ->and($badZip['Contact']['Phone'])->toBeNull()
        ->and($badZip['Comment'])->toContain('Régi telefonszám (nem érvényes): binh@azur.hu')
        ->and($badZip['Comment'])->toContain('Régi Számlázási cím (hiányos/érvénytelen): 273, Albertirsa, Baross u 3, Magyarország');

    // Только один полный адрес → второй берётся из него; обратный слеш в улице → «/»
    $oneAddress = $service->payload(recoveryCustomer(2, 'b@example.com', array_merge($address, [
        'billing_zip' => '2730', 'billing_street' => 'Orgona utca 1\a', 'shipping_name' => 'B', 'shipping_country' => 'Magyarország',
    ])), 'add');
    expect($oneAddress['Addresses']['Invoice']['Street'])->toBe('Orgona utca 1/a')
        ->and($oneAddress['Addresses']['Shipping'])->toMatchArray(['Name' => 'B', 'ZIP' => '2730', 'City' => 'Albertirsa', 'Street' => 'Orgona utca 1/a']);

    // gb UNAS не принимает — страна уходит без кода
    expect(UnasCustomerUploadService::addressNode('C', '1234', 'London', '10 Orange Street', 'Egyesült Királyság'))
        ->not->toHaveKey('CountryCode');
});

test('a phone or address UNAS rejects is dropped for that customer and kept in the comment', function () {
    $a = recoveryCustomer(1, 'a@example.com');
    $b = recoveryCustomer(2, 'b@example.com', ['phone' => '0620377']);

    $GLOBALS['dropBodies'] = [];
    Http::fake(function (Request $request) {
        if (str_ends_with($request->url(), '/login')) {
            return Http::response('<Params><Token>t</Token></Params>');
        }

        $GLOBALS['dropBodies'][] = $body = $request->body();

        return count($GLOBALS['dropBodies']) === 1
            ? Http::response('<Customers><Customer><Email>b@example.com</Email><Error>Invalid contact phone: 0620377</Error></Customer></Customers>', 400)
            : Http::response('<Customers><Customer><Email>a@example.com</Email><Id>11</Id><Status>ok</Status></Customer>'
                .'<Customer><Email>b@example.com</Email><Id>12</Id><Status>ok</Status></Customer></Customers>');
    });

    UploadCustomersToUnas::dispatchSync([$a->id, $b->id]);

    $retry = $GLOBALS['dropBodies'][1];

    expect($GLOBALS['dropBodies'])->toHaveCount(2)
        ->and($retry)->toContain('<Action>modify</Action><Email>a@example.com</Email>')
        ->and($retry)->toContain('<Action>add</Action><Email>b@example.com</Email>')
        ->and($retry)->not->toContain('<Phone>')
        ->and($retry)->toContain('Régi telefonszám (nem érvényes): 0620377')
        ->and($b->fresh()->only(['unas_status', 'unas_id']))->toBe(['unas_status' => Customer::UNAS_UPLOADED, 'unas_id' => 12]);
});

test('registration sent on add is never later than the first order (the UNAS account page hides older orders)', function () {
    $service = app(UnasCustomerUploadService::class);
    $order = fn (int $legacyId, string $email, string $at) => App\Models\Order::query()->forceCreate([
        'legacy_id' => $legacyId, 'legacy_status' => 'closed', 'email' => $email, 'name' => 'Teszt Elek',
        'ordered_at' => $at, 'total_gross' => 1000, 'items' => [], 'customer_data' => [],
    ]);

    // Старый шоп: аккаунт создан при оформлении — на 2 минуты позже заказа
    $late = recoveryCustomer(1, 'late@example.com', ['registered_at' => '2021-05-04 10:22:00']);
    $order(1, 'late@example.com', '2021-05-04 10:20:00');
    $order(2, 'late@example.com', '2022-01-01 08:00:00');
    // Зарегистрирован раньше первого заказа — дата не меняется
    $early = recoveryCustomer(2, 'early@example.com', ['registered_at' => '2020-01-01 00:00:00']);
    $order(3, 'early@example.com', '2021-01-01 00:00:00');
    // Без заказов — исходная дата
    $none = recoveryCustomer(3, 'none@example.com', ['registered_at' => '2019-03-03 03:03:03']);

    expect($service->payload($late, 'add')['Dates'])->toBe(['Registration' => '2021.05.04 10:19:59'])
        ->and($service->payload($early, 'add')['Dates'])->toBe(['Registration' => '2020.01.01 00:00:00'])
        ->and($service->payload($none, 'add')['Dates'])->toBe(['Registration' => '2019.03.03 03:03:03'])
        // modify дату регистрации не отправляет (UNAS её всё равно не меняет)
        ->and($service->payload($late->forceFill(['unas_id' => 5]), 'modify'))->not->toHaveKey('Dates');
});
