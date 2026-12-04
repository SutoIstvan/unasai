<?php

namespace App\Filament\Actions;

use App\Models\Product;
use App\Services\UnasProductQueue;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Radio;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class UnasProductUploadBulkAction
{
    /** Выбранные товары → очередь. */
    public static function make(): BulkAction
    {
        return BulkAction::make('upload_products_to_unas')
            ->label('Загрузить в UNAS')
            ->icon('heroicon-o-cloud-arrow-up')
            ->requiresConfirmation()
            ->modalHeading('Загрузка товаров в UNAS')
            ->modalDescription('Выбранные товары будут поставлены в очередь и отправлены пачками по 100 с соблюдением лимитов UNAS API. Статус виден в колонке «UNAS».')
            ->modalSubmitActionLabel('В очередь')
            ->action(fn (Collection $records) => self::dispatch($records->modelKeys()))
            ->deselectRecordsAfterCompletion();
    }

    /** Все товары (или только не загруженные / с ошибкой) → очередь. */
    public static function makeAll(): Action
    {
        return Action::make('upload_all_products_to_unas')
            ->label('Összes feltöltése UNAS-ba')
            ->icon('heroicon-o-cloud-arrow-up')
            ->color('primary')
            ->modalHeading('Все товары → UNAS')
            ->modalDescription(function (): string {
                $total = Product::count();
                $queue = app(UnasProductQueue::class);
                $minutes = $queue->estimateMinutes((int) ceil($total / 100));

                $text = "Всего товаров: {$total}. Отправка идёт в фоне пачками по 100 с соблюдением лимитов UNAS; "
                    ."все товары — примерно {$minutes} мин. Нужен запущенный queue worker.";
                $ban = app(\App\Services\UnasRateLimiter::class)->banRemaining();

                if ($ban !== null) {
                    $text .= ' ВНИМАНИЕ: UNAS API сейчас заблокирован ещё ~'.ceil($ban / 60).' мин — задачи будут ждать окончания блокировки.';
                }

                return $text;
            })
            ->schema([
                Radio::make('scope')
                    ->label('Какие товары отправить')
                    ->options([
                        'pending' => 'Ещё не загруженные и с ошибкой',
                        'errors' => 'Только с ошибкой',
                        'all' => 'Все товары',
                    ])
                    ->default('pending')
                    ->required(),
            ])
            ->modalSubmitActionLabel('В очередь')
            ->action(function (array $data): void {
                $query = Product::query();

                match ($data['scope']) {
                    'errors' => $query->where('unas_status', Product::UNAS_ERROR),
                    'pending' => $query->where(fn (Builder $query) => $query
                        ->whereNull('unas_status')
                        ->orWhere('unas_status', Product::UNAS_ERROR)),
                    default => null,
                };

                self::dispatch($query);
            });
    }

    /**
     * @param  Builder<Product>|array<int, int>  $products
     */
    private static function dispatch(Builder|array $products): void
    {
        $result = app(UnasProductQueue::class)->dispatch($products);

        if ($result['products'] === 0) {
            Notification::make()->title('Нечего отправлять')->body('Подходящих товаров нет или они уже в очереди.')->warning()->send();

            return;
        }

        Notification::make()
            ->title('Товары поставлены в очередь')
            ->body("Товаров: {$result['products']}, пачек: {$result['jobs']}. Ориентировочно: ~{$result['estimated_minutes']} мин. Статус — в колонке «UNAS».")
            ->success()
            ->duration(12000)
            ->send();
    }
}
