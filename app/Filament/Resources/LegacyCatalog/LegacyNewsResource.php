<?php

namespace App\Filament\Resources\LegacyCatalog;

use App\Filament\Resources\LegacyCatalog\Pages\ListLegacyNews;
use App\Models\LegacyLink;
use App\Models\LegacyNews;
use App\Services\LegacyNewsUploadService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use UnitEnum;

class LegacyNewsResource extends Resource
{
    protected static ?string $model = LegacyNews::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedNewspaper;

    protected static string|UnitEnum|null $navigationGroup = LegacyCatalogActions::GROUP;

    protected static ?int $navigationSort = 5;

    protected static ?string $navigationLabel = 'Hírek';

    protected static ?string $modelLabel = 'hír';

    protected static ?string $pluralModelLabel = 'Hírek';

    protected static ?string $slug = 'mysql/news';

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('published_at', 'desc')
            ->paginated(false)
            ->poll(fn (): ?string => LegacyNews::where('unas_status', LegacyNews::UNAS_QUEUED)->exists() ? '5s' : null)
            ->columns([
                TextColumn::make('legacy_id')->label('Régi ID')->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('title')
                    ->label('Hír')
                    ->searchable()
                    ->wrap()
                    ->description(fn (LegacyNews $record): string => $record->oldUrl())
                    ->url(fn (LegacyNews $record): string => 'https://www.florapack.hu'.$record->oldUrl(), shouldOpenInNewTab: true),
                TextColumn::make('published_at')->label('Dátum')->date('Y.m.d')->sortable(),
                TextColumn::make('links_count')
                    ->label('Hivatkozás')
                    ->tooltip('Ennyiszer hivatkoznak rá termék-, kategória-, oldal- vagy hírleírások')
                    ->state(fn (LegacyNews $record): int => (int) LegacyLink::query()
                        ->where('target_type', LegacyNews::class)
                        ->where('target_id', $record->id)
                        ->sum('usages_count')),
                IconColumn::make('published')->label('Publikus')->boolean(),
                TextColumn::make('unas_status')
                    ->label('UNAS')
                    ->badge()
                    ->placeholder('Nincs feltöltve')
                    ->formatStateUsing(fn (?string $state): string => LegacyNews::UNAS_STATUS_LABELS[$state] ?? (string) $state)
                    ->color(fn (?string $state): string => LegacyCatalogActions::statusColor($state))
                    ->tooltip(fn (LegacyNews $record): ?string => $record->unas_error)
                    ->url(fn (LegacyNews $record): ?string => $record->unas_content_id && $record->sef_url ? self::unasUrl($record) : null, shouldOpenInNewTab: true),
            ])
            ->recordActions([
                Action::make('upload')
                    ->label('UNAS')
                    ->icon('heroicon-o-cloud-arrow-up')
                    ->visible(fn (LegacyNews $record): bool => $record->unas_status !== LegacyNews::UNAS_QUEUED)
                    ->action(fn (LegacyNews $record) => self::dispatchUpload([$record->id])),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('upload_to_unas')
                        ->label('Feltöltés UNAS-ba')
                        ->icon('heroicon-o-cloud-arrow-up')
                        ->requiresConfirmation()
                        ->modalDescription(self::uploadDescription())
                        ->action(fn (Collection $records) => self::dispatchUpload($records->modelKeys()))
                        ->deselectRecordsAfterCompletion(),
                ]),
            ]);
    }

    public static function uploadDescription(): string
    {
        $sef = config('services.unas.news_page_sef', 'hirek');

        return "A hírek blogbejegyzésként kerülnek a UNAS „/{$sef}” oldalára: cím, bevezető, tartalom (a linkek a Linkek táblázat szerint cserélve), eredeti dátum, SEO URL, meta, első kép mint borítókép. Az oldal meglévő bejegyzései megmaradnak.";
    }

    /**
     * @param  array<int, int>  $ids
     */
    public static function dispatchUpload(array $ids): void
    {
        $result = app(LegacyNewsUploadService::class)->dispatch($ids);

        if ($result['news'] === 0) {
            Notification::make()->title('Nincs feltöltendő hír')->warning()->send();

            return;
        }

        Notification::make()
            ->title('Feltöltés elindítva')
            ->body("{$result['news']} hír a sorban. A státusz automatikusan frissül (queue worker szükséges). Utána a Linkek oldalon frissítsd a leírásokat, hogy a /hir/ linkek az új bejegyzésekre mutassanak.")
            ->success()
            ->send();
    }

    public static function unasUrl(LegacyNews $news): string
    {
        $shop = rtrim((string) config('services.unas.shop_url', 'https://mala2.unas.hu'), '/');

        return $shop.'/'.$news->sef_url;
    }

    public static function getPages(): array
    {
        return ['index' => ListLegacyNews::route('/')];
    }
}
