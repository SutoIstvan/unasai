<?php

namespace App\Filament\Resources\LegacyCatalog\Pages;

use App\Filament\Resources\LegacyCatalog\LegacyCatalogActions;
use App\Filament\Resources\LegacyCatalog\LegacyCategoryResource;
use App\Models\LegacyCategory;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;

class ListLegacyCategories extends ListRecords
{
    protected static string $resource = LegacyCategoryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            LegacyCatalogActions::import(),
            Action::make('upload_all')
                ->label('Összes feltöltése UNAS-ba')
                ->icon('heroicon-o-cloud-arrow-up')
                ->requiresConfirmation()
                ->modalDescription(fn (): string => 'Feltöltésre vár: '.$this->pendingIds()->count().' kategória (nem feltöltött + hibás). Szintenként töltjük fel, előbb a szülőket.')
                ->action(fn () => LegacyCategoryResource::dispatchUpload($this->pendingIds()->all())),
            LegacyCatalogActions::resetUnas(LegacyCategory::class, 'kategória'),
        ];
    }

    /** @return \Illuminate\Support\Collection<int, int> */
    private function pendingIds()
    {
        return LegacyCategory::query()
            ->where('depth', '>', 0)
            ->where(fn ($q) => $q->whereNull('unas_status')->orWhere('unas_status', LegacyCategory::UNAS_ERROR))
            ->pluck('id');
    }
}
