<?php

use App\Jobs\UploadProductFilesToUnas;
use App\Models\Product;
use App\Models\ProductFile;
use App\Services\ProductFileService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'services.unas.api_key' => 'test-api-key',
        'services.unas.base_url' => 'https://api.unas.eu/shop/',
        'services.unas.storage_folder' => 'csatolmanyok',
    ]);
});

function writeProductFilesCsv(): string
{
    $path = tempnam(sys_get_temp_dir(), 'pf');
    file_put_contents($path, implode("\n", [
        '"1","441","manual.pdf","Használati útmutató"',
        '"2","441","price list.pdf","Árlista"',
        '"3","443","manual.pdf","Használati útmutató"',
    ]));

    return $path;
}

test('imports CSV and prepends an idempotent Csatolmányok block', function () {
    $product = Product::create(['cikkszam' => 'A1', 'termek_nev' => 'Pump', 'csv_id' => 441, 'tulajdonsagok' => '<p>Leírás</p>']);
    $service = app(ProductFileService::class);

    $service->importCsv(writeProductFilesCsv());
    $service->syncProductLinks();
    $service->importCsv(writeProductFilesCsv());
    $service->syncProductLinks();

    expect(ProductFile::count())->toBe(3)
        ->and($product->fresh()->tulajdonsagok)->toBe(
            '<p><strong>Csatolmányok</strong></p>'
            .'<p><a href="https://www.florapack.hu/files/products/files/441/manual.pdf" target="_blank">Használati útmutató</a></p>'
            .'<p><a href="https://www.florapack.hu/files/products/files/441/price%20list.pdf" target="_blank">Árlista</a></p>'
            ."\n<p>Leírás</p>"
        );
});

test('uploads each filename once and switches product links to UNAS URLs', function () {
    $first = Product::create(['cikkszam' => 'A1', 'termek_nev' => 'Pump 1', 'csv_id' => 441, 'tulajdonsagok' => '<p>Egy</p>']);
    $second = Product::create(['cikkszam' => 'A2', 'termek_nev' => 'Pump 2', 'csv_id' => 443, 'tulajdonsagok' => '<p>Kettő</p>']);
    $service = app(ProductFileService::class);
    $service->importCsv(writeProductFilesCsv());

    $setStorageBody = null;
    Http::fake(function (Request $request) use (&$setStorageBody) {
        return match (true) {
            str_ends_with($request->url(), '/login') => Http::response('<Params><Token>t</Token></Params>'),
            str_ends_with($request->url(), '/setStorage') => (function () use ($request, &$setStorageBody) {
                $setStorageBody = $request->body();

                return Http::response('<StorageItems>'
                    .'<StorageItem><Action>create_folder</Action><Status>error</Status><Error>exists</Error></StorageItem>'
                    .'<StorageItem><Action>upload_file</Action><Status>ok</Status></StorageItem>'
                    .'<StorageItem><Action>upload_file</Action><Status>error</Status><Error>Download failed</Error></StorageItem>'
                    .'</StorageItems>');
            })(),
            str_ends_with($request->url(), '/getStorage') => Http::response('<StorageItems><StorageItem><Type>file</Type>'
                .'<Name><![CDATA[manual.pdf]]></Name>'
                .'<Url><![CDATA[https://shop.unas.hu/shop_ordered/1/pic/csatolmanyok/manual.pdf]]></Url>'
                .'</StorageItem></StorageItems>'),
            default => Http::response('', 404),
        };
    });

    $result = $service->uploadToUnas(ProductFile::pluck('id')->all());

    expect($result['uploaded'])->toBe(1)
        ->and($result['failed'])->toBe(1)
        ->and(substr_count($setStorageBody, '<Action>upload_file</Action>'))->toBe(2)
        ->and($setStorageBody)->toContain('<Action>create_folder</Action><Folder>csatolmanyok</Folder>')
        ->and(ProductFile::where('filename', 'manual.pdf')->pluck('upload_status')->unique()->all())->toBe([ProductFile::STATUS_UPLOADED])
        ->and(ProductFile::where('filename', 'price list.pdf')->value('error'))->toBe('Download failed')
        ->and($first->fresh()->tulajdonsagok)->toContain('href="https://shop.unas.hu/shop_ordered/1/pic/csatolmanyok/manual.pdf"')
        ->and($first->fresh()->tulajdonsagok)->toContain('href="https://www.florapack.hu/files/products/files/441/price%20list.pdf"')
        ->and($second->fresh()->tulajdonsagok)->toContain('csatolmanyok/manual.pdf')
        ->and($second->fresh()->tulajdonsagok)->not->toContain('florapack.hu');
});

test('dispatches one job per batch of unique filenames', function () {
    Queue::fake();
    config(['services.unas.storage_batch_size' => 1]);
    $service = app(ProductFileService::class);
    $service->importCsv(writeProductFilesCsv());

    $result = $service->dispatchUpload(ProductFile::pluck('id')->all());

    expect($result)->toBe(['files' => 2, 'jobs' => 2])
        ->and(ProductFile::where('upload_status', ProductFile::STATUS_QUEUED)->count())->toBe(3);
    Queue::assertPushed(UploadProductFilesToUnas::class, 2);
});
