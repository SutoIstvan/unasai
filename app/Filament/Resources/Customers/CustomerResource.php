<?php

namespace App\Filament\Resources\Customers;

use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Models\Customer;
use App\Services\UnasCustomerUploadService;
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
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class CustomerResource extends Resource
{
    protected static ?string $model = Customer::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static ?string $recordTitleAttribute = 'email';

    protected static ?string $navigationLabel = 'Vásárlók';

    protected static ?string $modelLabel = 'vásárló';

    protected static ?string $pluralModelLabel = 'Vásárlók';

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('legacy_id', 'desc')
            ->poll(fn (): ?string => Customer::where('unas_status', Customer::UNAS_QUEUED)->exists() ? '10s' : null)
            ->columns([
                TextColumn::make('legacy_id')->label('Régi ID')->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('email')
                    ->label('E-mail')
                    ->searchable()
                    ->sortable()
                    ->copyable(),
                TextColumn::make('name')
                    ->label('Név')
                    ->description(fn (Customer $record): ?string => $record->company_name)
                    ->searchable(['name', 'company_name'])
                    ->sortable(),
                TextColumn::make('phone')->label('Telefon')->searchable()->toggleable(),
                TextColumn::make('billing_address')
                    ->label('Számlázási cím')
                    ->state(fn (Customer $record): string => trim("{$record->billing_zip} {$record->billing_city}, {$record->billing_street}", ' ,'))
                    ->wrap()
                    ->toggleable(),
                TextColumn::make('shipping_address')
                    ->label('Szállítási cím')
                    ->state(fn (Customer $record): string => trim("{$record->shipping_zip} {$record->shipping_city}, {$record->shipping_street}", ' ,'))
                    ->wrap()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('reward')->label('Pontok')->numeric()->sortable(),
                IconColumn::make('newsletter')->label('Hírlevél')->boolean()->toggleable(),
                IconColumn::make('active')->label('Aktív')->boolean()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('registered_at')->label('Regisztrált')->dateTime('Y.m.d')->sortable()->toggleable(),
                TextColumn::make('unas_status')
                    ->label('UNAS')
                    ->badge()
                    ->placeholder('Nincs feltöltve')
                    ->formatStateUsing(fn (?string $state): string => Customer::UNAS_STATUS_LABELS[$state] ?? (string) $state)
                    ->color(fn (?string $state): string => match ($state) {
                        Customer::UNAS_UPLOADED => 'success',
                        Customer::UNAS_QUEUED => 'warning',
                        Customer::UNAS_ERROR => 'danger',
                        default => 'gray',
                    })
                    ->tooltip(fn (Customer $record): ?string => $record->unas_error)
                    ->sortable(),
                TextColumn::make('unas_id')->label('UNAS ID')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('unas_status')
                    ->label('UNAS státusz')
                    ->options(['none' => 'Nincs feltöltve'] + Customer::UNAS_STATUS_LABELS)
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        null, '' => $query,
                        'none' => $query->whereNull('unas_status'),
                        default => $query->where('unas_status', $data['value']),
                    }),
                TernaryFilter::make('newsletter')->label('Hírlevél'),
                TernaryFilter::make('has_points')
                    ->label('Van pontja')
                    ->queries(
                        true: fn (Builder $query) => $query->where('reward', '>', 0),
                        false: fn (Builder $query) => $query->where('reward', 0),
                    ),
            ])
            ->recordActions([
                Action::make('upload')
                    ->label('UNAS')
                    ->icon('heroicon-o-cloud-arrow-up')
                    ->visible(fn (Customer $record): bool => $record->unas_status !== Customer::UNAS_QUEUED)
                    ->action(fn (Customer $record) => self::dispatchUpload([$record->id])),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('upload_to_unas')
                        ->label('Feltöltés UNAS-ba')
                        ->icon('heroicon-o-cloud-arrow-up')
                        ->requiresConfirmation()
                        ->modalDescription('A kiválasztott vásárlók létrejönnek / frissülnek a UNAS-ban (cím, telefon, pontok, hírlevél). Jelszó nem kerül át.')
                        ->action(fn (Collection $records) => self::dispatchUpload($records->modelKeys()))
                        ->deselectRecordsAfterCompletion(),
                ]),
            ]);
    }

    /**
     * @param  Builder<Customer>|array<int, int>  $customers
     */
    public static function dispatchUpload(Builder|array $customers): void
    {
        $result = app(UnasCustomerUploadService::class)->dispatch($customers);

        if ($result['customers'] === 0) {
            Notification::make()->title('Nincs feltöltendő vásárló')->warning()->send();

            return;
        }

        Notification::make()
            ->title('Feltöltés elindítva')
            ->body("{$result['customers']} vásárló, {$result['jobs']} feladat a sorban (100 vásárló / kérés). A státusz automatikusan frissül (queue worker szükséges).")
            ->success()
            ->send();
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCustomers::route('/'),
        ];
    }
}
