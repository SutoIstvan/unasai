<?php

use App\Filament\Imports\ProductImporter;
use App\Models\Product;
use App\Models\ProductParameter;
use Filament\Actions\Imports\Models\Import;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

test('CSV product IDs link imported products even when related rows arrive later', function () {
    $importer = new ProductImporter(new Import, [
        'cikkszam' => 'product_number',
        'termek_nev' => 'name_hu',
    ], []);

    $importer([
        'product_number' => 'SOURCE-1',
        'name_hu' => 'Source product',
        'product_id' => '10',
        'attached_products' => '1647|1648|1659|1660',
    ]);

    $source = Product::query()->where('csv_id', 10)->firstOrFail();

    expect($source->additional_products)->toBe([1647, 1648, 1659, 1660])
        ->and($source->additionalProducts()->exists())->toBeFalse()
        ->and(DB::table('product_additional_products')
            ->where('product_id', $source->id)
            ->orderBy('related_csv_id')
            ->pluck('related_csv_id')
            ->all())->toBe([1647, 1648, 1659, 1660]);

    $importer([
        'product_number' => 'TARGET-1',
        'name_hu' => 'Target product',
        'product_id' => '1647',
        'attached_products' => '',
    ]);

    expect($source->additionalProducts()->pluck('products.csv_id')->all())->toBe([1647]);
});

test('YouTube video from CSV is appended to the end of the description', function () {
    $importer = new ProductImporter(new Import, [
        'cikkszam' => 'product_number',
        'termek_nev' => 'name_hu',
        'tulajdonsagok' => 'details_hu',
    ], []);

    $row = [
        'product_number' => 'VIDEO-1',
        'name_hu' => 'Video product',
        'details_hu' => '<p>Leírás</p>',
        'youtube_link_hu' => '-fQO3d81Q0c?si=qQQdgTodt1ElNSLx',
    ];

    $importer($row);

    $description = Product::query()->where('cikkszam', 'VIDEO-1')->value('tulajdonsagok');

    expect($description)->toStartWith('<p>Leírás</p>')
        ->and($description)->toContain('src="https://www.youtube.com/embed/-fQO3d81Q0c"')
        ->and($description)->toEndWith('</iframe></p>');

    // Повторный импорт не дублирует видео
    $importer($row);

    expect(substr_count(Product::query()->where('cikkszam', 'VIDEO-1')->value('tulajdonsagok'), 'youtube.com/embed/'))->toBe(1);
});

test('CSV stock column is imported as keszlet', function () {
    $importer = new ProductImporter(new Import, [
        'cikkszam' => 'product_number',
        'termek_nev' => 'name_hu',
    ], []);

    $importer([
        'product_number' => 'STOCK-1',
        'name_hu' => 'Stock product',
        'stock' => '12',
    ]);

    expect((float) Product::query()->where('cikkszam', 'STOCK-1')->value('keszlet'))->toBe(12.0);
});

test('zero in attached_products is ignored instead of failing the row', function () {
    $importer = new ProductImporter(new Import, [
        'cikkszam' => 'product_number',
        'termek_nev' => 'name_hu',
    ], []);

    $importer([
        'product_number' => 'ZERO-1',
        'name_hu' => 'Zero related',
        'product_id' => '20',
        'attached_products' => '0|26|68',
    ]);

    expect(Product::query()->where('cikkszam', 'ZERO-1')->firstOrFail()->additional_products)->toBe([26, 68]);
});

test('product variants sharing the CSV product ID are imported without csv_id', function () {
    $importer = new ProductImporter(new Import, [
        'cikkszam' => 'product_number',
        'termek_nev' => 'name_hu',
    ], []);

    $importer(['product_number' => '850549TR', 'name_hu' => 'Main', 'product_id' => '5301']);
    $importer(['product_number' => '850549TR-1', 'name_hu' => 'Variant', 'product_id' => '5301']);
    // Повторный импорт основного товара сохраняет его csv_id
    $importer(['product_number' => '850549TR', 'name_hu' => 'Main', 'product_id' => '5301']);

    expect(Product::query()->where('cikkszam', '850549TR')->value('csv_id'))->toBe(5301)
        ->and(Product::query()->where('cikkszam', '850549TR-1')->exists())->toBeTrue()
        ->and(Product::query()->where('cikkszam', '850549TR-1')->value('csv_id'))->toBeNull();
});

test('product_categories column overrides kategoria with the most specific category', function () {
    $parent = \App\Models\Category::create(['legacy_id' => '180', 'name' => 'Kártevő riasztók, csapdák']);
    \App\Models\Category::create(['legacy_id' => '240', 'name' => 'Pocok, Vakond', 'parent_id' => $parent->id]);

    $importer = new ProductImporter(new Import, [
        'cikkszam' => 'product_number',
        'termek_nev' => 'name_hu',
        'kategoria' => 'kategoria',
    ], []);

    $importer([
        'product_number' => 'CAT-1',
        'name_hu' => 'Vakondriasztó',
        'kategoria' => '180',
        'product_categories' => '240|180',
    ]);

    $importer([
        'product_number' => 'CAT-2',
        'name_hu' => 'Without product_categories',
        'kategoria' => '180',
        'product_categories' => '',
    ]);

    expect(Product::query()->where('cikkszam', 'CAT-1')->value('kategoria'))->toBe('240')
        ->and(Product::query()->where('cikkszam', 'CAT-2')->value('kategoria'))->toBe('180')
        ->and(ProductImporter::resolveProductCategory('180|240'))->toBe('240')
        ->and(ProductImporter::resolveProductCategory('999'))->toBe('999');
});

test('YouTube video ID is extracted from various formats', function (string $value, ?string $expected) {
    expect(ProductImporter::extractYoutubeVideoId($value))->toBe($expected);
})->with([
    ['WRXGJ-HxOc8', 'WRXGJ-HxOc8'],
    ['85EUVhmSKO0?si=udkHNACXBEoc4y-7', '85EUVhmSKO0'],
    ['https://www.youtube.com/watch?v=WRXGJ-HxOc8&t=10', 'WRXGJ-HxOc8'],
    ['https://youtu.be/WRXGJ-HxOc8?si=abc', 'WRXGJ-HxOc8'],
    ['https://www.youtube.com/embed/WRXGJ-HxOc8', 'WRXGJ-HxOc8'],
    ['', null],
    ['not a video', null],
]);

test('CSV product fields are imported as product parameters', function () {
    $importer = new ProductImporter(new Import, [
        'cikkszam' => 'product_number',
        'termek_nev' => 'name_hu',
        'unit' => 'unit',
        'weight' => 'weight',
        'manufacturer' => 'manufacturer',
        'shipping_time' => 'shipping_time',
    ], []);

    $importer([
        'product_number' => 'PRODUCT-1',
        'name_hu' => 'Product',
        'unit' => 'piece',
        'weight' => '1.5 kg',
        'manufacturer' => 'Example manufacturer',
        'shipping_time' => '2-3 days',
    ]);

    $product = Product::query()->where('cikkszam', 'PRODUCT-1')->firstOrFail();

    expect($product->parameters()
        ->orderBy('parameter_name')
        ->get(['parameter_name', 'parameter_type', 'parameter_value'])
        ->map(fn (ProductParameter $parameter): array => $parameter->only([
            'parameter_name',
            'parameter_type',
            'parameter_value',
        ]))
        ->all())->toBe([
            [
                'parameter_name' => 'Elérhetőség',
                'parameter_type' => 'text',
                'parameter_value' => '2-3 days',
            ],
            [
                'parameter_name' => 'Gyártó',
                'parameter_type' => 'text',
                'parameter_value' => 'Example manufacturer',
            ],
            [
                'parameter_name' => 'Rendelési egység',
                'parameter_type' => 'text',
                'parameter_value' => 'piece',
            ],
            [
                'parameter_name' => 'Súly',
                'parameter_type' => 'text',
                'parameter_value' => '1.5 kg',
            ],
        ]);
});

test('product_default_image from CSV is moved to the first place in kep_link together with its ALT', function () {
    $importer = new ProductImporter(new Import, [
        'cikkszam' => 'product_number',
        'termek_nev' => 'name_hu',
        'kep_link' => 'kep_link',
        'kep_alt_title' => 'kep_alt_title',
    ], []);

    $base = 'https://www.florapack.hu/files/products/images/original/1792/';

    $importer([
        'product_number' => '87950',
        'name_hu' => 'Oase HighLine 125',
        'kep_link' => "{$base}oase-highline-044.jpg|{$base}oase-highline-045.jpg|{$base}oase-highline-125-002.jpg",
        'kep_alt_title' => 'alt 1|alt 2|alt 3',
        'product_default_image' => 'oase-highline-125-002.jpg',
    ]);

    $product = Product::query()->where('cikkszam', '87950')->firstOrFail();

    expect($product->kep_link)->toBe("{$base}oase-highline-125-002.jpg|{$base}oase-highline-044.jpg|{$base}oase-highline-045.jpg")
        ->and($product->kep_alt_title)->toBe('alt 3|alt 1|alt 2');
});

test('kep_link is unchanged when product_default_image is already first or missing', function () {
    $links = 'https://x.hu/a.jpg|https://x.hu/b.jpg';

    expect(ProductImporter::moveDefaultImageFirst($links, 'A|B', 'a.jpg'))->toBe([$links, 'A|B'])
        ->and(ProductImporter::moveDefaultImageFirst($links, 'A|B', 'missing.jpg'))->toBe([$links, 'A|B'])
        // Если количество ALT не совпадает с картинками — ALT не трогаем
        ->and(ProductImporter::moveDefaultImageFirst($links, 'A', 'b.jpg'))->toBe(['https://x.hu/b.jpg|https://x.hu/a.jpg', 'A']);
});
