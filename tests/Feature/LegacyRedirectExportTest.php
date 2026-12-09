<?php

use App\Models\LegacyCategory;
use App\Models\LegacyGallery;
use App\Models\LegacyLink;
use App\Models\LegacyManufacturer;
use App\Models\LegacyNews;
use App\Models\LegacyPage;
use App\Models\LegacyProduct;
use App\Services\LegacyRedirectExportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

test('builds 301 redirects from old routes, links, manufacturers and system pages', function () {
    $category = LegacyCategory::create(['legacy_id' => 2, 'name' => 'Kerti tó', 'depth' => 1, 'sef_url' => 'kerti-to', 'unas_id' => 10]);
    $manufacturer = LegacyManufacturer::create(['legacy_id' => 69, 'name' => 'OASE - Kerti tó', 'active' => true]);
    $product = LegacyProduct::create(['legacy_id' => 50, 'legacy_version_id' => 1, 'sku' => 'A1', 'name' => 'Szivattyú', 'sef_url' => 'oase-aquamax-eco-8000-50740', 'unas_id' => 99, 'manufacturer_id' => $manufacturer->id]);
    LegacyProduct::create(['legacy_id' => 50, 'legacy_version_id' => 2, 'sku' => 'A2', 'name' => 'Szivattyú 2', 'sef_url' => 'oase-aquamax-eco-8000-50740-2', 'unas_id' => 98]);
    DB::table('legacy_category_product')->insert(['legacy_product_id' => $product->id, 'legacy_category_id' => $category->id, 'is_base' => true, 'sort' => 0]);
    LegacyPage::create(['legacy_id' => 7, 'title' => 'Jó tudni', 'sef_url' => 'jo-tudni', 'unas_page_id' => 5]);
    LegacyNews::create(['legacy_id' => 4, 'title' => 'Hír', 'sef_url' => 'filtoclear-oc', 'unas_content_id' => 6]);
    LegacyGallery::create(['legacy_id' => 7, 'title' => 'biOrb', 'sef_url' => 'biorb-dizajn-akvariumok', 'unas_page_id' => 8]);

    LegacyLink::create(['old_url' => '/termek/torolt-termek-123', 'url_hash' => LegacyLink::hashFor('/termek/torolt-termek-123'), 'type' => 'product', 'target_url' => '/kerti-to']);
    LegacyLink::create(['old_url' => '/oldal/koronavirus', 'url_hash' => LegacyLink::hashFor('/oldal/koronavirus'), 'type' => 'page', 'unlink' => true]);
    LegacyLink::create(['old_url' => '/files/pdf/a.pdf', 'url_hash' => LegacyLink::hashFor('/files/pdf/a.pdf'), 'type' => 'file', 'file_status' => 'uploaded', 'file_unas_url' => 'https://shop.unas.hu/shop_ordered/14673/pic/a.pdf']);

    $routes = [
        (object) ['type' => 'product', 'id' => 50, 'url' => 'oase-aquamax-eco-8000-premium-50740-'],
        (object) ['type' => 'category', 'id' => 2, 'url' => 'kerti-to'],
        (object) ['type' => 'page', 'id' => 7, 'url' => 'jo-tudni'],
        (object) ['type' => 'page', 'id' => 2, 'url' => 'kezdolap'],
        (object) ['type' => 'news', 'id' => 4, 'url' => 'az-oase-filtoclear'],
        (object) ['type' => 'gallery', 'id' => 7, 'url' => 'biorb-dizajn-akvariumok'],
        (object) ['type' => 'gallery', 'id' => 5, 'url' => 'vasarloink-tavai'],
    ];

    $rows = collect(app(LegacyRedirectExportService::class)->rows($routes))->pluck('new', 'old');

    expect($rows->all())->toMatchArray([
        '/termek/oase-aquamax-eco-8000-premium-50740-' => '/oase-aquamax-eco-8000-50740', // первая версия товара
        '/termekek/kerti-to/c/2' => '/kerti-to',
        '/oldal/jo-tudni' => '/jo-tudni',
        '/oldal/kezdolap' => '/',
        '/hir/4/az-oase-filtoclear' => '/filtoclear-oc',
        '/kepgaleria/7/biorb-dizajn-akvariumok' => '/biorb-dizajn-akvariumok',
        '/kepgaleria/5/vasarloink-tavai' => '/kepgaleria', // галерея не перенесена
        '/hir' => '/hirek',
        '/termek/torolt-termek-123' => '/kerti-to',
        '/termekek/gyarto/oase-kerti-to/69' => '/kerti-to',
        '/kosar' => '/shop_cart.php',
    ])
        ->and($rows->has('/hirek'))->toBeFalse()          // тот же адрес — переадресация не нужна
        ->and($rows->has('/oldal/koronavirus'))->toBeFalse()
        ->and($rows->has('/files/pdf/a.pdf'))->toBeFalse();

    $full = collect(app(LegacyRedirectExportService::class)->rows($routes, true, 'https://www.florapack.hu'))->pluck('new', 'old');

    expect($full['https://www.florapack.hu/files/pdf/a.pdf'])->toBe('https://shop.unas.hu/shop_ordered/14673/pic/a.pdf')
        ->and($full['https://www.florapack.hu/termekek/kerti-to/c/2'])->toBe('/kerti-to');
});
