<?php

namespace App\Filament\Resources\LegacyCatalog;

use App\Models\LegacyCategory;
use App\Models\LegacyLabel;
use App\Models\LegacyProduct;
use App\Services\LegacyCatalogImportService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Throwable;

/** Общие действия вкладок «MySQL katalógus». */
class LegacyCatalogActions
{
    public const GROUP = 'MySQL katalógus';

    /** Импорт всего каталога: производители → категории → товары и связи. */
    public static function import(): Action
    {
        return Action::make('import_mysql')
            ->label('Importálás MySQL-ből')
            ->icon('heroicon-o-arrow-down-tray')
            ->requiresConfirmation()
            ->modalHeading('Katalógus importálása MySQL-ből')
            ->modalDescription('Beolvassa a gyártókat (kedvezménnyel), a kategóriafát (kedvezménnyel) és a termékeket a kapcsolataikkal (kategóriák, kiegészítő termékek). Ismételt futtatáskor frissít; a megváltozott, már feltöltött elemek újra feltöltendővé válnak.')
            ->action(function (LegacyCatalogImportService $service): void {
                try {
                    $result = $service->import();
                } catch (Throwable $exception) {
                    Notification::make()->title('Importálási hiba')->body($exception->getMessage())->danger()->send();

                    return;
                }

                $line = fn (string $label, array $s): string => "{$label}: új {$s['created']}, frissítve {$s['updated']}, változatlan {$s['unchanged']}";

                Notification::make()
                    ->title('Katalógus importálva')
                    ->body(implode("\n", [
                        $line('Gyártók', $result['manufacturers']),
                        $line('Kategóriák', $result['categories']),
                        $line('Matricák', $result['labels']),
                        $line('Termékek', $result['products'])." (javított cikkszám: {$result['products']['sku_fixed']})",
                        "Csatolmányok: {$result['attachments']['files']} dokumentum {$result['attachments']['products']} terméknél (változott: {$result['attachments']['updated']})",
                        $line('Oldalak', $result['pages']),
                        $line('Hírek', $result['news']),
                        $line('Galériák', $result['galleries']),
                    ]))
                    ->success()
                    ->duration(20000)
                    ->send();
            });
    }

    /**
     * Сброс связи с UNAS (после удаления категорий/товаров в UNAS): следующая отправка создаст их заново.
     *
     * @param  class-string<LegacyCategory|LegacyProduct|LegacyLabel>  $model
     */
    public static function resetUnas(string $model, string $what): Action
    {
        return Action::make('reset_unas')
            ->label('UNAS kapcsolat törlése')
            ->icon('heroicon-o-link-slash')
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription("Minden {$what} UNAS azonosítója és státusza törlődik itt (a UNAS-ban semmi nem változik). Akkor használd, ha a UNAS-ban törölted őket, és újra fel kell tölteni mindet.")
            ->action(function () use ($model, $what): void {
                $fields = ['unas_id' => null, 'unas_status' => null, 'unas_error' => null, 'unas_uploaded_at' => null];

                if ($model === LegacyProduct::class) {
                    $fields += ['unas_images_hash' => null, 'unas_relations_at' => null];
                }

                $count = $model::query()->update($fields);
                Notification::make()->title('UNAS kapcsolat törölve')->body("{$count} {$what}.")->success()->send();
            });
    }

    public static function statusColor(?string $state): string
    {
        return match ($state) {
            'uploaded' => 'success',
            'queued' => 'warning',
            'error' => 'danger',
            default => 'gray',
        };
    }
}
