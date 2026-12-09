<?php

namespace App\Filament\Resources\LegacyCatalog;

use App\Filament\Resources\LegacyCatalog\Pages\ListLegacyLinks;
use App\Models\LegacyLink;
use App\Models\LegacyLinkUsage;
use App\Models\LegacyPage;
use App\Models\LegacyProduct;
use App\Services\LegacyCategoryUploadService;
use App\Services\LegacyFileUploadService;
use App\Services\LegacyGalleryUploadService;
use App\Services\LegacyNewsUploadService;
use App\Services\LegacyPageUploadService;
use App\Services\LegacyProductUploadService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\HtmlString;
use UnitEnum;

/**
 * Ссылки на старый сайт из описаний: куда каждая ведёт теперь.
 * Ручной «Kézi cél» важнее автоматического; после изменений — «Leírások frissítése a UNAS-ban».
 */
class LegacyLinkResource extends Resource
{
    protected static ?string $model = LegacyLink::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLink;

    protected static string|UnitEnum|null $navigationGroup = LegacyCatalogActions::GROUP;

    protected static ?int $navigationSort = 6;

    protected static ?string $navigationLabel = 'Linkek';

    protected static ?string $modelLabel = 'link';

    protected static ?string $pluralModelLabel = 'Linkek a régi oldalra';

    protected static ?string $slug = 'mysql/links';

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('usages_count', 'desc')
            ->paginated([50, 100, 250])
            ->defaultPaginationPageOption(50)
            ->modifyQueryUsing(fn (Builder $query) => $query->with('target'))
            ->columns([
                TextColumn::make('old_url')
                    ->label('Régi URL')
                    ->searchable()
                    ->wrap()
                    ->url(fn (LegacyLink $record): string => $record->oldSiteUrl(), shouldOpenInNewTab: true)
                    ->description(fn (LegacyLink $record): ?string => match (true) {
                        $record->target instanceof LegacyProduct => "→ {$record->target->sku} — {$record->target->name}",
                        $record->target instanceof LegacyPage => '→ Oldal: '.$record->target->title,
                        $record->target !== null => '→ '.$record->target->name,
                        default => null,
                    }),
                TextColumn::make('type')
                    ->label('Típus')
                    ->badge()
                    ->color('gray')
                    ->formatStateUsing(fn (string $state): string => LegacyLink::TYPE_LABELS[$state] ?? $state),
                TextColumn::make('auto_url')
                    ->label('Automatikus cél')
                    ->state(fn (LegacyLink $record): ?string => $record->autoUrl())
                    ->placeholder('—')
                    ->wrap(),
                TextInputColumn::make('target_url')
                    ->label('Kézi cél')
                    ->placeholder('pl. /katalogus-oase')
                    ->rules(['nullable', 'max:1024']),
                TextColumn::make('status')
                    ->label('Állapot')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => LegacyLink::STATUS_LABELS[$state] ?? $state)
                    ->color(fn (string $state): string => LegacyLink::STATUS_COLORS[$state] ?? 'gray'),
                TextColumn::make('usages_count')->label('Előfordulás')->sortable(),
                TextColumn::make('file_status')
                    ->label('Fájl')
                    ->badge()
                    ->state(fn (LegacyLink $record): ?string => $record->type === LegacyLink::TYPE_FILE ? ($record->file_status ?? 'pending') : null)
                    ->formatStateUsing(fn (string $state): string => LegacyLink::FILE_STATUS_LABELS[$state] ?? 'Nincs feltöltve')
                    ->color(fn (string $state): string => LegacyLink::FILE_STATUS_COLORS[$state] ?? 'gray')
                    ->description(fn (LegacyLink $record): ?string => $record->fileSizeLabel())
                    ->tooltip(fn (LegacyLink $record): ?string => $record->file_error ?? $record->file_storage_path)
                    ->placeholder('')
                    ->sortable(['file_size'])
                    ->toggleable(),
            ])
            ->poll(fn (): ?string => LegacyFileUploadService::query()->where('file_status', LegacyLink::FILE_QUEUED)->exists() ? '5s' : null)
            ->filters([
                SelectFilter::make('type')->label('Típus')->options(LegacyLink::TYPE_LABELS),
                SelectFilter::make('status')->label('Állapot')->options(LegacyLink::STATUS_LABELS)->multiple(),
                SelectFilter::make('source')
                    ->label('Hol szerepel')
                    ->options([
                        LegacyLinkUsage::SOURCE_PRODUCT => 'Termékleírásokban',
                        LegacyLinkUsage::SOURCE_CATEGORY => 'Kategórialeírásokban',
                        LegacyLinkUsage::SOURCE_PAGE => 'Tartalmi oldalakon',
                        LegacyLinkUsage::SOURCE_NEWS => 'Hírekben',
                        LegacyLinkUsage::SOURCE_GALLERY => 'Galériákban',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => blank($data['value'] ?? null)
                        ? $query
                        : $query->whereHas('usages', fn (Builder $q) => $q->where('source_type', $data['value']))),
                SelectFilter::make('file_status')
                    ->label('Fájl állapota')
                    ->options(['none' => 'Nincs feltöltve'] + LegacyLink::FILE_STATUS_LABELS + ['too_large' => 'Túl nagy'])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        null, '' => $query,
                        'none' => $query->where('type', LegacyLink::TYPE_FILE)->whereNull('file_status'),
                        'too_large' => $query->where('type', LegacyLink::TYPE_FILE)->where('file_size', '>', LegacyFileUploadService::maxBytes()),
                        default => $query->where('file_status', $data['value']),
                    }),
            ])
            ->recordActions([
                Action::make('usages')
                    ->label('Hol szerepel?')
                    ->icon('heroicon-o-magnifying-glass')
                    ->color('gray')
                    ->modalHeading(fn (LegacyLink $record): string => $record->old_url)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Bezár')
                    ->modalContent(fn (LegacyLink $record): HtmlString => self::usagesList($record)),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('set_target')
                        ->label('Kézi cél beállítása')
                        ->icon('heroicon-o-pencil-square')
                        ->schema([
                            TextInput::make('target_url')
                                ->label('Új URL')
                                ->helperText('Relatív cím a UNAS-ban, pl. /katalogus-oase-pontec-biorb-eden-stb. Üresen hagyva törli a kézi célt.')
                                ->maxLength(1024),
                        ])
                        ->action(function (Collection $records, array $data): void {
                            $records->each(fn (LegacyLink $link) => $link->update(['target_url' => $data['target_url'] ?? null]));
                            Notification::make()->title('Kézi cél mentve')->body("{$records->count()} link.")->success()->send();
                        })
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('unlink')
                        ->label('Link eltávolítása (szöveg marad)')
                        ->icon('heroicon-o-link-slash')
                        ->requiresConfirmation()
                        ->modalDescription('A leírásokban a link megszűnik, a szöveg megmarad. Kézi céllal rendelkező linkekre nem hat.')
                        ->action(function (Collection $records): void {
                            $records->each(fn (LegacyLink $link) => $link->update(['unlink' => true]));
                            Notification::make()->title('Linkek eltávolításra jelölve')->body("{$records->count()} link.")->success()->send();
                        })
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('reset')
                        ->label('Kézi beállítások törlése')
                        ->icon('heroicon-o-arrow-uturn-left')
                        ->color('gray')
                        ->requiresConfirmation()
                        ->action(function (Collection $records): void {
                            $records->each(fn (LegacyLink $link) => $link->update(['target_url' => null, 'unlink' => false]));
                            Notification::make()->title('Visszaállítva')->body("{$records->count()} link.")->success()->send();
                        })
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('upload_files')
                        ->label('Fájlok feltöltése a UNAS tárhelyre')
                        ->icon('heroicon-o-arrow-up-tray')
                        ->requiresConfirmation()
                        ->modalDescription(fn (): string => 'A kiválasztott fájl típusú linkek fájljai a UNAS Fájlkezelőbe kerülnek (a UNAS a régi oldalról tölti le őket). Kihagyva: már feltöltött, nem létező (404) és '.(LegacyFileUploadService::maxBytes() / 1048576).' MB-nál nagyobb fájlok.')
                        ->action(fn (Collection $records) => self::dispatchFileUpload(LegacyFileUploadService::query()->whereKey($records->modelKeys())))
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('sync_selected')
                        ->label('Érintett leírások frissítése a UNAS-ban')
                        ->icon('heroicon-o-cloud-arrow-up')
                        ->requiresConfirmation()
                        ->modalDescription('A kiválasztott linkeket tartalmazó termékek és kategóriák közül azok leírása kerül újra a UNAS-ba, amelyeké ténylegesen megváltozott.')
                        ->action(fn (Collection $records) => self::syncDescriptions($records->modelKeys()))
                        ->deselectRecordsAfterCompletion(),
                ]),
            ]);
    }

    /**
     * Отправляет в UNAS изменившиеся описания (только Description у товаров, категории — целиком).
     *
     * @param  array<int, int>|null  $linkIds  null — все загруженные товары и категории
     */
    public static function syncDescriptions(?array $linkIds = null): void
    {
        $productIds = null;
        $categoryIds = null;
        $pageIds = null;
        $newsIds = null;
        $galleryIds = null;

        if ($linkIds !== null) {
            $usages = LegacyLinkUsage::query()->whereIn('legacy_link_id', $linkIds)->get(['source_type', 'source_id']);
            $sources = fn (string $type): array => $usages->where('source_type', $type)->pluck('source_id')->unique()->values()->all();
            $productIds = $sources(LegacyLinkUsage::SOURCE_PRODUCT);
            $categoryIds = $sources(LegacyLinkUsage::SOURCE_CATEGORY);
            $pageIds = $sources(LegacyLinkUsage::SOURCE_PAGE);
            $newsIds = $sources(LegacyLinkUsage::SOURCE_NEWS);
            $galleryIds = $sources(LegacyLinkUsage::SOURCE_GALLERY);
        }

        $products = app(LegacyProductUploadService::class)->dispatch(
            $productIds ?? LegacyProduct::query(),
            LegacyProductUploadService::MODE_DESCRIPTION,
        );
        $categories = $categoryIds === [] ? ['categories' => 0] : app(LegacyCategoryUploadService::class)->dispatchChangedDescriptions($categoryIds);
        $pages = $pageIds === [] ? ['pages' => 0] : app(LegacyPageUploadService::class)->dispatchChangedDescriptions($pageIds);
        $news = $newsIds === [] ? ['news' => 0] : app(LegacyNewsUploadService::class)->dispatchChangedDescriptions($newsIds);

        $galleries = $galleryIds === [] ? ['galleries' => 0] : app(LegacyGalleryUploadService::class)->dispatchChangedDescriptions($galleryIds);

        if ($products['products'] === 0 && $categories['categories'] === 0 && $pages['pages'] === 0 && $news['news'] === 0 && $galleries['galleries'] === 0) {
            Notification::make()->title('Nincs változott leírás')->body('A UNAS-ban lévő leírások már az aktuális linkeket tartalmazzák.')->warning()->send();

            return;
        }

        Notification::make()
            ->title('Leírások frissítése elindítva')
            ->body("{$products['products']} termék ({$products['jobs']} feladat), {$categories['categories']} kategória, {$pages['pages']} oldal, {$news['news']} hír és {$galleries['galleries']} galéria a sorban (queue worker szükséges).")
            ->success()
            ->send();
    }

    /**
     * @param  Builder<LegacyLink>|null  $query
     */
    public static function dispatchFileUpload(?Builder $query = null): void
    {
        $result = app(LegacyFileUploadService::class)->dispatch($query);
        $skipped = $result['too_large'] > 0 ? " Túl nagy, kihagyva: {$result['too_large']}." : '';

        if ($result['files'] === 0) {
            Notification::make()->title('Nincs feltöltendő fájl')->body(trim($skipped) ?: null)->warning()->send();

            return;
        }

        Notification::make()
            ->title('Fájlok feltöltése elindítva')
            ->body("{$result['files']} fájl (".number_format($result['bytes'] / 1048576, 1, ',', ' ')." MB), {$result['jobs']} feladat a sorban.{$skipped} Feltöltés után a linkek automatikusan a UNAS-beli fájlra mutatnak — utána frissítsd a leírásokat.")
            ->success()
            ->send();
    }

    private static function usagesList(LegacyLink $link): HtmlString
    {
        $usages = $link->usages()->limit(200)->get();

        if ($usages->isEmpty()) {
            return new HtmlString('<p>Jelenleg egyik leírásban sem szerepel.</p>');
        }

        $items = $usages->map(fn (LegacyLinkUsage $usage): string => '<li>'.e($usage->sourceLabel()).($usage->occurrences > 1 ? " ({$usage->occurrences}×)" : '').'</li>')->implode('');
        $more = $link->usages()->count() > 200 ? '<p>… és további</p>' : '';

        return new HtmlString('<ul style="list-style: disc; padding-left: 1.25rem">'.$items.'</ul>'.$more);
    }

    public static function getPages(): array
    {
        return ['index' => ListLegacyLinks::route('/')];
    }
}
