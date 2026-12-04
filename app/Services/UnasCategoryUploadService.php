<?php

namespace App\Services;

use App\Exceptions\UnasApiException;
use App\Models\Category;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;

class UnasCategoryUploadService
{
    private const MAX_CATEGORIES_PER_UPLOAD = 100;

    /**
     * @var array<int, int>
     */
    private array $categoryIdCache = [];

    /**
     * @var array<int, string>
     */
    private array $categoryActionCache = [];

    public function __construct(private readonly UnasApiClient $client) {}

    /**
     * @param  Collection<int, Category>  $selectedCategories
     * @return array{created: int, updated: int, skipped: int, failed: int, errors: array<int, string>}
     */
    public function upload(Collection $selectedCategories): array
    {
        $result = [
            'created' => 0,
            'updated' => 0,
            'skipped' => 0,
            'failed' => 0,
            'errors' => [],
        ];

        if ($selectedCategories->count() > self::MAX_CATEGORIES_PER_UPLOAD) {
            $result['failed'] = $selectedCategories->count();
            $result['errors'][] = 'За один раз можно выбрать не более 100 категорий.';

            return $result;
        }

        foreach ($selectedCategories as $selectedCategory) {
            try {
                $this->syncPath($selectedCategory);
                $action = $this->categoryActionCache[(int) $selectedCategory->getKey()] ?? 'skipped';
                $result[$action]++;
            } catch (InvalidArgumentException|UnasApiException $exception) {
                $result['failed']++;
                $result['errors'][] = "{$selectedCategory->name}: {$exception->getMessage()}";
            }
        }

        return $result;
    }

    private function syncPath(Category $category): void
    {
        $path = [];
        $visited = [];
        $current = $category;

        while ($current) {
            $currentId = (int) $current->getKey();

            if (isset($visited[$currentId])) {
                throw new InvalidArgumentException('В локальном дереве категорий обнаружена циклическая связь.');
            }

            $visited[$currentId] = true;
            $path[] = $current;
            $current = $current->parent;
        }

        $parentUnasId = 0;

        foreach (array_reverse($path) as $localCategory) {
            $localId = (int) $localCategory->getKey();

            if (isset($this->categoryIdCache[$localId])) {
                $parentUnasId = $this->categoryIdCache[$localId];

                continue;
            }

            if ($localCategory->parent_id === null
                && mb_strtolower(trim($localCategory->name), 'UTF-8') === 'categories') {
                $this->categoryIdCache[$localId] = 0;
                $this->categoryActionCache[$localId] = 'skipped';
                $parentUnasId = 0;

                continue;
            }

            if (blank($localCategory->name)) {
                throw new InvalidArgumentException('Не заполнено название категории.');
            }

            $imageUrl = $this->validatedImageUrl($localCategory->image_url);
            $unasId = filter_var($localCategory->unas_id, FILTER_VALIDATE_INT);

            if ($unasId === false || $unasId < 1 || $this->client->categoryParentId($unasId) === null) {
                $unasId = $this->client->findCategory($localCategory->name, $parentUnasId);
            }

            if ($unasId === null || $unasId === false || $unasId < 1) {
                $unasId = $this->client->createCategory(
                    $localCategory->name,
                    $parentUnasId,
                    (bool) $localCategory->active,
                    $imageUrl,
                );
                $action = 'created';
            } else {
                $this->client->updateCategory(
                    $unasId,
                    $localCategory->name,
                    $parentUnasId,
                    (bool) $localCategory->active,
                    $imageUrl,
                );
                $action = 'updated';
            }

            if ((string) $localCategory->unas_id !== (string) $unasId) {
                $localCategory->unas_id = (string) $unasId;
                $localCategory->save();
            }

            $this->categoryIdCache[$localId] = $unasId;
            $this->categoryActionCache[$localId] = $action;
            $parentUnasId = $unasId;
        }
    }

    private function validatedImageUrl(?string $url): ?string
    {
        if (blank($url)) {
            return null;
        }

        $url = self::encodeUrl($url);
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        if (filter_var($url, FILTER_VALIDATE_URL) === false
            || $scheme !== 'https'
            || ! $this->isAllowedImageHost($host, config('services.unas.image_hosts', []))) {
            throw new InvalidArgumentException(
                'URL фото должен быть HTTPS-адресом на одном из разрешённых доменов UNAS_IMAGE_HOSTS.'
            );
        }

        return $url;
    }

    /**
     * В ссылках florapack встречаются венгерские буквы ("akváriumok-002.jpg") — FILTER_VALIDATE_URL их
     * отклоняет, поэтому кодируем не-ASCII символы и пробелы (уже закодированные %XX не трогаем).
     */
    public static function encodeUrl(string $url): string
    {
        return preg_replace_callback(
            '~[^\x21-\x7E]+~',
            fn (array $match): string => rawurlencode($match[0]),
            trim($url),
        );
    }

    private function isAllowedImageHost(string $host, array $allowedHosts): bool
    {
        foreach ($allowedHosts as $allowedHost) {
            $allowedHost = strtolower(trim((string) $allowedHost));

            if ($allowedHost !== '' && ($host === $allowedHost || str_ends_with($host, ".{$allowedHost}"))) {
                return true;
            }
        }

        return false;
    }
}
