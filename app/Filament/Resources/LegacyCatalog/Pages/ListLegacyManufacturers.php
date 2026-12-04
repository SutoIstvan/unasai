<?php

namespace App\Filament\Resources\LegacyCatalog\Pages;

use App\Filament\Resources\LegacyCatalog\LegacyManufacturerResource;
use Filament\Resources\Pages\ListRecords;

class ListLegacyManufacturers extends ListRecords
{
    protected static string $resource = LegacyManufacturerResource::class;
}
