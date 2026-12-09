<?php

namespace App\Filament\Resources\LegacyCatalog\Pages;

use App\Filament\Resources\LegacyCatalog\LegacyCatalogActions;
use App\Filament\Resources\LegacyCatalog\LegacyNewsResource;
use App\Models\LegacyNews;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Collection;

class ListLegacyNews extends ListRecords
{
    protected static string $resource = LegacyNewsResource::class;

    protected function getHeaderActions(): array
    {
        return [
            LegacyCatalogActions::import(),
            Action::make('upload_all')
                ->label('Hírek feltöltése UNAS-ba')
                ->icon('heroicon-o-cloud-arrow-up')
                ->requiresConfirmation()
                ->modalDescription(fn (): string => 'Feltöltésre vár: '.$this->pendingIds()->count().' hír (nem feltöltött + hibás). '.LegacyNewsResource::uploadDescription())
                ->action(fn () => LegacyNewsResource::dispatchUpload($this->pendingIds()->all())),
            Action::make('reset_unas')
                ->label('UNAS kapcsolat törlése')
                ->icon('heroicon-o-link-slash')
                ->color('danger')
                ->requiresConfirmation()
                ->modalDescription('Minden hír UNAS azonosítója és státusza törlődik itt (a UNAS-ban semmi nem változik). Akkor használd, ha a UNAS-ban törölted a bejegyzéseket, és újra fel kell tölteni őket.')
                ->action(function (): void {
                    $count = LegacyNews::query()->update([
                        'unas_content_id' => null, 'unas_status' => null, 'unas_error' => null,
                        'unas_uploaded_at' => null, 'unas_description_hash' => null,
                    ]);
                    Notification::make()->title('UNAS kapcsolat törölve')->body("{$count} hír.")->success()->send();
                }),
        ];
    }

    /** @return Collection<int, int> */
    private function pendingIds(): Collection
    {
        return LegacyNews::query()
            ->where(fn ($q) => $q->whereNull('unas_status')->orWhere('unas_status', LegacyNews::UNAS_ERROR))
            ->pluck('id');
    }
}
