<?php

namespace App\Services;

use App\Jobs\UploadLegacyCategoriesToUnas;
use App\Models\LegacyCategory;
use Illuminate\Support\Collection;

/**
 * Загрузка дерева категорий старого шопа в UNAS (setCategory).
 * Корень «Categories» (depth 0) не отправляется — его дети становятся верхним уровнем UNAS (Parent Id 0).
 */
class LegacyCategoryUploadService
{
    private const BATCH = 50;

    public function __construct(
        private readonly UnasApiClient $client,
        private readonly LegacyLinkRewriter $links,
    ) {}

    /**
     * Повторно отправляет категории, у которых описание после замены ссылок (legacy_links) изменилось.
     *
     * @param  array<int, int>|null  $ids  null — все загруженные
     * @return array{categories: int}
     */
    public function dispatchChangedDescriptions(?array $ids = null): array
    {
        $this->links->flush();
        $changed = [];

        $categories = LegacyCategory::query()
            ->where('depth', '>', 0)
            ->whereNotNull('unas_id')
            ->where(fn ($q) => $q->whereNull('unas_status')->orWhere('unas_status', '!=', LegacyCategory::UNAS_QUEUED))
            ->when($ids !== null, fn ($q) => $q->whereKey($ids))
            ->get(['id', 'short_description', 'description', 'unas_description_hash']);

        foreach ($categories as $category) {
            $hash = $this->descriptionHash($category);
            $sent = $category->unas_description_hash ?? $this->descriptionHash($category, false);

            if ($hash !== $sent) {
                $changed[] = $category->id;
            } elseif ($category->unas_description_hash === null) {
                $category->forceFill(['unas_description_hash' => $hash])->saveQuietly();
            }
        }

        return $changed === [] ? ['categories' => 0] : $this->dispatch($changed);
    }

    /**
     * @return array{Top: ?string, Bottom: ?string}
     */
    public function texts(LegacyCategory $category, bool $rewriteLinks = true): array
    {
        return $rewriteLinks
            ? ['Top' => $this->links->prepare($category->short_description), 'Bottom' => $this->links->prepare($category->description)]
            : ['Top' => $category->short_description, 'Bottom' => $category->description];
    }

    public function descriptionHash(LegacyCategory $category, bool $rewriteLinks = true): string
    {
        return md5((string) json_encode($this->texts($category, $rewriteLinks)));
    }

    /**
     * Ставит категории в очередь вместе с ещё не загруженными родителями.
     *
     * @param  array<int, int>  $ids
     * @return array{categories: int}
     */
    public function dispatch(array $ids): array
    {
        $byId = LegacyCategory::query()->get(['id', 'parent_id', 'depth', 'unas_id'])->keyBy('id');
        $selected = [];

        foreach ($ids as $id) {
            for ($category = $byId[$id] ?? null; $category !== null && $category->depth > 0; $category = $byId[$category->parent_id] ?? null) {
                if ($category->id !== $id && $category->unas_id !== null) {
                    break; // родитель уже в UNAS
                }

                $selected[$category->id] = true;
            }
        }

        if ($selected === []) {
            return ['categories' => 0];
        }

        LegacyCategory::query()->whereKey(array_keys($selected))->update(['unas_status' => LegacyCategory::UNAS_QUEUED, 'unas_error' => null]);
        UploadLegacyCategoriesToUnas::dispatch();

        return ['categories' => count($selected)];
    }

    /**
     * Отправляет все категории в статусе «в очереди», уровень за уровнем.
     * UnasRateLimitException пробрасывается — задача повторится и продолжит с оставшихся.
     */
    public function uploadQueued(): void
    {
        $maxDepth = (int) LegacyCategory::query()->max('depth');

        for ($depth = 1; $depth <= $maxDepth; $depth++) {
            $categories = LegacyCategory::query()
                ->with('parent')
                ->where('depth', $depth)
                ->where('unas_status', LegacyCategory::UNAS_QUEUED)
                ->orderBy('lft')
                ->get();

            foreach ($categories->chunk(self::BATCH) as $chunk) {
                $this->uploadChunk($chunk->values());
            }
        }
    }

    /**
     * @param  Collection<int, LegacyCategory>  $categories
     */
    private function uploadChunk(Collection $categories): void
    {
        $ready = $categories->filter(function (LegacyCategory $category): bool {
            if ($category->depth > 1 && $category->parent?->unas_id === null) {
                $category->forceFill([
                    'unas_status' => LegacyCategory::UNAS_ERROR,
                    'unas_error' => 'A szülő kategória nincs feltöltve a UNAS-ba.',
                ])->saveQuietly();

                return false;
            }

            return true;
        })->values();

        if ($ready->isEmpty()) {
            return;
        }

        $results = $this->client->setCategoriesTree($ready->map(fn (LegacyCategory $category): array => $this->payload($category))->all());

        foreach ($ready as $index => $category) {
            $result = $results[$index];

            $category->forceFill($result['status'] === 'ok'
                ? [
                    'unas_id' => $result['id'] ?? $category->unas_id,
                    'unas_status' => LegacyCategory::UNAS_UPLOADED,
                    'unas_error' => null,
                    'unas_uploaded_at' => now(),
                    'unas_description_hash' => $this->descriptionHash($category),
                ]
                : [
                    'unas_status' => LegacyCategory::UNAS_ERROR,
                    'unas_error' => mb_substr((string) $result['error'], 0, 2000),
                ])->saveQuietly();
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(LegacyCategory $category): array
    {
        $visible = $category->active ? 'yes' : 'no';

        return [
            'Action' => $category->unas_id ? 'modify' : 'add',
            'Id' => $category->unas_id,
            'Name' => $category->name,
            'Parent' => ['Id' => $category->depth > 1 ? (int) $category->parent?->unas_id : 0],
            'SefUrl' => $category->sef_url,
            'Order' => $category->lft,
            'Display' => ['Page' => $visible, 'Menu' => $visible],
            'Texts' => $this->texts($category),
            'Meta' => [
                'Title' => $category->meta_title,
                'Description' => $category->meta_description,
                'Keywords' => $category->meta_keywords,
            ],
            'Image' => $category->image_url ? ['Import' => ['Url' => $category->image_url]] : null,
        ];
    }
}
