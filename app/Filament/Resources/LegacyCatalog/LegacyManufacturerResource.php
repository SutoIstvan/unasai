<?php

namespace App\Filament\Resources\LegacyCatalog;

use App\Filament\Resources\LegacyCatalog\Pages\ListLegacyManufacturers;
use App\Models\LegacyManufacturer;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

class LegacyManufacturerResource extends Resource
{
    protected static ?string $model = LegacyManufacturer::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static string|UnitEnum|null $navigationGroup = LegacyCatalogActions::GROUP;

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Gyártók';

    protected static ?string $modelLabel = 'gyártó';

    protected static ?string $pluralModelLabel = 'Gyártók';

    protected static ?string $slug = 'mysql/manufacturers';

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->modifyQueryUsing(fn ($query) => $query->withCount('products'))
            ->columns([
                TextColumn::make('legacy_id')->label('Régi ID')->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('name')->label('Név')->searchable()->sortable(),
                TextColumn::make('discount')
                    ->label('Kedvezmény')
                    ->formatStateUsing(fn ($state): string => (float) $state > 0 ? number_format((float) $state, 2, ',', ' ').' %' : '—')
                    ->color(fn ($state): string => (float) $state > 0 ? 'success' : 'gray')
                    ->sortable(),
                TextColumn::make('products_count')->label('Termékek')->sortable(),
                IconColumn::make('active')->label('Aktív')->boolean(),
            ])
            ->headerActions([LegacyCatalogActions::import()]);
    }

    public static function getPages(): array
    {
        return ['index' => ListLegacyManufacturers::route('/')];
    }
}
