<?php

use App\Filament\Imports\ProductImporter;
use App\Models\Product;
use App\Models\ProductParameter;
use Filament\Actions\Imports\Models\Import;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

test('CSV product IDs link imported products even when related rows arrive later', function () {
    $importer = new ProductImporter(new Import(), [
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

test('CSV product fields are imported as product parameters', function () {
    $importer = new ProductImporter(new Import(), [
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
