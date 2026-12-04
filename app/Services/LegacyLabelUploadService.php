<?php

namespace App\Services;

use App\Exceptions\UnasApiException;
use App\Exceptions\UnasRateLimitException;
use App\Models\LegacyLabel;
use Illuminate\Support\Collection;

/**
 * Метки старого шопа → стикеры (matricák) UNAS через setSticker.
 *
 * Проверено на магазине:
 *  - картинку стикера через API задать нельзя (ImageUrl → "add/modify error", прочие узлы игнорируются),
 *    поэтому стикеры текстовые: подпись + цвет фона/текста. Картинку можно потом поменять вручную в админке UNAS;
 *  - при add обязательны Lang, Position и Config (размер/шрифт/цвета), иначе "add error";
 *  - имя стикера уникально — уже существующий в UNAS стикер с тем же именем обновляем (modify), а не создаём.
 */
class LegacyLabelUploadService
{
    public function __construct(private readonly UnasApiClient $client) {}

    /**
     * @param  Collection<int, LegacyLabel>  $labels
     * @return array{uploaded: int, failed: int}
     */
    public function upload(Collection $labels): array
    {
        $labels = $labels->filter(fn (LegacyLabel $label): bool => $label->enabled)->values();
        $stats = ['uploaded' => 0, 'failed' => 0];

        if ($labels->isEmpty()) {
            return $stats;
        }

        // Стикеры, уже существующие в UNAS (например, удалённые у нас ID или созданные вручную)
        $existing = $this->client->listStickers();

        foreach ($labels as $label) {
            if ($label->unas_id === null && isset($existing[$label->name])) {
                $label->unas_id = $existing[$label->name];
            } elseif ($label->unas_id !== null && ! in_array((int) $label->unas_id, $existing, true)) {
                $label->unas_id = $existing[$label->name] ?? null; // стикер удалили в UNAS
            }
        }

        // По одному стикеру в запросе: ошибка одного не останавливает остальные (их всего ~15)
        foreach ($labels as $label) {
            try {
                $result = $this->client->setStickersTree([$this->payload($label)])[0];
            } catch (UnasRateLimitException $exception) {
                throw $exception;
            } catch (UnasApiException $exception) {
                $result = ['id' => null, 'status' => 'error', 'error' => $exception->getMessage()];
            }

            $ok = $result['status'] === 'ok';
            $stats[$ok ? 'uploaded' : 'failed']++;

            $label->forceFill($ok
                ? [
                    'unas_id' => $result['id'] ?? $label->unas_id,
                    'unas_status' => LegacyLabel::UNAS_UPLOADED,
                    'unas_error' => null,
                    'unas_uploaded_at' => now(),
                ]
                : [
                    'unas_status' => LegacyLabel::UNAS_ERROR,
                    'unas_error' => mb_substr((string) $result['error'], 0, 2000),
                ])->saveQuietly();
        }

        return $stats;
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(LegacyLabel $label): array
    {
        return [
            'Action' => $label->unas_id ? 'modify' : 'add',
            'Id' => $label->unas_id,
            'Lang' => 'hu',
            'Name' => $label->name,
            'Type' => 'text',
            'Caption' => $label->name,
            'Tooltip' => $label->name,
            'Position' => $label->position,
            'VisibleOnList' => $label->visible_on_list ? 'yes' : 'no',
            'VisibleOnDetails' => $label->visible_on_details ? 'yes' : 'no',
            'Order' => $label->legacy_position,
            'Config' => [
                'StickerSize' => array_key_exists($label->sticker_size, LegacyLabel::SIZES) ? $label->sticker_size : 'medium',
                'FontSize' => 'medium',
                'FontWeight' => '700',
                'FontColor' => $label->font_color,
                'BackgroundColor' => $label->background_color,
                'AutoDisplayConnection' => 'or',
                // manual — на привязанных товарах; sale/new/... — UNAS сам показывает по условию
                'AutoDisplayConditions' => ['AutoDisplayCondition' => [$label->unasCondition()]],
            ],
        ];
    }
}
