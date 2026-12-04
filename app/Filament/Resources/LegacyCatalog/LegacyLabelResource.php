<?php

namespace App\Filament\Resources\LegacyCatalog;

use App\Exceptions\UnasApiException;
use App\Filament\Resources\LegacyCatalog\Pages\ListLegacyLabels;
use App\Models\LegacyLabel;
use App\Models\LegacyProduct;
use App\Services\LegacyLabelUploadService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\SelectColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use UnitEnum;

class LegacyLabelResource extends Resource
{
    protected static ?string $model = LegacyLabel::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    protected static string|UnitEnum|null $navigationGroup = LegacyCatalogActions::GROUP;

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Matricák';

    protected static ?string $modelLabel = 'matrica';

    protected static ?string $pluralModelLabel = 'Matricák (címkék)';

    protected static ?string $slug = 'mysql/labels';

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('legacy_position')
            ->paginated(false)
            ->modifyQueryUsing(fn ($query) => $query->withCount('products'))
            ->columns([
                TextColumn::make('preview')
                    ->label('Matrica')
                    ->state(fn (LegacyLabel $record): HtmlString => new HtmlString(
                        '<span style="display:inline-block;padding:2px 10px;border-radius:4px;font-weight:700;background:'
                        .e($record->background_color).';color:'.e($record->font_color).'">'.e($record->name).'</span>'
                    ))
                    ->description(fn (LegacyLabel $record): ?string => $record->image ? 'régi kép: '.$record->image : null),
                ImageColumn::make('image_url')->label('Régi kép')->imageHeight(30)->toggleable(isToggledHiddenByDefault: true),
                TextInputColumn::make('background_color')->label('Háttér')->type('color')->rules(['regex:/^#[0-9A-Fa-f]{6}$/']),
                TextInputColumn::make('font_color')->label('Szöveg')->type('color')->rules(['regex:/^#[0-9A-Fa-f]{6}$/']),
                TextColumn::make('products_count')
                    ->label('Termékek')
                    ->formatStateUsing(fn (LegacyLabel $record, $state): string => match (true) {
                        $record->auto_condition === 'new' => 'automatikus (Új státusz: '.LegacyProduct::query()
                            ->whereHas('stickers', fn ($q) => $q->where('name', 'like', '%Új%'))->count().')',
                        $record->isAutomatic() => 'automatikus',
                        $record->auto_condition === LegacyLabel::LEGACY_ACTION => (string) $record->targetProducts()->count(),
                        default => (string) $state,
                    })
                    ->sortable(),
                SelectColumn::make('auto_condition')->label('Megjelenés')->options(LegacyLabel::AUTO_CONDITIONS)->selectablePlaceholder(false),
                ToggleColumn::make('enabled')->label('Feltöltés'),
                SelectColumn::make('position')->label('Pozíció')->options(LegacyLabel::POSITIONS)->selectablePlaceholder(false),
                SelectColumn::make('sticker_size')->label('Méret')->options(LegacyLabel::SIZES)->selectablePlaceholder(false),
                ToggleColumn::make('visible_on_list')->label('Listában'),
                ToggleColumn::make('visible_on_details')->label('Termékoldalon'),
                TextColumn::make('unas_status')
                    ->label('UNAS')
                    ->badge()
                    ->placeholder('Nincs feltöltve')
                    ->formatStateUsing(fn (?string $state): string => LegacyLabel::UNAS_STATUS_LABELS[$state] ?? (string) $state)
                    ->color(fn (?string $state): string => LegacyCatalogActions::statusColor($state))
                    ->tooltip(fn (LegacyLabel $record): ?string => $record->unas_error),
                TextColumn::make('unas_id')->label('UNAS ID')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordActions([
                // API UNAS не привязывает стикеры к товарам — артикулы для ручного назначения в админке UNAS
                Action::make('skus')
                    ->label('Cikkszámok')
                    ->icon('heroicon-o-clipboard-document-list')
                    ->color('gray')
                    ->visible(fn (LegacyLabel $record): bool => ! $record->isAutomatic())
                    ->modalHeading(fn (LegacyLabel $record): string => "„{$record->name}” matrica — cikkszámok")
                    ->modalDescription('A UNAS API nem engedi a matricát termékhez rendelni. UNAS admin → Termékek: szűrj ezekre a cikkszámokra (vesszővel elválasztva), jelöld ki mind, majd tömeges módosítással add hozzá a matricát.')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Bezár')
                    ->schema(fn (LegacyLabel $record): array => [
                        Textarea::make('skus')
                            ->label(fn (): string => $record->targetProducts()->count().' termék')
                            ->default(fn (): string => $record->targetProducts()->orderBy('sku')->pluck('sku')->implode(','))
                            ->rows(10)
                            ->readOnly(),
                    ]),
                Action::make('upload')
                    ->label('UNAS')
                    ->icon('heroicon-o-cloud-arrow-up')
                    ->visible(fn (LegacyLabel $record): bool => $record->enabled)
                    ->action(fn (LegacyLabel $record) => self::upload(collect([$record]))),
            ]);
    }

    /**
     * Стикеров мало — отправляем сразу одним setSticker, без очереди.
     *
     * @param  Collection<int, LegacyLabel>  $labels
     */
    public static function upload(Collection $labels): void
    {
        try {
            $result = app(LegacyLabelUploadService::class)->upload($labels);
        } catch (UnasApiException $exception) {
            Notification::make()->title('UNAS hiba')->body($exception->getMessage())->danger()->send();

            return;
        }

        if ($result['uploaded'] + $result['failed'] === 0) {
            Notification::make()->title('Nincs feltöltendő matrica')->body('Csak a „Feltöltés” kapcsolóval engedélyezett matricák kerülnek fel.')->warning()->send();

            return;
        }

        Notification::make()
            ->title('Matricák feltöltve')
            ->body("Sikeres: {$result['uploaded']}, hibás: {$result['failed']}. Szöveges matricák (a UNAS API nem enged képet feltölteni — a képet a UNAS adminban lehet cserélni). A termékekhez a termékek feltöltésekor kapcsolódnak.")
            ->{$result['failed'] > 0 ? 'warning' : 'success'}()
            ->send();
    }

    public static function getPages(): array
    {
        return ['index' => ListLegacyLabels::route('/')];
    }
}
