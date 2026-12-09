<?php

namespace App\Filament\Resources\LegacyCatalog\Pages;

use App\Filament\Resources\LegacyCatalog\LegacyLinkResource;
use App\Models\LegacyLink;
use App\Services\LegacyFileUploadService;
use App\Services\LegacyLinkScanService;
use App\Services\LegacyRedirectExportService;
use Filament\Actions\Action;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Throwable;

class ListLegacyLinks extends ListRecords
{
    protected static string $resource = LegacyLinkResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('scan')
                ->label('Linkek gyűjtése')
                ->icon('heroicon-o-magnifying-glass')
                ->requiresConfirmation()
                ->modalDescription('Végignézi a termékek és kategóriák leírásait, összegyűjti a régi oldalra (florapack.hu) mutató linkeket, és megkeresi a termék/kategória linkek új célját. A kézi beállítások megmaradnak.')
                ->action(function (LegacyLinkScanService $service): void {
                    try {
                        $result = $service->scan();
                    } catch (Throwable $exception) {
                        Notification::make()->title('Hiba')->body($exception->getMessage())->danger()->send();

                        return;
                    }

                    $statuses = collect($result['statuses'])
                        ->map(fn (int $count, string $status): string => (LegacyLink::STATUS_LABELS[$status] ?? $status).": {$count}")
                        ->implode("\n");

                    Notification::make()
                        ->title('Linkek összegyűjtve')
                        ->body("{$result['links']} egyedi link ({$result['created']} új, {$result['removed']} megszűnt), {$result['usages']} előfordulás.\n{$statuses}")
                        ->success()
                        ->duration(20000)
                        ->send();
                }),
            Action::make('refresh_statuses')
                ->label('Állapotok frissítése')
                ->icon('heroicon-o-arrow-path')
                ->color('gray')
                ->action(function (LegacyLinkScanService $service): void {
                    $changed = $service->refreshStatuses();
                    Notification::make()->title('Állapotok frissítve')->body("{$changed} link állapota változott.")->success()->send();
                }),
            Action::make('check_files')
                ->label('Fájlok ellenőrzése')
                ->icon('heroicon-o-document-magnifying-glass')
                ->color('gray')
                ->requiresConfirmation()
                ->modalDescription('Lekéri a régi oldalról minden fájl méretét (HEAD kérés), és megjelöli a nem létezőket (404). Kb. 1 perc.')
                ->action(function (LegacyFileUploadService $service): void {
                    set_time_limit(600);
                    $result = $service->checkSizes();

                    Notification::make()
                        ->title('Fájlok ellenőrizve')
                        ->body("{$result['checked']} fájl: {$result['found']} elérhető (".number_format($result['bytes'] / 1048576, 1, ',', ' ')." MB), {$result['not_found']} nem létezik.")
                        ->success()
                        ->duration(20000)
                        ->send();
                }),
            Action::make('upload_files')
                ->label('Fájlok feltöltése a UNAS-ba')
                ->icon('heroicon-o-arrow-up-tray')
                ->requiresConfirmation()
                ->modalDescription(function (): string {
                    $pending = LegacyFileUploadService::query()->where(fn ($q) => $q->whereNull('file_status')->orWhere('file_status', LegacyLink::FILE_ERROR));
                    $max = LegacyFileUploadService::maxBytes();
                    $ok = (clone $pending)->where(fn ($q) => $q->whereNull('file_size')->orWhere('file_size', '<=', $max));
                    $tooLarge = (clone $pending)->where('file_size', '>', $max)->count();

                    return sprintf(
                        'Feltöltésre vár: %d fájl, kb. %s MB (méret nélküli fájlok nem számolva — előbb futtasd a „Fájlok ellenőrzése” gombot). %d fájl nagyobb %d MB-nál, ezek kimaradnak. Ellenőrizd, hogy a UNAS tárhelyen van-e elég hely!',
                        $ok->count(),
                        number_format((int) $ok->sum('file_size') / 1048576, 1, ',', ' '),
                        $tooLarge,
                        $max / 1048576,
                    );
                })
                ->action(fn () => LegacyLinkResource::dispatchFileUpload()),
            Action::make('sync_all')
                ->label('Leírások frissítése a UNAS-ban')
                ->icon('heroicon-o-cloud-arrow-up')
                ->requiresConfirmation()
                ->modalDescription('Minden feltöltött termék és kategória leírását újraszámolja a linktábla alapján, és csak azokat küldi el a UNAS-ba, amelyek megváltoztak (terméknél csak a leírást).')
                ->action(fn () => LegacyLinkResource::syncDescriptions()),
            Action::make('export_redirects')
                ->label('301 átirányítások (CSV)')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->modalHeading('301 átirányítások letöltése')
                ->modalDescription('Régi florapack.hu címek → új UNAS címek (termékek, kategóriák, oldalak, hírek, galériák, gyártók, valamint a „Kézi cél” beállítások). Importálás: UNAS admin → Marketing → Keresőoptimalizálás → URL kezelés → Átirányítás → Feltölt. A domain átállítása előtt töltsd le újra, hogy a legfrissebb beállítások kerüljenek bele.')
                ->modalSubmitActionLabel('Letöltés')
                ->schema([
                    Toggle::make('full_url')
                        ->label('Régi cím teljes URL-ként (https://www.florapack.hu/…)')
                        ->helperText('Ha a UNAS a relatív címet (/termek/…) nem fogadja el.'),
                    Toggle::make('with_files')
                        ->label('Fájlok is (régi /files/… → shop.unas.hu tárhely)')
                        ->helperText('Külső domainre mutató cél — csak ha a UNAS engedi.'),
                ])
                ->action(function (array $data, LegacyRedirectExportService $service) {
                    $rows = $service->rows($service->routes(), (bool) ($data['with_files'] ?? false), ($data['full_url'] ?? false) ? 'https://www.florapack.hu' : null);

                    return response()->streamDownload(function () use ($rows): void {
                        $out = fopen('php://output', 'w');
                        fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM для Excel
                        fputcsv($out, ['Régi URL', 'Új URL', 'Típus'], ';', '"', '');

                        foreach ($rows as $row) {
                            fputcsv($out, [$row['old'], $row['new'], $row['type']], ';', '"', '');
                        }

                        fclose($out);
                    }, 'florapack-301-atiranyitasok.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
                }),
        ];
    }
}
