<?php

namespace App\Services;

use App\Exceptions\UnasApiException;
use Illuminate\Support\Facades\Cache;

/**
 * Параметры товаров UNAS (Termék paraméterek): имя => ID.
 *
 * UNAS принимает в setProduct только параметры, уже созданные в магазине
 * ("Invalid product parameter name: …"). ensure() создаёт недостающие одним setProductParameter.
 * Карта кэшируется, поэтому API вызывается только при появлении нового имени.
 */
class UnasProductParameterRegistry
{
    private const KEY = 'unas-product-parameters';

    public function __construct(private readonly UnasApiClient $client) {}

    /**
     * @param  array<int, string>  $names
     * @return array<string, int> ID для всех запрошенных имён
     *
     * @throws UnasApiException если параметр создать не удалось
     */
    public function ensure(array $names): array
    {
        $names = array_values(array_unique(array_filter(array_map('trim', $names))));

        if ($names === []) {
            return [];
        }

        $known = Cache::get(self::KEY, []);

        if (array_diff($names, array_keys($known)) === []) {
            return array_intersect_key($known, array_flip($names));
        }

        return Cache::lock(self::KEY.':lock', 120)->block(120, function () use ($names): array {
            $known = $this->client->listProductParameters();
            $missing = array_values(array_diff($names, array_keys($known)));

            if ($missing !== []) {
                $results = $this->client->setProductParametersTree(array_map(fn (string $name): array => [
                    'Action' => 'add',
                    'Lang' => 'hu',
                    'Name' => $name,
                    'Type' => 'text',
                    'Display' => [
                        'ProductList' => 'no',
                        'ProductDetails' => 'yes',
                        'ExportFeed' => 'yes',
                        'AdminProductExport' => 'yes',
                    ],
                    'Usable' => [
                        'Compare' => 'yes',
                        'Filter' => 'no',
                    ],
                ], $missing));

                $errors = [];

                foreach ($missing as $index => $name) {
                    $result = $results[$index] ?? null;

                    if (($result['status'] ?? 'error') === 'ok' && ($result['id'] ?? null) !== null) {
                        $known[$name] = $result['id'];
                    } else {
                        $errors[] = "{$name}: ".($result['error'] ?? 'nincs azonosító');
                    }
                }

                if ($errors !== []) {
                    // Возможно, создан, но ID не вернулся — перечитываем список
                    $known = $this->client->listProductParameters() + $known;
                    $errors = array_filter($errors, fn (string $error): bool => ! isset($known[explode(': ', $error)[0]]));
                }

                if ($errors !== []) {
                    Cache::put(self::KEY, $known, now()->addHours(6));

                    throw new UnasApiException('Termék paraméter létrehozása sikertelen: '.implode('; ', $errors));
                }
            }

            Cache::put(self::KEY, $known, now()->addHours(6));

            return array_intersect_key($known, array_flip($names));
        });
    }

    public function forget(): void
    {
        Cache::forget(self::KEY);
    }
}
