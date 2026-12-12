<?php

use App\Models\Customer;
use App\Models\Order;
use App\Services\MigrationReconciliationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'database.connections.florapack' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        'services.unas.api_key' => 'test-api-key',
        'services.unas.base_url' => 'https://api.unas.eu/shop/',
    ]);
    DB::purge('florapack');

    Schema::connection('florapack')->create('ci_users', function (Blueprint $table) {
        $table->id();
        $table->string('email')->nullable();
        $table->integer('reward')->default(0);
        $table->integer('group_id')->default(9);
    });
    Schema::connection('florapack')->create('ci_orders', function (Blueprint $table) {
        $table->id();
        $table->string('status');
        $table->integer('timestamp')->nullable();
    });
});

afterEach(function () {
    File::deleteDirectory(storage_path('app/reconciliation'));
});

/** @return array<string, string> строка сводки «Terület / Mutató» => значение */
function reconciliationSummary(array $summary): array
{
    return collect($summary)->skip(1)->mapWithKeys(fn (array $row): array => ["{$row[0]} / {$row[1]}" => (string) $row[2]])->all();
}

test('reconciliation counts source, local and uploaded customers and orders and lists the gaps', function () {
    $source = DB::connection('florapack');
    $source->table('ci_users')->insert([
        ['id' => 1, 'email' => 'a@example.com', 'reward' => 100, 'group_id' => 9],
        ['id' => 2, 'email' => 'not-an-email', 'reward' => 5, 'group_id' => 9],
        ['id' => 3, 'email' => 'A@example.com', 'reward' => 7, 'group_id' => 9],
        ['id' => 4, 'email' => 'b@example.com', 'reward' => 0, 'group_id' => 9],
        ['id' => 5, 'email' => 'admin@example.com', 'reward' => 50, 'group_id' => 1],
    ]);
    // Администратор, импортированный до исключения, — в сверке не считается
    Customer::query()->create(['legacy_id' => 5, 'email' => 'admin@example.com', 'reward' => 50, 'legacy_group_id' => 1]);
    $source->table('ci_orders')->insert([
        ['id' => 10, 'status' => 'completed', 'timestamp' => 1700000000],
        ['id' => 11, 'status' => 'deleted', 'timestamp' => 1700000000],
        ['id' => 12, 'status' => 'completed', 'timestamp' => 1700000000],
        ['id' => 13, 'status' => 'completed', 'timestamp' => 1700000000],
        ['id' => 14, 'status' => 'completed', 'timestamp' => 1700000000],
    ]);

    Customer::query()->create(['legacy_id' => 1, 'email' => 'a@example.com', 'reward' => 100, 'unas_status' => Customer::UNAS_UPLOADED, 'unas_id' => 501]);
    Customer::query()->create(['legacy_id' => 4, 'email' => 'b@example.com', 'reward' => 0, 'unas_status' => Customer::UNAS_ERROR, 'unas_error' => 'bad address']);

    $order = fn (int $id, array $attributes = []) => Order::query()->create($attributes + [
        'legacy_id' => $id, 'legacy_status' => 'completed', 'items' => [], 'customer_data' => [], 'total_gross' => 1000.4,
    ]);
    $order(10, ['unas_status' => Order::UNAS_UPLOADED, 'unas_key' => '100001']);
    $order(13, ['unas_status' => Order::UNAS_ERROR, 'unas_error' => 'HTTP 400: add error']);
    $order(14, ['legacy_status' => 'unfinished']);

    Http::fake(function (Request $request) {
        return match (true) {
            str_ends_with($request->url(), '/login') => Http::response('<Params><Token>t</Token></Params>'),
            str_ends_with($request->url(), '/getCustomer') => Http::response('<Customers><Customer><Id>501</Id><PointsAccount><Balance>90</Balance></PointsAccount></Customer></Customers>'),
            str_ends_with($request->url(), '/getOrder') => Http::response('<Orders><Order><Key>59902-100001</Key><SumPriceGross>1000</SumPriceGross><Items><Item/></Items></Order></Orders>'),
            default => Http::response('', 404),
        };
    });

    $result = app(MigrationReconciliationService::class)->build(sample: 5);
    $summary = reconciliationSummary($result['summary']);

    expect($summary)->toMatchArray([
        'Vásárlók / Forrás (ci_users)' => '5',
        'Vásárlók / Kihagyva: régi adminisztrátor' => '1',
        'Vásárlók / Kihagyva: érvénytelen / ismétlődő e-mail, nem importált' => '2',
        'Vásárlók / Helyi adatbázisban' => '2',
        'Vásárlók / UNAS-ba feltöltve' => '1',
        'Vásárlók / Hibás' => '1',
        'Vásárlók / Még nincs feltöltve' => '0',
        'Hűségpontok / Forrás összesen (ci_users.reward)' => '162',
        'Hűségpontok / Feltöltött vásárlóknál' => '100',
        'Rendelések / Forrás (ci_orders)' => '5',
        'Rendelések / Kihagyva: törölt' => '1',
        'Rendelések / Kihagyva: üres kosár / nem importált' => '1',
        'Rendelések / Befejezetlen (nem kerül át)' => '1',
        'Rendelések / UNAS-ba feltöltve' => '1',
        'Rendelések / Hibás' => '1',
        'Rendelések / Feltöltött rendelések összege (Ft)' => '1000',
        'Mintavétel a UNAS-ból / Ellenőrizve' => '2',
        // Баллы клиента в UNAS (90) не совпадают с локальными (100), сумма заказа совпадает с точностью до форинта
        'Mintavétel a UNAS-ból / Eltérés' => '1',
    ])
        ->and(File::exists($result['zip']))->toBeTrue()
        ->and(file_get_contents("{$result['dir']}/vasarlok_kihagyott.csv"))->toContain('Ismétlődő e-mail (megtartva: #1)')
        ->and(file_get_contents("{$result['dir']}/rendelesek_nem_feltoltott.csv"))->toContain('HTTP 400: add error')
        ->and(file_get_contents("{$result['dir']}/rendelesek_nem_feltoltott.csv"))->not->toContain('unfinished');
});

test('customer upload skips legacy administrators', function () {
    Illuminate\Support\Facades\Queue::fake();

    $admin = Customer::query()->create(['legacy_id' => 1, 'email' => 'admin@example.com', 'legacy_group_id' => Customer::ADMIN_GROUP_ID]);
    $customer = Customer::query()->create(['legacy_id' => 2, 'email' => 'c@example.com', 'legacy_group_id' => 9]);
    $noGroup = Customer::query()->create(['legacy_id' => 3, 'email' => 'd@example.com']);

    $result = app(App\Services\UnasCustomerUploadService::class)->dispatch(Customer::query());

    expect($result['customers'])->toBe(2)
        ->and($admin->fresh()->unas_status)->toBeNull()
        ->and($customer->fresh()->unas_status)->toBe(Customer::UNAS_QUEUED)
        ->and($noGroup->fresh()->unas_status)->toBe(Customer::UNAS_QUEUED);
});
