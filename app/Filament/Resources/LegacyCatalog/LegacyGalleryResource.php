<?php

namespace App\Filament\Resources\LegacyCatalog;

use App\Filament\Resources\LegacyCatalog\Pages\ListLegacyGalleries;
use App\Models\LegacyGallery;
use App\Models\LegacyLink;
use App\Services\LegacyGalleryUploadService;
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

class LegacyGalleryResource extends Resource
{
    protected static ?string $model = LegacyGallery::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPhoto;

    protected static string|UnitEnum|null $navigationGroup = LegacyCatalogActions::GROUP;

    protected static ?int $navigationSort = 5;

    protected static ?string $navigationLabel = 'Galériák';

    protected static ?string $modelLabel = 'galéria';

    protected static ?string $pluralModelLabel = 'Képgalériák';

    protected static ?string $slug = 'mysql/galleries';

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('legacy_id')
            ->paginated(false)
            ->poll(fn (): ?string => LegacyGallery::where('unas_status', LegacyGallery::UNAS_QUEUED)->exists() ? '5s' : null)
            ->columns([
                TextColumn::make('legacy_id')->label('Régi ID')->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('title')
                    ->label('Galéria')
                    ->searchable()
                    ->wrap()
                    ->description(fn (LegacyGallery $record): string => $record->oldUrl())
                    ->url(fn (LegacyGallery $record): string => 'https://www.florapack.hu'.$record->oldUrl(), shouldOpenInNewTab: true),
                TextColumn::make('images_count')
                    ->label('Képek')
                    ->state(function (LegacyGallery $record): string {
                        $images = app(LegacyGalleryUploadService::class)->images($record);
                        $total = count($record->images ?? []);
                        $ready = count($images['images']);

                        return $ready === $total ? (string) $total : "{$ready} / {$total} a tárhelyen";
                    }),
                TextColumn::make('links_count')
                    ->label('Hivatkozás')
                    ->tooltip('Ennyiszer hivatkoznak rá termék-, kategória-, oldal- vagy hírleírások')
                    ->state(fn (LegacyGallery $record): int => (int) LegacyLink::query()
                        ->where('target_type', LegacyGallery::class)
                        ->where('target_id', $record->id)
                        ->sum('usages_count')),
                IconColumn::make('active')->label('Aktív')->boolean(),
                TextColumn::make('unas_status')
                    ->label('UNAS')
                    ->badge()
                    ->placeholder('Nincs feltöltve')
                    ->formatStateUsing(fn (?string $state): string => LegacyGallery::UNAS_STATUS_LABELS[$state] ?? (string) $state)
                    ->color(fn (?string $state): string => LegacyCatalogActions::statusColor($state))
                    ->tooltip(fn (LegacyGallery $record): ?string => $record->unas_error)
                    ->url(fn (LegacyGallery $record): ?string => $record->unas_page_id && $record->sef_url ? self::unasUrl($record->sef_url) : null, shouldOpenInNewTab: true),
            ])
            ->recordActions([
                Action::make('upload')
                    ->label('UNAS')
                    ->icon('heroicon-o-cloud-arrow-up')
                    ->visible(fn (LegacyGallery $record): bool => $record->unas_status !== LegacyGallery::UNAS_QUEUED)
                    ->action(fn (LegacyGallery $record) => self::dispatchUpload([$record->id])),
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
        $sef = config('services.unas.gallery_page_sef', 'kepgaleria');

        return "Minden galéria a UNAS „/{$sef}” oldal aloldala lesz (az oldal automatikusan létrejön): leírás (a linkek a Linkek táblázat szerint cserélve) + Képgaléria elem a tárhelyre feltöltött képekkel, eredeti SEO URL és meta. A képeket előbb fel kell tölteni a tárhelyre (Linkek → Fájlok feltöltése).";
    }

    /**
     * @param  array<int, int>  $ids
     */
    public static function dispatchUpload(array $ids): void
    {
        $result = app(LegacyGalleryUploadService::class)->dispatch($ids);

        if ($result['galleries'] === 0) {
            Notification::make()->title('Nincs feltöltendő galéria')->warning()->send();

            return;
        }

        Notification::make()
            ->title('Feltöltés elindítva')
            ->body("{$result['galleries']} galéria a sorban. A státusz automatikusan frissül (queue worker szükséges). Utána a Linkek oldalon frissítsd a leírásokat, hogy a /kepgaleria/ linkek az új oldalakra mutassanak.")
            ->success()
            ->send();
    }

    public static function unasUrl(string $sef): string
    {
        return rtrim((string) config('services.unas.shop_url', 'https://mala2.unas.hu'), '/').'/'.$sef;
    }

    public static function getPages(): array
    {
        return ['index' => ListLegacyGalleries::route('/')];
    }
}
