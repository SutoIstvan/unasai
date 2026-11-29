<?php

namespace App\Filament\Resources\Products\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class AdditionalProductsRelationManager extends RelationManager
{
    protected static string $relationship = 'additionalProducts';

    protected static ?string $title = 'Kapcsolódó termékek';

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('termek_nev')
            ->columns([
                TextColumn::make('csv_id')
                    ->label('CSV ID')
                    ->sortable(),
                TextColumn::make('cikkszam')
                    ->label('Cikkszám')
                    ->searchable(),
                TextColumn::make('termek_nev')
                    ->label('Termék neve')
                    ->searchable(),
            ])
            ->recordActions([])
            ->toolbarActions([])
            ->emptyStateHeading('Nincsenek kapcsolódó termékek')
            ->emptyStateDescription('A kapcsolatok az attached_products CSV mező importálásakor jönnek létre.');
    }
}
