<?php

namespace App\Filament\Resources\ProductFiles\Pages;

use App\Filament\Resources\ProductFiles\ProductFileResource;
use App\Services\ProductFileService;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Throwable;

class ListProductFiles extends ListRecords
{
    protected static string $resource = ProductFileResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('import_csv')
                ->label('CSV importálás')
                ->icon('heroicon-o-arrow-down-tray')
                ->modalDescription('CSV oszlopok: id, product_id, filename, title. A linkek a termékek Tulajdonságok mezőjének elejére kerülnek (Csatolmányok).')
                ->schema([
                    FileUpload::make('file')
                        ->label('CSV fájl')
                        ->acceptedFileTypes(['text/csv', 'text/plain', 'application/vnd.ms-excel'])
                        ->storeFiles(false)
                        ->required(),
                    TextInput::make('source_base_url')
                        ->label('Fájlok forrás URL-je')
                        ->default(ProductFileService::DEFAULT_SOURCE_BASE_URL)
                        ->helperText('{forrás}/{product_id}/{filename}')
                        ->url()
                        ->required(),
                ])
                ->action(function (array $data, ProductFileService $service): void {
                    /** @var TemporaryUploadedFile $file */
                    $file = $data['file'];

                    try {
                        $import = $service->importCsv($file->getRealPath(), $data['source_base_url']);
                        $links = $service->syncProductLinks();
                    } catch (Throwable $exception) {
                        Notification::make()->title('Importálási hiba')->body($exception->getMessage())->danger()->send();

                        return;
                    }

                    $body = "Sorok: {$import['rows']} (új: {$import['created']}, frissítve: {$import['updated']}). Termékek frissítve: {$links['updated']}.";

                    if ($links['missing'] !== []) {
                        $body .= ' Nem található termék csv_id: '.implode(', ', $links['missing']);
                    }

                    Notification::make()->title('CSV importálva')->body($body)->success()->duration(15000)->send();
                }),
            Action::make('sync_links')
                ->label('Linkek frissítése a termékekben')
                ->icon('heroicon-o-arrow-path')
                ->color('gray')
                ->requiresConfirmation()
                ->modalDescription('Újraépíti a Csatolmányok blokkot minden érintett termék Tulajdonságok mezőjében (feltöltött fájlnál UNAS URL).')
                ->action(function (ProductFileService $service): void {
                    $result = $service->syncProductLinks();
                    Notification::make()->title('Linkek frissítve')->body("Termékek frissítve: {$result['updated']}.")->success()->send();
                }),
        ];
    }
}
