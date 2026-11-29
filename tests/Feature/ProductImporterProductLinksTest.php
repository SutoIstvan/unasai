<?php

use App\Filament\Imports\ProductImporter;
use App\Models\Product;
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
