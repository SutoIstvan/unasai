<?php

use App\Models\LegacyLink;
use App\Models\LegacyNews;
use App\Models\LegacyProduct;
use App\Services\LegacyLinkRewriter;
use App\Services\LegacyLinkScanService;
use App\Services\LegacyNewsUploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

test('uploads news as blog posts into the Hírek page and resolves /hir/ and /hirek links', function () {
    config(['services.unas.api_key' => 'k', 'services.unas.base_url' => 'https://api.unas.eu/shop/', 'services.unas.news_author' => 'FloraPack']);

    $news = LegacyNews::create([
        'legacy_id' => 6,
        'title' => 'Oase LunAqua Connect 2025',
        'sef_url' => 'az-oase-lunaqua-connect-2025',
        'teaser' => '<p>Újdonság!</p>',
        'body' => '<p><img src="https://www.florapack.hu/files/editor/images/Cikkek/lunaqua.jpg"> <a href="https://www.florapack.hu/hirek">Hírek</a></p>',
        'published_at' => '2024-12-07 18:06:19', // UTC
        'meta_title' => 'LunAqua',
    ]);
    LegacyProduct::create([
        'legacy_id' => 1, 'legacy_version_id' => 1, 'sku' => 'A1', 'name' => 'Termék', 'sef_url' => 'termek',
        'long_description' => '<a href="https://www.florapack.hu/hir/6/az-oase-lunaqua-connect-2025">Hír</a>',
    ]);

    app(LegacyLinkScanService::class)->scan([]);
    $newsLink = LegacyLink::query()->where('old_url', '/hir/6/az-oase-lunaqua-connect-2025')->first();
    $listLink = LegacyLink::query()->where('old_url', '/hirek')->first();

    expect($newsLink->target->is($news))->toBeTrue()
        ->and($newsLink->status)->toBe(LegacyLink::STATUS_WAITING)
        ->and($listLink->status)->toBe(LegacyLink::STATUS_AUTO)
        ->and($listLink->usages()->value('source_type'))->toBe('news');

    // Картинка уже в хранилище UNAS → станет обложкой
    LegacyLink::query()->where('old_url', '/files/editor/images/Cikkek/lunaqua.jpg')->first()
        ->update(['file_status' => LegacyLink::FILE_UPLOADED, 'file_unas_url' => 'https://shop.unas.hu/shop_ordered/14673/pic/images/Cikkek-lunaqua.jpg']);

    $requests = [];
    $attached = '<Content><Id>3582251</Id></Content>';
    Http::fake(function (Request $request) use (&$requests, &$attached) {
        if (str_ends_with($request->url(), '/login')) {
            return Http::response('<Params><Token>t</Token></Params>');
        }

        $requests[basename($request->url())][] = $request->body();

        if (basename($request->url()) === 'setPage') {
            $attached = '<Content><Id>3582251</Id></Content><Content><Id>9001</Id></Content>';
        }

        return match (basename($request->url())) {
            'getPage' => Http::response('<Pages>'
                .'<Page><Id>140354</Id><Name>Kapcsolat</Name><SefUrl>kapcsolat</SefUrl><Contents><Content><Id>1</Id></Content></Contents></Page>'
                ."<Page><Id>930300</Id><Name>Hírek</Name><SefUrl>hirek</SefUrl><Contents>{$attached}</Contents></Page>"
                .'</Pages>'),
            'setPageContent' => Http::response('<PageContents><PageContent><Id>9001</Id><Action>add</Action><Status>ok</Status></PageContent></PageContents>'),
            default => Http::response('<Pages><Page><Id>930300</Id><Action>modify</Action><Status>ok</Status></Page></Pages>'),
        };
    });

    expect(app(LegacyNewsUploadService::class)->dispatch([$news->id])['news'])->toBe(1); // queue=sync

    $content = $requests['setPageContent'][0];
    $page = $requests['setPage'][0];

    expect($content)->toContain('<Type>blog</Type>')
        ->toContain('<SefUrl>az-oase-lunaqua-connect-2025</SefUrl>')
        ->toContain('<Author><Name>FloraPack</Name></Author>')
        ->toContain('<Publication>2024.12.07 19:06</Publication>') // Budapest
        ->toContain('<Lead>https://shop.unas.hu/shop_ordered/14673/pic/images/Cikkek-lunaqua.jpg</Lead>')
        ->toContain('<LeadIsHtml>yes</LeadIsHtml>')
        ->toContain('href="/hirek"')
        ->toContain('<Meta><Title>LunAqua</Title></Meta>')
        // Существующий блок страницы сохраняется, новая запись добавляется
        ->and($page)->toContain('<Action>modify</Action><Id>930300</Id><Lang>hu</Lang><Name>Hírek</Name><Type>normal</Type><Contents><Content><Id>3582251</Id></Content><Content><Id>9001</Id></Content></Contents>');

    expect($news->fresh())
        ->unas_content_id->toBe(9001)
        ->unas_status->toBe(LegacyNews::UNAS_UPLOADED);

    expect($newsLink->fresh()->computeStatus())->toBe(LegacyLink::STATUS_AUTO)
        ->and(app(LegacyLinkRewriter::class)->rewrite('<a href="https://www.florapack.hu/hir/6/az-oase-lunaqua-connect-2025#x">H</a>'))
        ->toBe('<a href="/az-oase-lunaqua-connect-2025#x">H</a>');

    // Повторная отправка: запись меняется, к странице повторно не привязывается
    $news->update(['body' => '<p>Új szöveg</p>']);
    expect(app(LegacyNewsUploadService::class)->dispatchChangedDescriptions()['news'])->toBe(1)
        ->and(end($requests['setPageContent']))->toContain('<Action>modify</Action><Id>9001</Id>')
        ->and($requests['setPage'])->toHaveCount(1);
});

test('marks news as error when the Hírek page does not exist in UNAS', function () {
    config(['services.unas.api_key' => 'k', 'services.unas.base_url' => 'https://api.unas.eu/shop/']);
    $news = LegacyNews::create(['legacy_id' => 2, 'title' => 'Pontec 2021', 'sef_url' => 'pontec-2021', 'body' => '<p>x</p>']);

    Http::fake(fn (Request $request) => str_ends_with($request->url(), '/login')
        ? Http::response('<Params><Token>t</Token></Params>')
        : Http::response('<Pages><Page><Id>1</Id><Name>Kapcsolat</Name><SefUrl>kapcsolat</SefUrl></Page></Pages>'));

    app(LegacyNewsUploadService::class)->dispatch([$news->id]);

    expect($news->fresh())
        ->unas_status->toBe(LegacyNews::UNAS_ERROR)
        ->unas_error->toContain('/hirek');
    Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/setPageContent'));
});
