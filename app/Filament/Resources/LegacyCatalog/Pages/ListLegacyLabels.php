<?php

namespace App\Filament\Resources\LegacyCatalog\Pages;

use App\Filament\Resources\LegacyCatalog\LegacyCatalogActions;
use App\Filament\Resources\LegacyCatalog\LegacyLabelResource;
use App\Models\LegacyLabel;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;

class ListLegacyLabels extends ListRecords
{
    protected static string $resource = LegacyLabelResource::class;

    protected function getHeaderActions(): array
    {
        return [
            LegacyCatalogActions::import(),
            Action::make('upload_all')
                ->label('Összes feltöltése UNAS-ba')
                ->icon('heroicon-o-cloud-arrow-up')
                ->requiresConfirmation()
                ->modalDescription(fn (): string => 'Feltöltésre/frissítésre kerül: '.$this->pending()->count().' engedélyezett matrica. Ezt a termékek feltöltése ELŐTT kell megtenni, hogy a termékek megkapják a matricáikat.')
                ->action(fn () => LegacyLabelResource::upload($this->pending()->get())),
            Action::make('export_skus')
                ->label('Cikkszámok CSV')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->tooltip('Kézi matrica-hozzárendeléshez a UNAS adminban (az API ezt nem engedi)')
                ->action(fn () => response()->streamDownload(function (): void {
                    $out = fopen('php://output', 'w');
                    fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM для Excel
                    fputcsv($out, ['Matrica', 'Cikkszám', 'Termék'], ';');

                    foreach (LegacyLabel::query()->where('enabled', true)->orderBy('legacy_position')->get() as $label) {
                        if ($label->isAutomatic()) {
                            continue;
                        }

                        foreach ($label->targetProducts()->orderBy('sku')->get(['sku', 'name']) as $product) {
                            fputcsv($out, [$label->name, $product->sku, $product->name], ';');
                        }
                    }

                    fclose($out);
                }, 'matricak-cikkszamok.csv', ['Content-Type' => 'text/csv; charset=UTF-8'])),
            LegacyCatalogActions::resetUnas(LegacyLabel::class, 'matrica'),
        ];
    }

    private function pending()
    {
        return LegacyLabel::query()
            ->where('enabled', true)
            ->where(fn ($q) => $q->whereNull('unas_status')->orWhere('unas_status', '!=', LegacyLabel::UNAS_UPLOADED));
    }
}
