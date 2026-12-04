<?php

namespace App\Filament\Imports;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductParameter;
use Filament\Actions\Imports\ImportColumn;
use Filament\Actions\Imports\Importer;
use Filament\Actions\Imports\Models\Import;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;

class ProductImporter extends Importer
{
    protected static ?string $model = Product::class;

    public static function getColumns(): array
    {
        return [
            ImportColumn::make('cikkszam')
                ->label('Cikkszám')
                ->requiredMapping()
                ->rules(['required', 'max:255']),
            ImportColumn::make('termek_nev')
                ->label('Termék Név')
                ->requiredMapping()
                ->rules(['required', 'max:255']),
            ImportColumn::make('csv_id')
                ->label('CSV termékazonosító')
                ->exampleHeader('product_id')
                ->integer()
                ->rules(['nullable', 'integer', 'min:1']),
            ImportColumn::make('additional_products')
                ->label('Kapcsolódó termékek CSV ID-i')
                ->exampleHeader('attached_products')
                ->array('|')
                // В CSV из UNAS список часто начинается с "0" ("0|26|68") — это пустое значение, отбрасываем
                ->castStateUsing(fn (array $state): array => array_values(array_filter(
                    array_map('intval', $state),
                    fn (int $csvId): bool => $csvId > 0,
                )))
                ->rules(['nullable', 'array'])
                ->nestedRecursiveRules(['integer', 'min:1']),
            ImportColumn::make('statusz')
                ->label('Státusz'),
            ImportColumn::make('netto_ar')
                ->label('Nettó Ár')
                ->numeric(),
            ImportColumn::make('brutto_ar')
                ->label('Bruttó Ár')
                ->numeric(),
            ImportColumn::make('akcios_netto_ar')
                ->label('Akciós Nettó Ár')
                ->numeric(),
            ImportColumn::make('akcios_brutto_ar')
                ->label('Akciós Bruttó Ár')
                ->numeric(),
            ImportColumn::make('akcio_kezdet')
                ->label('Akció Kezdet'),
            ImportColumn::make('akcio_lejarat')
                ->label('Akció Lejárat'),
            ImportColumn::make('kategoria')
                ->label('Kategória'),
            ImportColumn::make('rovid_leiras')
                ->label('Rövid Leírás'),
            ImportColumn::make('tulajdonsagok')
                ->label('Tulajdonságok'),
            ImportColumn::make('link')
                ->label('Link'),
            ImportColumn::make('kep_link')
                ->label('Kép Link'),
            ImportColumn::make('min_menny')
                ->label('Min. Menny.')
                ->numeric(),
            ImportColumn::make('max_menny')
                ->label('Max. Menny.')
                ->numeric(),
            ImportColumn::make('egyseg')
                ->label('Egység'),
            ImportColumn::make('keszlet')
                ->label('Készlet')
                ->guess(['stock'])
                ->numeric()
                ->rules(['nullable', 'numeric', 'min:0']),
            ImportColumn::make('unit')
                ->label('Rendelési egység')
                ->fillRecordUsing(fn () => null),
            ImportColumn::make('weight')
                ->label('Súly')
                ->fillRecordUsing(fn () => null),
            ImportColumn::make('manufacturer')
                ->label('Gyártó')
                ->fillRecordUsing(fn () => null),
            ImportColumn::make('shipping_time')
                ->label('Elérhetőség')
                ->fillRecordUsing(fn () => null),
            ImportColumn::make('youtube_link')
                ->label('YouTube videó')
                ->guess(['youtube_link_hu', 'youtube'])
                ->fillRecordUsing(fn () => null),
            ImportColumn::make('sef_url')
                ->label('SEF URL'),
            ImportColumn::make('kep_alt_title')
                ->label('Kép ALT/TITLE'),
            ImportColumn::make('kep_filenev')
                ->label('Kép filenév'),
            ImportColumn::make('og_image')
                ->label('OG image'),
            ImportColumn::make('seo_title')
                ->label('SEO Title'),
            ImportColumn::make('seo_description')
                ->label('SEO Description'),
            ImportColumn::make('seo_keywords')
                ->label('SEO Keywords'),
            ImportColumn::make('seo_robots')
                ->label('SEO Robots'),
        ];
    }

    public function resolveRecord(): ?Product
    {
        return Product::firstOrNew([
            'cikkszam' => $this->data['cikkszam'],
        ]);
    }

    public function remapData(): void
    {
        foreach ([
            'csv_id' => 'product_id',
            'additional_products' => 'attached_products',
            'youtube_link' => 'youtube_link_hu',
            'keszlet' => 'stock',
        ] as $column => $header) {
            if (blank($this->columnMap[$column] ?? null) && array_key_exists($header, $this->data)) {
                $this->columnMap[$column] = $header;
            }
        }

        parent::remapData();

        // В florapack-CSV колонка "kategoria" часто содержит родительскую категорию,
        // а правильная (самая конкретная) лежит в "product_categories" (например "180|240").
        if (filled($this->data['product_categories'] ?? null)) {
            $this->data['kategoria'] = static::resolveProductCategory((string) $this->data['product_categories']);
        }

        // Главная картинка задана в "product_default_image" (только имя файла) и не всегда стоит первой в kep_link.
        // Загрузка в UNAS берёт первую картинку как base, поэтому ставим главную на первое место (вместе с её ALT).
        if (filled($this->data['product_default_image'] ?? null) && filled($this->data['kep_link'] ?? null)) {
            [$this->data['kep_link'], $this->data['kep_alt_title']] = static::moveDefaultImageFirst(
                (string) $this->data['kep_link'],
                $this->data['kep_alt_title'] ?? null,
                (string) $this->data['product_default_image'],
            );
        }
    }

    /**
     * Переставляет картинку с именем файла $defaultImage на первое место в списке "url|url|...".
     * ALT-тексты переставляются так же, если их количество совпадает с количеством картинок.
     *
     * @return array{0: string, 1: ?string}
     */
    public static function moveDefaultImageFirst(string $links, ?string $alts, string $defaultImage): array
    {
        $urls = explode('|', $links);
        $defaultImage = strtolower(trim($defaultImage));

        $position = null;

        foreach ($urls as $index => $url) {
            if (strtolower(basename((string) parse_url(trim($url), PHP_URL_PATH))) === $defaultImage) {
                $position = $index;

                break;
            }
        }

        if ($position === null || $position === 0) {
            return [$links, $alts];
        }

        $moveFirst = static function (array $items) use ($position): array {
            $item = $items[$position];
            unset($items[$position]);

            return [$item, ...array_values($items)];
        };

        $altList = $alts === null ? null : explode('|', $alts);

        if ($altList !== null && count($altList) === count($urls)) {
            $alts = implode('|', $moveFirst($altList));
        }

        return [implode('|', $moveFirst($urls)), $alts];
    }

    /**
     * Из списка legacy ID категорий ("180|240") выбирает самую глубокую по дереву категорий.
     * При равной глубине (или неизвестных категориях) берётся последняя в списке.
     */
    public static function resolveProductCategory(string $value): ?string
    {
        $ids = collect(explode('|', $value))
            ->map(fn (string $id): string => trim($id))
            ->filter(fn (string $id): bool => $id !== '')
            ->unique()
            ->values();

        if ($ids->count() <= 1) {
            return $ids->first();
        }

        $categories = Category::query()->whereIn('legacy_id', $ids->all())->get()->keyBy('legacy_id');

        $best = null;
        $bestDepth = -1;

        foreach ($ids as $id) {
            $category = $categories->get($id);
            $depth = 0;

            if ($category !== null) {
                $parentId = $category->parent_id;

                while ($parentId !== null && $depth < 50) {
                    $depth++;
                    $parentId = Category::query()->whereKey($parentId)->value('parent_id');
                }
            }

            if ($depth >= $bestDepth) {
                $best = $id;
                $bestDepth = $depth;
            }
        }

        return $best;
    }

    protected function beforeSave(): void
    {
        // Варианты товара (850549TR-1, -2, ...) в CSV имеют тот же product_id, что и основной товар.
        // csv_id уникален, поэтому вариант сохраняем без csv_id, если он уже занят другим товаром.
        if (filled($this->record->csv_id)) {
            $taken = Product::query()
                ->where('csv_id', $this->record->csv_id)
                ->when($this->record->exists, fn ($query) => $query->whereKeyNot($this->record->getKey()))
                ->exists();

            if ($taken) {
                $this->record->csv_id = null;
            }
        }

        $videoId = static::extractYoutubeVideoId($this->data['youtube_link'] ?? null);

        if ($videoId === null) {
            return;
        }

        $description = rtrim((string) $this->record->tulajdonsagok);

        // Не дублируем видео, если оно уже есть в описании (например, при повторном импорте без описания)
        if (str_contains($description, $videoId)) {
            return;
        }

        $embed = '<p><iframe width="560" height="315" src="https://www.youtube.com/embed/'.$videoId.'" '
            .'title="YouTube video" frameborder="0" '
            .'allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture" '
            .'allowfullscreen></iframe></p>';

        $this->record->tulajdonsagok = $description === '' ? $embed : $description."\n".$embed;
    }

    /**
     * В CSV из UNAS обычно лежит только ID видео (иногда с "?si=..."), но поддерживаем и полные ссылки.
     */
    public static function extractYoutubeVideoId(mixed $value): ?string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        if (preg_match('~(?:youtu\.be/|youtube(?:-nocookie)?\.com/(?:watch\?(?:.*&)?v=|embed/|shorts/|live/|v/))([A-Za-z0-9_-]{11})~', $value, $matches)) {
            return $matches[1];
        }

        if (preg_match('~^([A-Za-z0-9_-]{11})(?:[?&#].*)?$~', $value, $matches)) {
            return $matches[1];
        }

        return null;
    }

    protected function afterSave(): void
    {
        $additionalProducts = $this->data['additional_products'] ?? null;

        if (filled($additionalProducts)) {
            $relatedCsvIds = collect($additionalProducts)
                ->map(fn (int|string $csvId): int => (int) $csvId)
                ->unique()
                ->values()
                ->all();

            DB::transaction(function () use ($relatedCsvIds): void {
                $relationship = $this->record->additionalProducts();
                $relationship->detach();

                if ($relatedCsvIds !== []) {
                    $relationship->attach($relatedCsvIds);
                }
            });
        }

        foreach ([
            'unit' => 'Rendelési egység',
            'weight' => 'Súly',
            'manufacturer' => 'Gyártó',
            'shipping_time' => 'Elérhetőség',
        ] as $column => $parameterName) {
            $value = $this->data[$column] ?? null;

            if (filled($value)) {
                ProductParameter::updateOrCreate(
                    [
                        'product_id' => $this->record->id,
                        'parameter_name' => $parameterName,
                    ],
                    [
                        'parameter_type' => 'text',
                        'parameter_value' => $value,
                    ]
                );
            }
        }

        // Обработка всех колонок, начинающихся с "Paraméter:"
        foreach ($this->data as $key => $value) {
            // Проверяем что это колонка параметра и значение не пустое
            if (str_starts_with($key, 'Paraméter:') && ! empty($value)) {
                // Извлекаем название параметра и тип
                // Формат: "Paraméter: Gyártó||text"
                $parts = explode('||', $key);
                $parameterName = trim(str_replace('Paraméter:', '', $parts[0]));
                $parameterType = $parts[1] ?? 'text';

                // Создаем или обновляем параметр
                ProductParameter::updateOrCreate(
                    [
                        'product_id' => $this->record->id,
                        'parameter_name' => $parameterName,
                    ],
                    [
                        'parameter_type' => $parameterType,
                        'parameter_value' => $value,
                    ]
                );
            }
        }
    }

    public static function getCompletedNotificationBody(Import $import): string
    {
        $body = 'Импорт продуктов завершен. '.Number::format($import->successful_rows).' '.str('строка')->plural($import->successful_rows).' импортировано.';

        if ($failedRowsCount = $import->getFailedRowsCount()) {
            $body .= ' '.Number::format($failedRowsCount).' '.str('строка')->plural($failedRowsCount).' не удалось импортировать.';
        }

        return $body;
    }
}
