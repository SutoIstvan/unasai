<?php

namespace App\Filament\Resources\ProductFiles;

use App\Filament\Resources\ProductFiles\Pages\ListProductFiles;
use App\Models\ProductFile;
use App\Services\ProductFileService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;

class ProductFileResource extends Resource
{
    protected static ?string $model = ProductFile::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPaperClip;

    protected static ?string $recordTitleAttribute = 'filename';

    protected static ?string $navigationLabel = 'Fájlok';

    protected static ?string $modelLabel = 'fájl';

    protected static ?string $pluralModelLabel = 'Fájlok';

    public const STATUS_LABELS = [
        ProductFile::STATUS_NEW => 'Nincs feltöltve',
        ProductFile::STATUS_QUEUED => 'Sorban áll',
        ProductFile::STATUS_UPLOADED => 'Feltöltve',
        ProductFile::STATUS_ERROR => 'Hiba',
    ];

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('legacy_id')
            ->poll(fn (): ?string => ProductFile::where('upload_status', ProductFile::STATUS_QUEUED)->exists() ? '10s' : null)
            ->columns([
                TextColumn::make('filename')
                    ->label('Fájl')
                    ->searchable()
                    ->sortable()
                    ->url(fn (ProductFile $record): string => $record->publicUrl(), shouldOpenInNewTab: true)
                    ->wrap(),
                TextColumn::make('title')
                    ->label('Cím')
                    ->searchable()
                    ->wrap()
                    ->toggleable(),
                TextColumn::make('product.termek_nev')
                    ->label('Termék')
                    ->description(fn (ProductFile $record): string => 'csv_id: '.$record->csv_product_id)
                    ->placeholder('nincs ilyen termék')
                    ->searchable()
                    ->wrap(),
                TextColumn::make('upload_status')
                    ->label('UNAS')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => self::STATUS_LABELS[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        ProductFile::STATUS_UPLOADED => 'success',
                        ProductFile::STATUS_QUEUED => 'warning',
                        ProductFile::STATUS_ERROR => 'danger',
                        default => 'gray',
                    })
                    ->tooltip(fn (ProductFile $record): ?string => $record->error)
                    ->sortable(),
                TextColumn::make('unas_url')
                    ->label('UNAS URL')
                    ->url(fn (ProductFile $record): ?string => $record->unas_url, shouldOpenInNewTab: true)
                    ->limit(50)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('uploaded_at')
                    ->label('Feltöltve')
                    ->dateTime('Y.m.d H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('upload_status')
                    ->label('UNAS státusz')
                    ->options(self::STATUS_LABELS),
            ])
            ->recordActions([
                Action::make('upload')
                    ->label('Feltöltés')
                    ->icon('heroicon-o-cloud-arrow-up')
                    ->visible(fn (ProductFile $record): bool => $record->upload_status !== ProductFile::STATUS_UPLOADED)
                    ->action(fn (ProductFile $record) => self::dispatchUpload([$record->id])),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('upload_to_unas')
                        ->label('Feltöltés UNAS-ba')
                        ->icon('heroicon-o-cloud-arrow-up')
                        ->requiresConfirmation()
                        ->modalDescription('A kiválasztott fájlok a UNAS Fájlkezelőbe kerülnek, a termékek Csatolmányok linkjei UNAS-os URL-re cserélődnek. Azonos nevű fájlt csak egyszer töltünk fel.')
                        ->action(fn (Collection $records) => self::dispatchUpload($records->modelKeys()))
                        ->deselectRecordsAfterCompletion(),
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    /**
     * @param  array<int, int>  $ids
     */
    public static function dispatchUpload(array $ids): void
    {
        $result = app(ProductFileService::class)->dispatchUpload($ids);

        if ($result['files'] === 0) {
            Notification::make()->title('Nincs feltöltendő fájl')->body('A kiválasztott fájlok már fel vannak töltve.')->warning()->send();

            return;
        }

        Notification::make()
            ->title('Feltöltés elindítva')
            ->body("{$result['files']} fájl, {$result['jobs']} feladat a sorban. A státusz automatikusan frissül (queue worker szükséges).")
            ->success()
            ->send();
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProductFiles::route('/'),
        ];
    }
}
