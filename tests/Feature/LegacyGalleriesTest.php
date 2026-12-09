<?php

use App\Models\LegacyGallery;
use App\Models\LegacyLink;
use App\Models\LegacyProduct;
use App\Services\LegacyFileUploadService;
use App\Services\LegacyGalleryUploadService;
use App\Services\LegacyLinkRewriter;
use App\Services\LegacyLinkScanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

function biorbGallery(): LegacyGallery
{
    return LegacyGallery::create([
        'legacy_id' => 7,
        'title' => 'biOrb dizájn akváriumok',
        'sef_url' => 'biorb-dizajn-akvariumok',
        'description' => '<p>biOrb <a href="https://www.florapack.hu/kepgaleria">Galériák</a></p>',
        'images' => [
            ['path' => '/files/galleries/images/original/7/biorb 101.jpg', 'alt' => 'biorb 101.jpg', 'title' => 'biOrb Classic'],
            ['path' => '/files/galleries/images/original/7/biorb-102.jpg', 'alt' => null, 'title' => null],
        ],
        'meta_title' => 'biOrb akváriumok',
    ]);
}

test('gallery images become file links stored in the storage root (galeria- prefix); uploads are blocked until they are in storage', function () {
    config(['services.unas.api_key' => 'k', 'services.unas.base_url' => 'https://api.unas.eu/shop/']);
    $gallery = biorbGallery();
    LegacyProduct::create([
        'legacy_id' => 1, 'legacy_version_id' => 1, 'sku' => 'A1', 'name' => 'Termék', 'sef_url' => 'termek',
        'long_description' => '<a href="https://www.florapack.hu/kepgaleria/7/biorb-dizajn-akvariumok">Galéria</a>',
    ]);

    app(LegacyLinkScanService::class)->scan([]);

    $image = LegacyLink::query()->where('old_url', '/files/galleries/images/original/7/biorb 101.jpg')->first();
    $galleryLink = LegacyLink::query()->where('old_url', '/kepgaleria/7/biorb-dizajn-akvariumok')->first();

    expect($image->type)->toBe(LegacyLink::TYPE_FILE)
        ->and($image->usages()->value('source_type'))->toBe('gallery')
        ->and(LegacyFileUploadService::storageTarget($image))->toBe(['folder' => '', 'name' => 'galeria-7-biorb-101.jpg'])
        ->and($galleryLink->target->is($gallery))->toBeTrue()
        ->and($galleryLink->status)->toBe(LegacyLink::STATUS_WAITING)
        ->and(LegacyLink::query()->where('old_url', '/kepgaleria')->value('status'))->toBe(LegacyLink::STATUS_AUTO);

    Http::fake();
    app(LegacyGalleryUploadService::class)->dispatch([$gallery->id]);

    expect($gallery->fresh())
        ->unas_status->toBe(LegacyGallery::UNAS_ERROR)
        ->unas_error->toContain('2 kép');
    Http::assertNothingSent();
});

test('uploads a gallery as a subpage of the auto-created Képgaléria section', function () {
    config(['services.unas.api_key' => 'k', 'services.unas.base_url' => 'https://api.unas.eu/shop/']);
    $gallery = biorbGallery();
    LegacyProduct::create([
        'legacy_id' => 1, 'legacy_version_id' => 1, 'sku' => 'A1', 'name' => 'Termék', 'sef_url' => 'termek',
        'long_description' => '<a href="https://www.florapack.hu/kepgaleria/7/biorb-dizajn-akvariumok">Galéria</a>',
    ]);
    app(LegacyLinkScanService::class)->scan([]);

    LegacyLink::query()->where('type', LegacyLink::TYPE_FILE)->get()->each(fn (LegacyLink $link) => $link->update([
        'file_status' => LegacyLink::FILE_UPLOADED,
        'file_unas_url' => 'https://shop.unas.hu/shop_ordered/14673/pic/'.LegacyFileUploadService::storageTarget($link)['name'],
    ]));

    $requests = [];
    $contentId = 500;
    Http::fake(function (Request $request) use (&$requests, &$contentId) {
        if (str_ends_with($request->url(), '/login')) {
            return Http::response('<Params><Token>t</Token></Params>');
        }

        $endpoint = basename($request->url());
        $requests[$endpoint][] = $request->body();

        if ($endpoint === 'setPageContent') {
            $items = '';

            for ($i = substr_count($request->body(), '<PageContent>'); $i > 0; $i--) {
                $items .= '<PageContent><Id>'.(++$contentId).'</Id><Status>ok</Status></PageContent>';
            }

            return Http::response("<PageContents>{$items}</PageContents>");
        }

        return match ($endpoint) {
            'getPage' => Http::response('<Pages><Page><Id>1</Id><Name>Kapcsolat</Name><SefUrl>kapcsolat</SefUrl></Page></Pages>'),
            default => Http::response('<Pages><Page><Id>'.(count($requests['setPage']) === 1 ? 900 : 901).'</Id><Status>ok</Status></Page></Pages>'),
        };
    });

    app(LegacyGalleryUploadService::class)->dispatch([$gallery->id]); // queue=sync

    [$sectionContent, $galleryContents, $listing] = $requests['setPageContent'];
    [$sectionPage, $galleryPage] = $requests['setPage'];

    expect($sectionPage)->toContain('<Name>Képgaléria</Name>')->toContain('<SefUrl>kepgaleria</SefUrl>')->toContain('<Id>501</Id>')
        ->and($galleryContents)->toContain('<Type>normal</Type>')
        ->toContain('href="/kepgaleria"')
        ->toContain('<Type>image_gallery</Type>')
        ->toContain('<URL>https://shop.unas.hu/shop_ordered/14673/pic/galeria-7-biorb-101.jpg</URL>')
        ->toContain('<AltName>biOrb Classic</AltName>')                  // alt = имя файла → title
        ->toContain('<AltName>biOrb dizájn akváriumok</AltName>')       // нет подписи → название галереи
        ->and($galleryPage)->toContain('<Parent>900</Parent>')
        ->toContain('<SefUrl>biorb-dizajn-akvariumok</SefUrl>')
        ->toContain('<Contents><Content><Id>502</Id></Content><Content><Id>503</Id></Content></Contents>')
        ->toContain('<Meta><Title>biOrb akváriumok</Title></Meta>')
        ->and($listing)->toContain('<Action>modify</Action><Id>501</Id>')
        ->toContain('href="/biorb-dizajn-akvariumok"');

    expect($gallery->fresh())
        ->unas_page_id->toBe(901)
        ->unas_content_id->toBe(502)
        ->unas_gallery_content_id->toBe(503)
        ->unas_status->toBe(LegacyGallery::UNAS_UPLOADED);

    expect(app(LegacyLinkRewriter::class)->rewrite('<a href="https://www.florapack.hu/kepgaleria/7/biorb-dizajn-akvariumok">G</a>'))
        ->toBe('<a href="/biorb-dizajn-akvariumok">G</a>')
        ->and(app(LegacyGalleryUploadService::class)->dispatchChangedDescriptions()['galleries'])->toBe(0);
});
