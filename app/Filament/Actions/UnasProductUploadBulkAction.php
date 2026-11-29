<?php

namespace App\Filament\Actions;

use App\Exceptions\UnasApiException;
use App\Services\UnasProductUploadService;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Collection;

class UnasProductUploadBulkAction
{
    public static function make(): BulkAction
    {
        return BulkAction::make('upload_products_to_unas')
            ->label('Загрузить в UNAS')
            ->icon('heroicon-o-cloud-arrow-up')
            ->requiresConfirmation()
            ->modalHeading('Загрузка товаров в UNAS')
            ->modalDescription('Выбранные товары будут созданы или обновлены в магазине по артикулу.')
            ->modalSubmitActionLabel('Загрузить')
            ->accessSelectedRecords()
            ->action(function (Collection $records): void {
                try {
                    $result = app(UnasProductUploadService::class)->upload($records);
                } catch (UnasApiException $exception) {
                    Notification::make()
                        ->title('Ошибка загрузки в UNAS')
                        ->body($exception->getMessage())
                        ->danger()
                        ->persistent()
                        ->send();

                    return;
                }

                $body = "Создано: {$result['created']}; обновлено: {$result['updated']}; ошибок: {$result['failed']}.";
                $details = array_slice(
                    [...$result['errors'], ...$result['warnings']],
                    0,
                    8,
                );

                if ($details !== []) {
                    $body .= "\n".implode("\n", $details);
                }

                if (count($result['errors']) + count($result['warnings']) > count($details)) {
                    $body .= "\n... и ещё ".(count($result['errors']) + count($result['warnings']) - count($details)).'.';
                }

                $notification = Notification::make()
                    ->title('Загрузка в UNAS завершена')
                    ->body($body)
                    ->duration(12000);

                if ($result['failed'] > 0 || $result['warnings'] !== []) {
                    $notification->warning();
                } else {
                    $notification->success();
                }

                $notification->send();
            })
            ->deselectRecordsAfterCompletion();
    }
}
