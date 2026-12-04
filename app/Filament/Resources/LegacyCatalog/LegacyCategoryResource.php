<?php

namespace App\Filament\Resources\LegacyCatalog;

use App\Filament\Resources\LegacyCatalog\Pages\ListLegacyCategories;
use App\Models\LegacyCategory;
use App\Services\LegacyCategoryUploadService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use UnitEnum;

class LegacyCategoryResource extends Resource
{
    protected static ?string $model = LegacyCategory::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFolder;

    protected static string|UnitEnum|null $navigationGroup = LegacyCatalogActions::GROUP;

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Kategóriák';

    protected static ?string $modelLabel = 'kategória';

    protected static ?string $pluralModelLabel = 'Kategóriák (MySQL)';

    protected static ?string $slug = 'mysql/categories';

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('lft')
            ->paginated([50, 100, 'all'])
            ->defaultPaginationPageOption(100)
            ->modifyQueryUsing(fn (Builder $query) => $query->where('depth', '>', 0)->withCount('products'))
            ->poll(fn (): ?string => LegacyCategory::where('unas_status', LegacyCategory::UNAS_QUEUED)->exists() ? '5s' : null)
            ->columns([
                ImageColumn::make('image_url')->label('')->height(32)->toggleable(),
                TextColumn::make('name')
                    ->label('Kategória')
                    ->formatStateUsing(fn (LegacyCategory $record, string $state): string => str_repeat('— ', max(0, $record->depth - 1)).$state)
                    ->description(fn (LegacyCategory $record): ?string => $record->sef_url)
                    ->searchable(),
                TextColumn::make('discount')
                    ->label('Kedvezmény')
                    ->formatStateUsing(fn ($state): string => (float) $state > 0 ? number_format((float) $state, 2, ',', ' ').' %' : '—')
                    ->color(fn ($state): string => (float) $state > 0 ? 'success' : 'gray'),
                TextColumn::make('products_count')->label('Termékek'),
                TextColumn::make('unas_status')
                    ->label('UNAS')
                    ->badge()
                    ->placeholder('Nincs feltöltve')
                    ->formatStateUsing(fn (?string $state): string => LegacyCategory::UNAS_STATUS_LABELS[$state] ?? (string) $state)
                    ->color(fn (?string $state): string => LegacyCatalogActions::statusColor($state))
                    ->tooltip(fn (LegacyCategory $record): ?string => $record->unas_error),
                TextColumn::make('unas_id')->label('UNAS ID')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('unas_status')
                    ->label('UNAS státusz')
                    ->options(['none' => 'Nincs feltöltve'] + LegacyCategory::UNAS_STATUS_LABELS)
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        null, '' => $query,
                        'none' => $query->whereNull('unas_status'),
                        default => $query->where('unas_status', $data['value']),
                    }),
            ])
            ->recordActions([
                Action::make('upload')
                    ->label('UNAS')
                    ->icon('heroicon-o-cloud-arrow-up')
                    ->visible(fn (LegacyCategory $record): bool => $record->unas_status !== LegacyCategory::UNAS_QUEUED)
                    ->action(fn (LegacyCategory $record) => self::dispatchUpload([$record->id])),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('upload_to_unas')
                        ->label('Feltöltés UNAS-ba')
                        ->icon('heroicon-o-cloud-arrow-up')
                        ->requiresConfirmation()
                        ->modalDescription('A kiválasztott kategóriák (és még fel nem töltött szülőik) létrejönnek / frissülnek a UNAS-ban: név, szülő, SEO URL, leírás, meta, kép.')
                        ->action(fn (Collection $records) => self::dispatchUpload($records->modelKeys()))
                        ->deselectRecordsAfterCompletion(),
                ]),
            ]);
    }

    /**
     * @param  array<int, int>  $ids
     */
    public static function dispatchUpload(array $ids): void
    {
        $result = app(LegacyCategoryUploadService::class)->dispatch($ids);

        if ($result['categories'] === 0) {
            Notification::make()->title('Nincs feltöltendő kategória')->warning()->send();

            return;
        }

        Notification::make()
            ->title('Feltöltés elindítva')
            ->body("{$result['categories']} kategória a sorban, szintenként (előbb a szülők). A státusz automatikusan frissül (queue worker szükséges).")
            ->success()
            ->send();
    }

    public static function getPages(): array
    {
        return ['index' => ListLegacyCategories::route('/')];
    }
}
