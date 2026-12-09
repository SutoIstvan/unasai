<?php

use App\Jobs\UploadLegacyProductsToUnas;
use App\Models\LegacyCategory;
use App\Models\LegacyLink;
use App\Models\LegacyLinkUsage;
use App\Models\LegacyProduct;
use App\Services\LegacyFileUploadService;
use App\Services\LegacyLinkRewriter;
use App\Services\LegacyLinkScanService;
use App\Services\LegacyProductUploadService;
use App\Services\UnasApiClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

function legacyCategory(array $attributes = []): LegacyCategory
{
    static $legacyId = 1000;

    return LegacyCategory::create($attributes + [
        'legacy_id' => ++$legacyId,
        'name' => 'Kategória',
        'depth' => 1,
        'sef_url' => 'kategoria-'.$legacyId,
    ]);
}

function legacyProduct(array $attributes = []): LegacyProduct
{
    static $versionId = 5000;
    $versionId++;

    return LegacyProduct::create($attributes + [
        'legacy_id' => $versionId,
        'legacy_version_id' => $versionId,
        'sku' => 'SKU-'.$versionId,
        'name' => 'Termék '.$versionId,
        'sef_url' => 'termek-'.$versionId,
    ]);
}

test('normalizes links to the old site and ignores external ones', function (string $url, ?string $key, string $fragment = '') {
    $result = LegacyLinkRewriter::normalize($url);

    expect($result === null ? null : $result['key'])->toBe($key);

    if ($result !== null) {
        expect($result['fragment'])->toBe($fragment);
    }
})->with([
    ['https://www.florapack.hu/termekek/akvarium-vilagitas/c/182', '/termekek/akvarium-vilagitas/c/182'],
    ['http://florapack.hu/oldal/jo-tudni/', '/oldal/jo-tudni'],
    ['https://www.florapack.hu/oldal/jo-tudni#szivattyu', '/oldal/jo-tudni', '#szivattyu'],
    ["https://www.florapack.hu/\ntermekek/vizkopo-figurak/c/125", '/termekek/vizkopo-figurak/c/125'],
    ['/files/editor/images/kep%20001.jpg', '/files/editor/images/kep 001.jpg'],
    ['/florapack.hu/files/editor/images/pdf-01.jpg', '/files/editor/images/pdf-01.jpg'],
    ['https://www.florapack.hu/hirek', '/hirek'],
    ['https://www.oase-livingwater.com', null],
    ['mailto:florapack@florapack.hu', null],
    ['javascript:void(0)', null],
    ['#top', null],
]);

test('classifies link types', function () {
    expect(LegacyLinkRewriter::classify('/termek/oase-highline-87950'))->toBe(LegacyLink::TYPE_PRODUCT)
        ->and(LegacyLinkRewriter::classify('/termekek/akvarium-vilagitas/c/182'))->toBe(LegacyLink::TYPE_CATEGORY)
        ->and(LegacyLinkRewriter::classify('/oldal/jo-tudni'))->toBe(LegacyLink::TYPE_PAGE)
        ->and(LegacyLinkRewriter::classify('/hir/3/oase-filtoclear'))->toBe(LegacyLink::TYPE_NEWS)
        ->and(LegacyLinkRewriter::classify('/kepgaleria/7/biorb'))->toBe(LegacyLink::TYPE_GALLERY)
        ->and(LegacyLinkRewriter::classify('/files/products/files/96/katalogus.pdf'))->toBe(LegacyLink::TYPE_FILE)
        ->and(LegacyLinkRewriter::classify('/'))->toBe(LegacyLink::TYPE_OTHER);
});

test('scans descriptions, resolves products and categories, and rewrites links', function () {
    $category = legacyCategory(['legacy_id' => 182, 'sef_url' => 'akvarium-vilagitas', 'unas_id' => 777]);
    $target = legacyProduct(['legacy_id' => 1792, 'sku' => '87950', 'sef_url' => 'oase-highline-87950', 'unas_id' => 888]);
    $renamed = legacyProduct(['sku' => '50532', 'sef_url' => 'oase-aquaoxy-uj-nev-50532']);

    $html = '<p><a href="https://www.florapack.hu/termekek/akvarium-vilagitas/c/182">Világítás</a> '
        .'<a href="https://www.florapack.hu/oldal/katalogus-oase#lap2">Katalógus</a> '
        .'<a href="https://www.florapack.hu/termek/regi-slug">Termék</a> '
        .'<a href="https://www.florapack.hu/termek/oase-aquaoxy-240-tolevegozteto-50532">Régi név</a> '
        .'<a href="https://www.florapack.hu/termek/torolt-termek-99999999x">Törölt</a> '
        .'<a href="https://www.oase-livingwater.com">OASE</a></p>';
    $source = legacyProduct(['long_description' => $html, 'short_description' => '<a href="https://www.florapack.hu/oldal/katalogus-oase">Katalógus</a>']);

    $stats = app(LegacyLinkScanService::class)->scan(['regi-slug' => 1792]);

    expect($stats['links'])->toBe(5)
        ->and(LegacyLinkUsage::query()->where('source_id', $source->id)->count())->toBe(5);

    $links = LegacyLink::query()->get()->keyBy('old_url');
    expect($links['/termekek/akvarium-vilagitas/c/182']->target->is($category))->toBeTrue()
        ->and($links['/termekek/akvarium-vilagitas/c/182']->status)->toBe(LegacyLink::STATUS_AUTO)
        ->and($links['/termek/regi-slug']->target->is($target))->toBeTrue()
        ->and($links['/termek/oase-aquaoxy-240-tolevegozteto-50532']->target->is($renamed))->toBeTrue()
        ->and($links['/termek/oase-aquaoxy-240-tolevegozteto-50532']->status)->toBe(LegacyLink::STATUS_WAITING)
        ->and($links['/termek/torolt-termek-99999999x']->status)->toBe(LegacyLink::STATUS_MISSING)
        ->and($links['/oldal/katalogus-oase']->usages_count)->toBe(2)
        ->and($links['/oldal/katalogus-oase']->status)->toBe(LegacyLink::STATUS_MISSING);

    // Страницу создали в UNAS вручную; удалённый товар — убрать ссылку
    $links['/oldal/katalogus-oase']->update(['target_url' => 'https://mala2.unas.hu/katalogus-oase']);
    $links['/termek/torolt-termek-99999999x']->update(['unlink' => true]);

    expect($links['/oldal/katalogus-oase']->fresh()->target_url)->toBe('/katalogus-oase')
        ->and($links['/oldal/katalogus-oase']->fresh()->status)->toBe(LegacyLink::STATUS_MANUAL);

    $rewritten = app(LegacyLinkRewriter::class)->rewrite($html);

    expect($rewritten)
        ->toContain('<a href="/akvarium-vilagitas">Világítás</a>')
        ->toContain('<a href="/katalogus-oase#lap2">Katalógus</a>')
        ->toContain('<a href="/oase-highline-87950">Termék</a>')
        // товар ещё не в UNAS — ссылка остаётся на старый сайт
        ->toContain('href="https://www.florapack.hu/termek/oase-aquaoxy-240-tolevegozteto-50532"')
        ->toContain(' Törölt ')
        ->not->toContain('torolt-termek')
        ->toContain('href="https://www.oase-livingwater.com"');

    // Повторный сбор сохраняет ручные настройки
    app(LegacyLinkScanService::class)->scan(['regi-slug' => 1792]);
    expect(LegacyLink::query()->where('old_url', '/oldal/katalogus-oase')->value('target_url'))->toBe('/katalogus-oase');
});

test('unlinked files: images are removed, links keep their text', function () {
    $html = '<p><a href="https://www.florapack.hu/files/pdf/regi.pdf"><img alt="" src="/images/stories/pdf.jpg" /> Katalógus</a>'
        .'<img src="/files/products/images/original/1/ok.jpg"></p>';
    legacyProduct(['long_description' => $html]);
    app(LegacyLinkScanService::class)->scan([]);

    LegacyLink::query()->whereIn('old_url', ['/files/pdf/regi.pdf', '/images/stories/pdf.jpg'])->update(['unlink' => true]);
    app(LegacyLinkRewriter::class)->flush();

    expect(app(LegacyLinkRewriter::class)->rewrite($html))
        ->toBe('<p> Katalógus<img src="/files/products/images/original/1/ok.jpg"></p>');
});

test('maps old files to UNAS storage folders and names', function () {
    $link = fn (string $url) => new LegacyLink(['old_url' => $url, 'type' => LegacyLink::TYPE_FILE]);

    expect(LegacyFileUploadService::storageTarget($link('/files/editor/images/Logok/pdf-51.jpg')))->toBe(['folder' => 'images', 'name' => 'Logok-pdf-51.jpg'])
        ->and(LegacyFileUploadService::storageTarget($link('/files/products/files/96/Ubbink víztartályok.PDF')))->toBe(['folder' => 'termek-fajlok', 'name' => '96-Ubbink-viztartalyok.pdf'])
        ->and(LegacyFileUploadService::storageTarget($link('/assets/cache/images/products/small/1946/jbl-po4.jpg')))->toBe(['folder' => 'termek-kepek', 'name' => '1946-jbl-po4.jpg'])
        ->and(LegacyFileUploadService::sourceUrl($link('/assets/cache/images/products/small/1946/jbl po4.jpg')))->toBe('https://www.florapack.hu/files/products/images/original/1946/jbl%20po4.jpg')
        ->and(LegacyFileUploadService::sourceUrl($link('/files/pdf/a b.pdf')))->toBe('https://www.florapack.hu/files/pdf/a%20b.pdf');
});

test('uploads linked files to UNAS storage and rewrites links to the stored file', function () {
    config(['services.unas.api_key' => 'k', 'services.unas.base_url' => 'https://api.unas.eu/shop/', 'services.unas.legacy_file_max_mb' => 5]);

    $html = '<img src="https://www.florapack.hu/files/editor/images/to-001.jpg">'
        .'<a href="https://www.florapack.hu/files/pdf/katalogus.pdf">PDF</a>'
        .'<a href="https://www.florapack.hu/files/pdf/nagy.pdf">Nagy</a>';
    legacyProduct(['long_description' => $html]);
    app(LegacyLinkScanService::class)->scan([]);

    LegacyLink::query()->where('old_url', '/files/pdf/nagy.pdf')->update(['file_size' => 50 * 1048576]);

    $setStorage = [];
    Http::fake(function (Request $request) use (&$setStorage) {
        return match (true) {
            str_ends_with($request->url(), '/login') => Http::response('<Params><Token>t</Token></Params>'),
            str_ends_with($request->url(), '/setStorage') => (function () use ($request, &$setStorage) {
                $setStorage[] = $request->body();

                return Http::response('<StorageItems>'
                    .'<StorageItem><Action>create_folder</Action><Status>ok</Status></StorageItem>'
                    .'<StorageItem><Action>upload_file</Action><Status>ok</Status></StorageItem>'
                    .'</StorageItems>');
            })(),
            str_ends_with($request->url(), '/getStorage') => Http::response('<StorageItems>'
                .'<StorageItem><Type>file</Type><Name>to-001.jpg</Name><Url>https://shop.unas.hu/shop_ordered/1/pic/images/to-001.jpg</Url></StorageItem>'
                .'<StorageItem><Type>file</Type><Name>katalogus.pdf</Name><Url>https://shop.unas.hu/shop_ordered/1/pic/pdf/katalogus.pdf</Url></StorageItem>'
                .'</StorageItems>'),
            default => Http::response('', 404),
        };
    });

    $result = app(LegacyFileUploadService::class)->dispatch(); // queue=sync в тестах — задачи выполняются сразу

    expect($result['files'])->toBe(2)
        ->and($result['too_large'])->toBe(1)
        ->and($setStorage)->toHaveCount(2)
        ->and(implode('', $setStorage))->toContain('<Folder>pdf</Folder>')
        ->and(implode('', $setStorage))->toContain('<Url>https://www.florapack.hu/files/pdf/katalogus.pdf</Url>')
        ->and(implode('', $setStorage))->not->toContain('nagy.pdf');

    $pdf = LegacyLink::query()->where('old_url', '/files/pdf/katalogus.pdf')->first();
    expect($pdf->file_status)->toBe(LegacyLink::FILE_UPLOADED)
        ->and($pdf->status)->toBe(LegacyLink::STATUS_AUTO)
        ->and(LegacyLink::query()->where('old_url', '/files/pdf/nagy.pdf')->value('status'))->toBe(LegacyLink::STATUS_WAITING);

    expect(app(LegacyLinkRewriter::class)->rewrite($html))
        ->toContain('src="https://shop.unas.hu/shop_ordered/1/pic/images/to-001.jpg"')
        ->toContain('href="https://shop.unas.hu/shop_ordered/1/pic/pdf/katalogus.pdf"')
        ->toContain('href="https://www.florapack.hu/files/pdf/nagy.pdf"');
});

test('uploads a whole folder in one setStorage call and derives URLs without getStorage once the base is known', function () {
    config(['services.unas.api_key' => 'k', 'services.unas.base_url' => 'https://api.unas.eu/shop/', 'services.unas.legacy_file_batch_size' => 50]);

    $html = collect(range(1, 30))->map(fn (int $i) => '<img src="/files/editor/images/kep-'.$i.'.jpg">')->implode('');
    legacyProduct(['long_description' => $html]);
    app(LegacyLinkScanService::class)->scan([]);

    // База хранилища этого магазина уже известна по прошлой загрузке (getStorage)
    Cache::forever(LegacyFileUploadService::storageBaseCacheKey(), 'https://shop.unas.hu/shop_ordered/1/pic/');

    $calls = [];
    Http::fake(function (Request $request) use (&$calls) {
        if (str_ends_with($request->url(), '/login')) {
            return Http::response('<Params><Token>t</Token></Params>');
        }

        $calls[] = basename($request->url());
        $items = str_repeat('<StorageItem><Action>upload_file</Action><Status>ok</Status></StorageItem>', substr_count($request->body(), 'upload_file'));

        return Http::response('<StorageItems><StorageItem><Action>create_folder</Action><Status>ok</Status></StorageItem>'.$items.'</StorageItems>');
    });

    $result = app(LegacyFileUploadService::class)->dispatch(); // queue=sync

    expect($result['jobs'])->toBe(1)
        ->and($calls)->toBe(['setStorage'])
        ->and(LegacyLink::query()->where('old_url', '/files/editor/images/kep-7.jpg')->value('file_unas_url'))
        ->toBe('https://shop.unas.hu/shop_ordered/1/pic/images/kep-7.jpg');
});

test('ignores file URLs of a previous shop and takes the storage base from getStorage of the current one', function () {
    config(['services.unas.api_key' => 'new-shop', 'services.unas.base_url' => 'https://api.unas.eu/shop/']);

    legacyProduct(['long_description' => '<img src="/files/editor/images/a.jpg"><img src="/files/editor/images/b.jpg"><img src="/files/pdf/c.pdf">']);
    app(LegacyLinkScanService::class)->scan([]);

    // Файл, загруженный в прежний магазин (другой API-ключ), — его база не подходит
    LegacyLink::query()->where('old_url', '/files/editor/images/b.jpg')->update([
        'file_status' => LegacyLink::FILE_UPLOADED,
        'file_storage_path' => 'images/b.jpg',
        'file_unas_url' => 'https://shop.unas.hu/shop_ordered/1/pic/images/b.jpg',
    ]);

    $calls = [];
    Http::fake(function (Request $request) use (&$calls) {
        if (str_ends_with($request->url(), '/login')) {
            return Http::response('<Params><Token>t</Token></Params>');
        }

        $calls[] = basename($request->url());

        return str_ends_with($request->url(), '/getStorage')
            ? Http::response('<StorageItems><StorageItem><Type>file</Type><Name>a.jpg</Name><Url>https://shop.unas.hu/shop_ordered/2/pic/images/a.jpg</Url></StorageItem></StorageItems>')
            : Http::response('<StorageItems><StorageItem><Action>create_folder</Action><Status>ok</Status></StorageItem><StorageItem><Action>upload_file</Action><Status>ok</Status></StorageItem></StorageItems>');
    });

    app(LegacyFileUploadService::class)->dispatch(); // queue=sync; сначала папка images, потом pdf

    expect(LegacyLink::query()->where('old_url', '/files/editor/images/a.jpg')->value('file_unas_url'))
        ->toBe('https://shop.unas.hu/shop_ordered/2/pic/images/a.jpg')
        ->and(LegacyLink::query()->where('old_url', '/files/pdf/c.pdf')->value('file_unas_url'))
        ->toBe('https://shop.unas.hu/shop_ordered/2/pic/pdf/c.pdf')
        ->and($calls)->toBe(['setStorage', 'getStorage', 'setStorage']);
});

test('retries storage upload without create_folder when the folder already exists', function () {
    config(['services.unas.api_key' => 'k', 'services.unas.base_url' => 'https://api.unas.eu/shop/']);

    $bodies = [];
    Http::fake(function (Request $request) use (&$bodies) {
        if (str_ends_with($request->url(), '/login')) {
            return Http::response('<Params><Token>t</Token></Params>');
        }

        $bodies[] = $request->body();

        // Как отвечает UNAS: HTTP 400 и обработка запроса прерывается
        return count($bodies) === 1
            ? Http::response('<StorageItems><StorageItem><Action>create_folder</Action><Status>error</Status><Error><![CDATA[Folder already exists!]]></Error></StorageItem></StorageItems>', 400)
            : Http::response('<StorageItems><StorageItem><Action>upload_file</Action><Status>ok</Status></StorageItem></StorageItems>');
    });

    $client = app(UnasApiClient::class);
    $results = $client->uploadStorageFiles('pdf', [['name' => 'a.pdf', 'url' => 'https://www.florapack.hu/files/pdf/a.pdf']]);

    expect($results)->toBe([['status' => 'ok', 'error' => null]])
        ->and($bodies)->toHaveCount(2)
        ->and($bodies[1])->not->toContain('create_folder');

    // Папка запомнена — следующий запрос сразу без create_folder
    $client->uploadStorageFiles('pdf', [['name' => 'b.pdf', 'url' => 'https://www.florapack.hu/files/pdf/b.pdf']]);
    expect($bodies)->toHaveCount(3)->and($bodies[2])->not->toContain('create_folder');
});

test('storage limit error is readable and stops the remaining queued files', function () {
    config(['services.unas.api_key' => 'k', 'services.unas.base_url' => 'https://api.unas.eu/shop/']);
    Queue::fake();

    legacyProduct(['long_description' => '<img src="/files/editor/images/a.jpg"><a href="/files/pdf/b.pdf">B</a>']);
    app(LegacyLinkScanService::class)->scan([]);
    app(LegacyFileUploadService::class)->dispatch();

    Http::fake(fn (Request $request) => str_ends_with($request->url(), '/login')
        ? Http::response('<Params><Token>t</Token></Params>')
        : Http::response('<StorageItems><StorageItem><Action>upload_file</Action><Status>error</Status><Error><![CDATA[You have reached your storage limit! Your limit is: 524288000 MB]]></Error></StorageItem></StorageItems>', 400));

    app(LegacyFileUploadService::class)->upload(LegacyLink::query()->where('old_url', '/files/editor/images/a.jpg')->get());

    $errors = LegacyFileUploadService::query()->pluck('file_error', 'old_url');
    expect(LegacyFileUploadService::query()->pluck('file_status')->unique()->all())->toBe([LegacyLink::FILE_ERROR])
        ->and($errors['/files/pdf/b.pdf'])->toContain('You have reached your storage limit');
});

test('description sync queues only uploaded products whose rewritten description changed', function () {
    Queue::fake();

    legacyCategory(['legacy_id' => 182, 'sef_url' => 'akvarium-vilagitas', 'unas_id' => 777]);
    $withLink = legacyProduct(['unas_id' => 1, 'long_description' => '<a href="https://www.florapack.hu/termekek/x/c/182">X</a>']);
    $withoutLink = legacyProduct(['unas_id' => 2, 'long_description' => '<p>Nincs link</p>']);
    $notUploaded = legacyProduct(['long_description' => '<a href="https://www.florapack.hu/termekek/x/c/182">X</a>']);

    app(LegacyLinkScanService::class)->scan([]);
    $result = app(LegacyProductUploadService::class)->dispatch(LegacyProduct::query(), LegacyProductUploadService::MODE_DESCRIPTION);

    expect($result['products'])->toBe(1);
    Queue::assertPushed(UploadLegacyProductsToUnas::class, fn ($job) => $job->productIds === [$withLink->id] && $job->mode === LegacyProductUploadService::MODE_DESCRIPTION);

    // Для товара без ссылок хэш сохранён сразу — в следующий раз он не проверяется заново
    expect($withoutLink->fresh()->unas_description_hash)->not->toBeNull()
        ->and($notUploaded->fresh()->unas_description_hash)->toBeNull();

    $payload = app(LegacyProductUploadService::class)->descriptionPayload($withLink->fresh());
    expect($payload['Action'])->toBe('modify')
        ->and($payload['Description']['Long'])->toBe('<a href="/akvarium-vilagitas">X</a>');
});
