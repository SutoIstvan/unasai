<?php

use App\Models\LegacyLink;
use App\Models\LegacyPage;
use App\Models\LegacyProduct;
use App\Services\LegacyLinkRewriter;
use App\Services\LegacyLinkScanService;
use App\Services\LegacyPageUploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

function legacyPage(array $attributes = []): LegacyPage
{
    static $legacyId = 0;
    $legacyId++;

    return LegacyPage::create($attributes + [
        'legacy_id' => $legacyId,
        'title' => 'Oldal '.$legacyId,
        'sef_url' => 'oldal-'.$legacyId,
        'content' => '<p>Tartalom</p>',
    ]);
}

test('uploads a page as content element + menu page and resolves /oldal/ links to it', function () {
    config(['services.unas.api_key' => 'k', 'services.unas.base_url' => 'https://api.unas.eu/shop/']);

    $katalogus = legacyPage([
        'title' => 'Katalógus: Oase, Pontec',
        'menu_title' => 'Katalógus',
        'sef_url' => 'katalogus-oase-pontec-biorb-eden-stb',
        'menu' => true,
        'meta_title' => 'Katalógusok',
        'content' => '<p><a href="https://www.florapack.hu/oldal/jo-tudni">Jó tudni</a></p>',
    ]);
    $joTudni = legacyPage(['title' => 'Jó tudni', 'sef_url' => 'jo-tudni']);
    $home = legacyPage(['title' => 'Kezdőlap', 'sef_url' => 'kezdolap', 'front_page' => true]);
    LegacyProduct::create([
        'legacy_id' => 1, 'legacy_version_id' => 1, 'sku' => 'A1', 'name' => 'Termék', 'sef_url' => 'termek',
        'long_description' => '<a href="https://www.florapack.hu/oldal/katalogus-oase-pontec-biorb-eden-stb">Katalógus</a>',
    ]);

    app(LegacyLinkScanService::class)->scan([]);
    $link = LegacyLink::query()->where('old_url', '/oldal/katalogus-oase-pontec-biorb-eden-stb')->first();

    // Страница найдена, но ещё не в UNAS — ссылка пока не меняется
    expect($link->target->is($katalogus))->toBeTrue()
        ->and($link->status)->toBe(LegacyLink::STATUS_WAITING);

    $requests = [];
    $contentIds = [555, 556];
    Http::fake(function (Request $request) use (&$requests, &$contentIds) {
        if (str_ends_with($request->url(), '/login')) {
            return Http::response('<Params><Token>t</Token></Params>');
        }

        $requests[basename($request->url())][] = $request->body();

        if (str_ends_with($request->url(), '/setPageContent')) {
            return Http::response('<PageContents>'
                .'<PageContent><Id>555</Id><Action>add</Action><Status>ok</Status></PageContent>'
                .'<PageContent><Id>556</Id><Action>add</Action><Status>ok</Status></PageContent>'
                .'</PageContents>');
        }

        return Http::response('<Pages>'
            .'<Page><Id>777</Id><Action>add</Action><Status>ok</Status></Page>'
            .'<Page><Id>778</Id><Action>add</Action><Status>ok</Status></Page>'
            .'</Pages>');
    });

    $result = app(LegacyPageUploadService::class)->dispatch([$katalogus->id, $joTudni->id, $home->id]); // queue=sync

    expect($result['pages'])->toBe(2); // főoldal kimarad

    $content = $requests['setPageContent'][0];
    $page = $requests['setPage'][0];

    expect($content)->toContain('<Type>normal</Type>')
        ->toContain('<NormalContent>')
        ->toContain('<ContentIsHtml>yes</ContentIsHtml>')
        ->toContain('<Title>Katalógus: Oase, Pontec</Title>')
        ->and($page)->toContain('<Name>Katalógus</Name>')
        ->toContain('<SefUrl>katalogus-oase-pontec-biorb-eden-stb</SefUrl>')
        ->toContain('<Menu>yes</Menu>')
        ->toContain('<Contents><Content><Id>555</Id></Content></Contents>')
        ->toContain('<Meta><Title>Katalógusok</Title></Meta>')
        ->and($page)->not->toContain('kezdolap');

    expect($katalogus->fresh())
        ->unas_content_id->toBe(555)
        ->unas_page_id->toBe(777)
        ->unas_status->toBe(LegacyPage::UNAS_UPLOADED)
        ->and($home->fresh()->unas_status)->toBeNull();

    // Теперь ссылки на страницу ведут в UNAS
    expect($link->fresh()->computeStatus())->toBe(LegacyLink::STATUS_AUTO)
        ->and(app(LegacyLinkRewriter::class)->rewrite('<a href="https://www.florapack.hu/oldal/katalogus-oase-pontec-biorb-eden-stb">K</a>'))
        ->toBe('<a href="/katalogus-oase-pontec-biorb-eden-stb">K</a>');

    // Текст страницы «Katalógus» ссылался на «Jó tudni», которая теперь тоже в UNAS → текст изменился, его надо переслать
    expect(app(LegacyPageUploadService::class)->dispatchChangedDescriptions()['pages'])->toBe(1)
        ->and(end($requests['setPageContent']))->toContain('href="/jo-tudni"')
        ->and(end($requests['setPageContent']))->toContain('<Action>modify</Action><Id>555</Id>');
});
