<?php

namespace App\Filament\Resources\LegacyCatalog;

use App\Filament\Resources\LegacyCatalog\Pages\ListLegacyPages;
use App\Models\LegacyLink;
use App\Models\LegacyPage;
use App\Services\LegacyPageUploadService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\HtmlString;
use UnitEnum;

class LegacyPageResource extends Resource
{
    protected static ?string $model = LegacyPage::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static string|UnitEnum|null $navigationGroup = LegacyCatalogActions::GROUP;

    protected static ?int $navigationSort = 5;

    protected static ?string $navigationLabel = 'Oldalak';

    protected static ?string $modelLabel = 'oldal';

    protected static ?string $pluralModelLabel = 'Tartalmi oldalak';

    protected static ?string $slug = 'mysql/pages';

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('legacy_id')
            ->paginated([50, 'all'])
            ->defaultPaginationPageOption(50)
            ->poll(fn (): ?string => LegacyPage::where('unas_status', LegacyPage::UNAS_QUEUED)->exists() ? '5s' : null)
            ->columns([
                TextColumn::make('legacy_id')->label('Régi ID')->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('title')
                    ->label('Oldal')
                    ->searchable()
                    ->wrap()
                    ->description(fn (LegacyPage $record): ?string => $record->menu_title && $record->menu_title !== $record->title ? 'Menü: '.$record->menu_title : null),
                TextColumn::make('sef_url')
                    ->label('URL')
                    ->formatStateUsing(fn (?string $state): string => '/'.$state)
                    ->url(fn (LegacyPage $record): string => 'https://www.florapack.hu/oldal/'.$record->sef_url, shouldOpenInNewTab: true)
                    ->wrap(),
                TextColumn::make('links_count')
                    ->label('Hivatkozás')
                    ->tooltip('Ennyi termék-, kategória- vagy oldalleírás hivatkozik rá')
                    ->state(fn (LegacyPage $record): int => (int) LegacyLink::query()
                        ->where('target_type', LegacyPage::class)
                        ->where('target_id', $record->id)
                        ->sum('usages_count')),
                IconColumn::make('active')->label('Aktív')->boolean(),
                IconColumn::make('menu')->label('Menü')->boolean(),
                IconColumn::make('footer_menu')->label('Lábléc')->boolean()->toggleable(),
                TextColumn::make('notes')
                    ->label('')
                    ->state(fn (LegacyPage $record): ?HtmlString => self::notes($record))
                    ->toggleable(),
                TextColumn::make('unas_status')
                    ->label('UNAS')
                    ->badge()
                    ->placeholder('Nincs feltöltve')
                    ->formatStateUsing(fn (?string $state): string => LegacyPage::UNAS_STATUS_LABELS[$state] ?? (string) $state)
                    ->color(fn (?string $state): string => LegacyCatalogActions::statusColor($state))
                    ->tooltip(fn (LegacyPage $record): ?string => $record->unas_error)
                    ->url(fn (LegacyPage $record): ?string => $record->unas_page_id && $record->sef_url ? self::unasUrl($record) : null, shouldOpenInNewTab: true),
            ])
            ->filters([
                SelectFilter::make('unas_status')
                    ->label('UNAS státusz')
                    ->options(['none' => 'Nincs feltöltve'] + LegacyPage::UNAS_STATUS_LABELS)
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        null, '' => $query,
                        'none' => $query->whereNull('unas_status'),
                        default => $query->where('unas_status', $data['value']),
                    }),
                SelectFilter::make('active')->label('Aktív')->options([1 => 'Aktív', 0 => 'Inaktív']),
            ])
            ->recordActions([
                Action::make('upload')
                    ->label('UNAS')
                    ->icon('heroicon-o-cloud-arrow-up')
                    ->visible(fn (LegacyPage $record): bool => $record->isUploadable() && $record->unas_status !== LegacyPage::UNAS_QUEUED)
                    ->action(fn (LegacyPage $record) => self::dispatchUpload([$record->id])),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('upload_to_unas')
                        ->label('Feltöltés UNAS-ba')
                        ->icon('heroicon-o-cloud-arrow-up')
                        ->requiresConfirmation()
                        ->modalDescription('A kiválasztott oldalak létrejönnek / frissülnek a UNAS-ban: tartalom (a linkek a Linkek táblázat szerint cserélve), menünév, SEO URL, meta. A régi főoldal kimarad.')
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
        $result = app(LegacyPageUploadService::class)->dispatch($ids);

        if ($result['pages'] === 0) {
            Notification::make()->title('Nincs feltöltendő oldal')->warning()->send();

            return;
        }

        Notification::make()
            ->title('Feltöltés elindítva')
            ->body("{$result['pages']} oldal a sorban. A státusz automatikusan frissül (queue worker szükséges). Utána a Linkek oldalon frissítsd a leírásokat, hogy a /oldal/ linkek az új oldalakra mutassanak.")
            ->success()
            ->send();
    }

    public static function unasUrl(LegacyPage $page): string
    {
        $shop = rtrim((string) config('services.unas.shop_url', 'https://mala2.unas.hu'), '/');

        return $shop.'/'.$page->sef_url;
    }

    private static function notes(LegacyPage $page): ?HtmlString
    {
        $notes = array_filter([
            $page->front_page ? 'Régi főoldal — nem kerül át' : null,
            $page->contact_form ? 'Kapcsolati űrlap volt alatta' : null,
        ]);

        return $notes === [] ? null : new HtmlString('<span style="font-size: .8rem; color: #b45309">'.e(implode(' · ', $notes)).'</span>');
    }

    public static function getPages(): array
    {
        return ['index' => ListLegacyPages::route('/')];
    }
}
