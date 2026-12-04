<?php

namespace App\Filament\Resources\Orders;

use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Models\Order;
use App\Services\UnasOrderUploadService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\HtmlString;

class OrderResource extends Resource
{
    protected static ?string $model = Order::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingBag;

    protected static ?string $recordTitleAttribute = 'legacy_id';

    protected static ?string $navigationLabel = 'Rendelések';

    protected static ?string $modelLabel = 'rendelés';

    protected static ?string $pluralModelLabel = 'Rendelések';

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('ordered_at', 'desc')
            ->poll(fn (): ?string => Order::where('unas_status', Order::UNAS_QUEUED)->exists() ? '10s' : null)
            ->columns([
                TextColumn::make('legacy_id')->label('Régi #')->searchable()->sortable(),
                TextColumn::make('ordered_at')->label('Dátum')->dateTime('Y.m.d H:i')->sortable(),
                TextColumn::make('name')
                    ->label('Vásárló')
                    ->description(fn (Order $record): ?string => $record->email)
                    ->searchable(['name', 'email']),
                TextColumn::make('legacy_status')
                    ->label('Régi státusz')
                    ->badge()
                    ->color(fn (string $state): string => $state === 'unfinished' ? 'gray' : 'info')
                    ->formatStateUsing(fn (string $state): string => Order::LEGACY_STATUS_LABELS[$state] ?? $state),
                TextColumn::make('items_count')
                    ->label('Tételek')
                    ->tooltip(fn (Order $record): HtmlString => new HtmlString(collect($record->items)
                        ->map(fn (array $item): string => e(($item['sku'] ? "[{$item['sku']}] " : '').$item['name'].' × '.$item['qty'].' — '.number_format($item['price_gross'], 0, ',', ' ').' Ft'))
                        ->implode('<br>'))),
                TextColumn::make('total_gross')
                    ->label('Összesen')
                    ->formatStateUsing(fn ($state): string => number_format((float) $state, 0, ',', ' ').' Ft')
                    ->sortable(),
                TextColumn::make('unas_status')
                    ->label('UNAS')
                    ->badge()
                    ->placeholder('Nincs feltöltve')
                    ->formatStateUsing(fn (?string $state): string => Order::UNAS_STATUS_LABELS[$state] ?? (string) $state)
                    ->color(fn (?string $state): string => match ($state) {
                        Order::UNAS_UPLOADED => 'success',
                        Order::UNAS_QUEUED => 'warning',
                        Order::UNAS_ERROR => 'danger',
                        default => 'gray',
                    })
                    ->tooltip(fn (Order $record): ?string => $record->unas_error)
                    ->sortable(),
                TextColumn::make('unas_key')->label('UNAS azonosító')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('unas_status')
                    ->label('UNAS státusz')
                    ->options(['none' => 'Nincs feltöltve'] + Order::UNAS_STATUS_LABELS)
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        null, '' => $query,
                        'none' => $query->whereNull('unas_status'),
                        default => $query->where('unas_status', $data['value']),
                    }),
                SelectFilter::make('legacy_status')
                    ->label('Régi státusz')
                    ->options(Order::LEGACY_STATUS_LABELS),
            ])
            ->recordActions([
                Action::make('upload')
                    ->label('UNAS')
                    ->icon('heroicon-o-cloud-arrow-up')
                    ->requiresConfirmation()
                    ->modalDescription('A rendelés létrejön a UNAS-ban (e-mail értesítés nélkül). Ismételten nem küldhető.')
                    ->visible(fn (Order $record): bool => $record->unas_key === null && $record->unas_status !== Order::UNAS_QUEUED)
                    ->action(fn (Order $record) => self::dispatchUpload([$record->id])),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('upload_to_unas')
                        ->label('Feltöltés UNAS-ba')
                        ->icon('heroicon-o-cloud-arrow-up')
                        ->requiresConfirmation()
                        ->modalDescription('A kiválasztott rendelések létrejönnek a UNAS-ban (e-mail értesítés nélkül). A már feltöltötteket kihagyjuk.')
                        ->action(fn (Collection $records) => self::dispatchUpload($records->modelKeys()))
                        ->deselectRecordsAfterCompletion(),
                ]),
            ]);
    }

    /**
     * @param  Builder<Order>|array<int, int>  $orders
     */
    public static function dispatchUpload(Builder|array $orders): void
    {
        $result = app(UnasOrderUploadService::class)->dispatch($orders);

        if ($result['orders'] === 0) {
            Notification::make()->title('Nincs feltöltendő rendelés')->warning()->send();

            return;
        }

        Notification::make()
            ->title('Feltöltés elindítva')
            ->body("{$result['orders']} rendelés, {$result['jobs']} feladat a sorban. A státusz automatikusan frissül (queue worker szükséges).")
            ->success()
            ->send();
    }

    public static function getPages(): array
    {
        return [
            'index' => ListOrders::route('/'),
        ];
    }
}
