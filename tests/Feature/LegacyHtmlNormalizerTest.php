<?php

use App\Models\LegacyLink;
use App\Models\LegacyProduct;
use App\Services\LegacyFileUploadService;
use App\Services\LegacyLinkRewriter;
use App\Services\LegacyLinkScanService;
use App\Services\LegacyProductUploadService;
use App\Support\LegacyHtmlNormalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('normalizes legacy description html', function () {
    $html = '<h1 style="text-align: center;">Cím</h1>'
        .'<h3><span style="font-size:20px;"><span style="color:#3498db;"><strong><span style="font-family:&quot;Calibri&quot;,sans-serif">Oase </span></strong></span></span></h3>'
        .'<p class="MsoNormal" style="margin: 0cm; line-height: 1.5;">Szöveg<o:p></o:p></p>'
        .'<p>&nbsp;</p><p><br></p>'
        .'<p>A&nbsp;&nbsp;&nbsp; B 10&nbsp;m3 <font color="red" face="Arial">piros</font><a href="/x"><strong> </strong></a></p>'
        .'<p><img src="/a.jpg" style="width: 100%; height: 100%;"><img src="/b.jpg" width="180" height="130"></p>'
        .'<!-- megjegyzés -->'
        .'<table width="714"><colgroup><col width="163"></colgroup><tbody><tr height="19" style="height:14.0pt"><td style="width:63pt; text-align: center;">1</td></tr></tbody></table>'
        .'<p><iframe width="560" height="315" src="https://www.youtube.com/embed/abc"></iframe></p>';

    $result = LegacyHtmlNormalizer::normalize($html);

    expect($result)
        ->toContain('<h2 style="text-align:center">Cím</h2>')
        ->toContain('<h3><span style="color:#3498db"><strong>Oase </strong></span></h3>')
        ->toContain('<p>Szöveg</p>')
        ->not->toContain('<p>&nbsp;</p>')
        ->not->toContain('<p><br></p>')
        ->toContain("A B 10\u{00A0}m3 <span style=\"color:red\">piros</span> </p>") // одиночный nbsp остаётся (символом)
        ->toContain('<img src="/a.jpg" style="width:100%;max-width:100%;height:auto">')
        ->toContain('<img src="/b.jpg" style="width:180px;max-width:100%;height:auto">')
        ->not->toContain('megjegyzés')
        ->toContain('<div style="overflow-x:auto"><table><tbody><tr><td style="text-align:center">1</td></tr></tbody></table></div>')
        ->toContain('<iframe width="560" height="315" src="https://www.youtube.com/embed/abc" style="max-width:100%"></iframe>')
        ->not->toContain('font-family')
        ->not->toContain('Mso');

    expect(LegacyHtmlNormalizer::normalize($result))->toBe($result)
        ->and(LegacyHtmlNormalizer::normalize(null))->toBeNull()
        ->and(LegacyHtmlNormalizer::normalize('<p>Egyszerű <strong>szöveg</strong></p>'))->toBe('<p>Egyszerű <strong>szöveg</strong></p>');
});

test('drops text colors that are unreadable on the white Oberon background', function () {
    $html = '<p><span style="color:#99ffff;">Halvány</span> <span style="color:#3498db;">Kék</span> <font color="yellow">Sárga</font></p>'
        .'<table><tr><td style="background-color:#003399"><span style="color:#ffffff">Fehér sötét háttéren</span></td></tr></table>'
        .'<p style="background-color:#ccffff"><span style="color:white">Fehér világos háttéren</span></p>'
        .'<p><span style="color: null;">Hibás</span> <span style="color:#7f8c8d">Szürke</span></p>';

    expect(LegacyHtmlNormalizer::normalize($html))
        ->toContain('<p>Halvány <span style="color:#3498db">Kék</span> Sárga</p>')
        ->toContain('<td style="background-color:#003399"><span style="color:#ffffff">Fehér sötét háttéren</span></td>')
        ->toContain('<p style="background-color:#ccffff">Fehér világos háttéren</p>')
        ->toContain('<p>Hibás <span style="color:#7f8c8d">Szürke</span></p>');
});

test('attached documents go to the top of the description and point to UNAS storage once uploaded', function () {
    $product = LegacyProduct::create([
        'legacy_id' => 1794, 'legacy_version_id' => 1, 'sku' => '87949', 'name' => 'HighLine', 'sef_url' => 'highline', 'unas_id' => 5,
        'long_description' => '<p style="font-family:Calibri">Leírás <a href="https://www.florapack.hu/files/products/files/1794/meglevo.pdf">PDF</a></p>',
        'attachments' => [
            ['name' => 'oase-highline-aquariumok-002xp.pdf', 'title' => 'Oase HighLine akváriumok - használati útmutató'],
            ['name' => 'meglevo.pdf', 'title' => 'Már a leírásban van'],
            ['name' => 'velda utmutato.pdf', 'title' => null],
            ['name' => 'hianyzo.pdf', 'title' => 'Nincs meg a régi oldalon sem'],
        ],
    ]);

    app(LegacyLinkScanService::class)->scan([]);
    LegacyLink::query()->where('old_url', '/files/products/files/1794/hianyzo.pdf')->first()->update(['file_status' => LegacyLink::FILE_NOT_FOUND]);

    $link = LegacyLink::query()->where('old_url', '/files/products/files/1794/oase-highline-aquariumok-002xp.pdf')->first();
    expect($link)->not->toBeNull()
        ->and(LegacyLink::query()->where('old_url', '/files/products/files/1794/velda utmutato.pdf')->exists())->toBeTrue()
        ->and(LegacyFileUploadService::storageTarget($link))->toBe(['folder' => 'termek-fajlok', 'name' => '1794-oase-highline-aquariumok-002xp.pdf']);

    $link->update(['file_status' => LegacyLink::FILE_UPLOADED, 'file_unas_url' => 'https://shop.unas.hu/shop_ordered/1/pic/termek-fajlok/1794-oase-highline-aquariumok-002xp.pdf']);
    app(LegacyLinkRewriter::class)->flush();

    $long = app(LegacyProductUploadService::class)->descriptions($product->fresh())['Long'];

    expect($long)->toStartWith('<p><strong>Csatolmányok</strong></p><p><a href="https://shop.unas.hu/shop_ordered/1/pic/termek-fajlok/1794-oase-highline-aquariumok-002xp.pdf" target="_blank">Oase HighLine akváriumok - használati útmutató</a></p>')
        ->toContain('https://www.florapack.hu/files/products/files/1794/velda%20utmutato.pdf" target="_blank">velda utmutato.pdf</a>') // ещё не загружен
        ->not->toContain('Már a leírásban van')
        ->not->toContain('hianyzo.pdf')                   // 404 и на старом сайте — не показываем
        ->toContain('<p>Leírás <a href=')
        ->not->toContain('Calibri');
});
