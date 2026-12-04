<?php

namespace App\Filament\Resources\Products\Schemas;

use App\Models\Category;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

class ProductForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('cikkszam')
                    ->required(),
                TextInput::make('termek_nev')
                    ->required(),
                TextInput::make('csv_id')
                    ->label('CSV termékazonosító')
                    ->disabled()
                    ->dehydrated(false),
                Textarea::make('additional_products')
                    ->label('Kapcsolódó termékek CSV ID-i')
                    ->formatStateUsing(fn (?array $state): string => implode('|', $state ?? []))
                    ->disabled()
                    ->dehydrated(false)
                    ->columnSpanFull(),
                TextInput::make('statusz'),
                TextInput::make('netto_ar')
                    ->numeric(),
                TextInput::make('brutto_ar')
                    ->numeric(),
                TextInput::make('akcios_netto_ar')
                    ->numeric(),
                TextInput::make('akcios_brutto_ar')
                    ->numeric(),
                DatePicker::make('akcio_kezdet'),
                DatePicker::make('akcio_lejarat'),
                Select::make('kategoria')
                    ->label('Kategória')
                    ->options(function (): array {
                        $categories = Category::query()
                            ->whereNotNull('legacy_id')
                            ->get(['id', 'legacy_id', 'parent_id', 'name']);
                        $categoriesById = $categories->keyBy('id')->all();

                        return $categories
                            ->mapWithKeys(fn (Category $category): array => [
                                $category->legacy_id => $category->treePath('|', $categoriesById, true),
                            ])
                            ->all();
                    })
                    ->searchable(),
                Textarea::make('rovid_leiras')
                    ->columnSpanFull(),
                RichEditor::make('tulajdonsagok')
                    ->label('Tulajdonságok')
                    ->json(false)
                    ->columnSpanFull(),
                Textarea::make('kep_link')
                    ->columnSpanFull(),
                TextInput::make('link'),
                TextInput::make('min_menny')
                    ->numeric(),
                TextInput::make('max_menny')
                    ->numeric(),
                TextInput::make('egyseg'),
                TextInput::make('keszlet')
                    ->label('Készlet')
                    ->numeric()
                    ->minValue(0),
                TextInput::make('sef_url'),
                TextInput::make('kep_alt_title'),
                TextInput::make('kep_filenev'),
                FileUpload::make('og_image')
                    ->image(),
                TextInput::make('seo_title'),
                TextInput::make('seo_robots'),
                Textarea::make('seo_description')
                    ->columnSpanFull(),
                Textarea::make('seo_keywords')
                    ->columnSpanFull(),
            ]);
    }
}
