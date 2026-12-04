<?php

namespace App\Filament\Actions;

use App\Services\UnasCategoryUploadService;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Collection;

class UnasCategoryUploadBulkAction
{
    public static function make(): BulkAction
    {
        return BulkAction::make('upload_categories_to_unas')
            ->label('Отправить категории в UNAS')
            ->icon('heroicon-o-cloud-arrow-up')
            ->requiresConfirmation()
            ->modalHeading('Отправка категорий в UNAS')
            ->modalDescription('Выбранные категории будут созданы или обновлены в UNAS. Заполненный URL фото будет импортирован.')
            ->modalSubmitActionLabel('Отправить')
            ->accessSelectedRecords()
            ->action(function (Collection $records): void {
                $result = app(UnasCategoryUploadService::class)->upload($records);
                $body = "Создано: {$result['created']}; обновлено: {$result['updated']}; пропущено: {$result['skipped']}; ошибок: {$result['failed']}.";
                $details = array_slice($result['errors'], 0, 8);

                if ($details !== []) {
                    $body .= "\n".implode("\n", $details);
                }

                if (count($result['errors']) > count($details)) {
                    $body .= "\n... и ещё ".(count($result['errors']) - count($details)).'.';
                }

                $notification = Notification::make()
                    ->title('Отправка категорий завершена')
                    ->body($body)
                    ->duration(12000);

                if ($result['failed'] > 0) {
                    $notification->warning();
                } else {
                    $notification->success();
                }

                $notification->send();
            })
            ->deselectRecordsAfterCompletion();
    }
}
