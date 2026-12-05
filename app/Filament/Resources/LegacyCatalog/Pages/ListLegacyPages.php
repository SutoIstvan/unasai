<?php

namespace App\Filament\Resources\LegacyCatalog\Pages;

use App\Filament\Resources\LegacyCatalog\LegacyCatalogActions;
use App\Filament\Resources\LegacyCatalog\LegacyPageResource;
use App\Models\LegacyPage;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Collection;

class ListLegacyPages extends ListRecords
{
    protected static string $resource = LegacyPageResource::class;

    protected function getHeaderActions(): array
    {
        return [
            LegacyCatalogActions::import(),
            Action::make('upload_all')
                ->label('Aktív oldalak feltöltése UNAS-ba')
                ->icon('heroicon-o-cloud-arrow-up')
                ->requiresConfirmation()
                ->modalDescription(fn (): string => 'Feltöltésre vár: '.$this->pendingIds()->count().' aktív oldal (nem feltöltött + hibás). A régi főoldal és az inaktív oldalak kimaradnak — azokat egyenként vagy kijelöléssel lehet feltölteni.')
                ->action(fn () => LegacyPageResource::dispatchUpload($this->pendingIds()->all())),
            Action::make('reset_unas')
                ->label('UNAS kapcsolat törlése')
                ->icon('heroicon-o-link-slash')
                ->color('danger')
                ->requiresConfirmation()
                ->modalDescription('Minden oldal UNAS azonosítója és státusza törlődik itt (a UNAS-ban semmi nem változik). Akkor használd, ha a UNAS-ban törölted az oldalakat, és újra fel kell tölteni őket.')
                ->action(function (): void {
                    $count = LegacyPage::query()->update([
                        'unas_page_id' => null, 'unas_content_id' => null, 'unas_status' => null,
                        'unas_error' => null, 'unas_uploaded_at' => null, 'unas_description_hash' => null,
                    ]);
                    Notification::make()->title('UNAS kapcsolat törölve')->body("{$count} oldal.")->success()->send();
                }),
        ];
    }

    /** @return Collection<int, int> */
    private function pendingIds(): Collection
    {
        return LegacyPage::query()
            ->where('active', true)
            ->where('front_page', false)
            ->where(fn ($q) => $q->whereNull('unas_status')->orWhere('unas_status', LegacyPage::UNAS_ERROR))
            ->pluck('id');
    }
}
