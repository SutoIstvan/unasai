<?php

namespace App\Filament\Resources\LegacyCatalog;

use App\Filament\Resources\LegacyCatalog\Pages\ListLegacyProducts;
use App\Models\LegacyCategory;
use App\Models\LegacyLabel;
use App\Models\LegacyProduct;
use App\Services\LegacyProductUploadService;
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
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\HtmlString;
use UnitEnum;

class LegacyProductResource extends Resource
{
    protected static ?string $model = LegacyProduct::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCube;

    protected static string|UnitEnum|null $navigationGroup = LegacyCatalogActions::GROUP;

    protected static ?int $navigationSort = 4;

    protected static ?string $navigationLabel = 'Termékek';

    protected static ?string $modelLabel = 'termék';

    protected static ?string $pluralModelLabel = 'Termékek (MySQL)';

    protected static ?string $slug = 'mysql/products';

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('legacy_id', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['manufacturer', 'categories', 'stickers'])->withCount('relatedProducts'))
            ->poll(fn (): ?string => LegacyProduct::where('unas_status', LegacyProduct::UNAS_QUEUED)->exists() ? '10s' : null)
            ->columns([
                ImageColumn::make('image')
                    ->label('')
                    ->state(fn (LegacyProduct $record): ?string => $record->images[0]['url'] ?? null)
                    ->height(40),
                TextColumn::make('sku')
                    ->label('Cikkszám')
                    ->searchable(['sku', 'sku_original'])
                    ->sortable()
                    ->copyable()
                    ->description(fn (LegacyProduct $record): ?string => $record->sku_original ? "eredeti: {$record->sku_original}" : null),
                TextColumn::make('name')
                    ->label('Név')
                    ->searchable()
                    ->wrap()
                    ->description(fn (LegacyProduct $record): ?string => $record->manufacturer?->name),
                TextColumn::make('categories_list')
                    ->label('Kategóriák')
                    ->state(fn (LegacyProduct $record): HtmlString => new HtmlString($record->categories
                        ->map(fn (LegacyCategory $category): string => $category->pivot->is_base ? '<b>'.e($category->name).'</b>' : e($category->name))
                        ->implode('<br>')))
                    ->wrap()
                    ->toggleable(),
                TextColumn::make('price_gross')
                    ->label('Ár')
                    ->formatStateUsing(fn ($state): string => self::money($state))
                    ->sortable(),
                TextColumn::make('sale_price')
                    ->label('Akciós ár')
                    ->state(fn (LegacyProduct $record): ?string => ($sale = $record->salePriceGross()) !== null ? self::money($sale) : null)
                    ->placeholder('—')
                    ->color('success')
                    ->description(fn (LegacyProduct $record): ?string => self::discountLabel($record)),
                TextColumn::make('stickers_list')
                    ->label('Matricák')
                    ->state(function (LegacyProduct $record): array {
                        static $ruleLabels;
                        $ruleLabels ??= LegacyLabel::query()->where('enabled', true)->where('auto_condition', LegacyLabel::LEGACY_ACTION)->get();

                        return $record->stickers->merge($ruleLabels)->unique('id')
                            ->filter(fn (LegacyLabel $label): bool => $label->enabled && $label->appliesTo($record))
                            ->pluck('name')
                            ->values()
                            ->all();
                    })
                    ->badge()
                    ->color('info')
                    ->toggleable(),
                TextColumn::make('stock')->label('Készlet')->numeric()->sortable()->toggleable(),
                TextColumn::make('related_products_count')->label('Kiegészítő')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('unas_status')
                    ->label('UNAS')
                    ->badge()
                    ->placeholder('Nincs feltöltve')
                    ->formatStateUsing(fn (?string $state): string => LegacyProduct::UNAS_STATUS_LABELS[$state] ?? (string) $state)
                    ->color(fn (?string $state): string => LegacyCatalogActions::statusColor($state))
                    ->tooltip(fn (LegacyProduct $record): ?string => $record->unas_error)
                    ->description(fn (LegacyProduct $record): ?string => $record->unas_relations_at ? 'kapcsolatok ✓' : null)
                    ->sortable(),
                TextColumn::make('unas_id')->label('UNAS ID')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('unas_status')
                    ->label('UNAS státusz')
                    ->options(['none' => 'Nincs feltöltve'] + LegacyProduct::UNAS_STATUS_LABELS)
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        null, '' => $query,
                        'none' => $query->whereNull('unas_status'),
                        default => $query->where('unas_status', $data['value']),
                    }),
                SelectFilter::make('category')
                    ->label('Kategória')
                    ->options(fn (): array => LegacyCategory::query()->where('depth', '>', 0)->orderBy('lft')->get()
                        ->mapWithKeys(fn (LegacyCategory $category): array => [$category->id => str_repeat('— ', $category->depth - 1).$category->name])
                        ->all())
                    ->searchable()
                    ->query(fn (Builder $query, array $data): Builder => blank($data['value'] ?? null)
                        ? $query
                        : $query->whereHas('categories', fn (Builder $q) => $q->whereKey($data['value']))),
                SelectFilter::make('manufacturer_id')
                    ->label('Gyártó')
                    ->relationship('manufacturer', 'name')
                    ->searchable()
                    ->preload(),
                TernaryFilter::make('on_sale')
                    ->label('Akciós (akció vagy kedvezmény)')
                    ->queries(
                        true: fn (Builder $query) => $query->where(fn (Builder $q) => $q
                            ->where('action_price_gross', '>', 0)
                            ->orWhereHas('manufacturer', fn (Builder $m) => $m->where('discount', '>', 0))
                            ->orWhereHas('categories', fn (Builder $c) => $c->where('discount', '>', 0))),
                        false: fn (Builder $query) => $query
                            ->where(fn (Builder $q) => $q->whereNull('action_price_gross')->orWhere('action_price_gross', 0))
                            ->whereDoesntHave('manufacturer', fn (Builder $m) => $m->where('discount', '>', 0))
                            ->whereDoesntHave('categories', fn (Builder $c) => $c->where('discount', '>', 0)),
                    ),
                TernaryFilter::make('published')->label('Publikus'),
            ])
            ->recordActions([
                Action::make('upload')
                    ->label('UNAS')
                    ->icon('heroicon-o-cloud-arrow-up')
                    ->visible(fn (LegacyProduct $record): bool => $record->unas_status !== LegacyProduct::UNAS_QUEUED)
                    ->action(fn (LegacyProduct $record) => self::dispatchUpload([$record->id])),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('upload_to_unas')
                        ->label('Feltöltés UNAS-ba')
                        ->icon('heroicon-o-cloud-arrow-up')
                        ->requiresConfirmation()
                        ->modalDescription('A kiválasztott termékek létrejönnek / frissülnek a UNAS-ban (kategóriák, árak kedvezménnyel, leírás, képek, paraméterek, SEO, készlet). A kategóriáknak már a UNAS-ban kell lenniük.')
                        ->action(fn (Collection $records) => self::dispatchUpload($records->modelKeys()))
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('upload_relations')
                        ->label('Kiegészítő termékek küldése')
                        ->icon('heroicon-o-link')
                        ->requiresConfirmation()
                        ->modalDescription('Csak a kiegészítő termék kapcsolatokat küldi el (a már feltöltött termékek között).')
                        ->action(fn (Collection $records) => self::dispatchUpload($records->modelKeys(), LegacyProductUploadService::MODE_RELATIONS))
                        ->deselectRecordsAfterCompletion(),
                ]),
            ]);
    }

    /**
     * @param  Builder<LegacyProduct>|array<int, int>  $products
     */
    public static function dispatchUpload(Builder|array $products, string $mode = LegacyProductUploadService::MODE_FULL): void
    {
        $result = app(LegacyProductUploadService::class)->dispatch($products, $mode);

        if ($result['products'] === 0) {
            Notification::make()->title('Nincs küldendő termék')->warning()->send();

            return;
        }

        Notification::make()
            ->title($mode === LegacyProductUploadService::MODE_FULL ? 'Feltöltés elindítva' : 'Kapcsolatok küldése elindítva')
            ->body("{$result['products']} termék, {$result['jobs']} feladat a sorban. A státusz automatikusan frissül (queue worker szükséges).")
            ->success()
            ->send();
    }

    public static function money(mixed $value): string
    {
        return number_format((float) $value, 0, ',', ' ').' Ft';
    }

    private static function discountLabel(LegacyProduct $record): ?string
    {
        if ($record->action_price_gross !== null && (float) $record->action_price_gross > 0) {
            return 'Akciós ár';
        }

        $discount = $record->discount();

        return $discount['percent'] > 0 ? '-'.number_format($discount['percent'], 2, ',', ' ').'% ('.$discount['source'].')' : null;
    }

    public static function getPages(): array
    {
        return ['index' => ListLegacyProducts::route('/')];
    }
}
