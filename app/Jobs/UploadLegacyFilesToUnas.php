<?php

namespace App\Jobs;

use App\Exceptions\UnasRateLimitException;
use App\Models\LegacyLink;
use App\Services\LegacyFileUploadService;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Загружает пачку файлов старого сайта (одна папка) в хранилище UNAS. */
class UploadLegacyFilesToUnas implements ShouldQueue
{
    use Queueable;

    public int $timeout = 900;

    /**
     * @param  array<int, int>  $linkIds
     */
    public function __construct(public array $linkIds) {}

    public function retryUntil(): DateTimeInterface
    {
        return now()->addDays(2);
    }

    public function handle(LegacyFileUploadService $service): void
    {
        $links = LegacyLink::query()
            ->whereKey($this->linkIds)
            ->where('file_status', LegacyLink::FILE_QUEUED)
            ->whereNotNull('file_storage_path')
            ->orderBy('id')
            ->get();

        if ($links->isEmpty()) {
            return;
        }

        try {
            $service->upload($links);
        } catch (UnasRateLimitException $exception) {
            $this->release($exception->retryAfter + random_int(5, 60));
        }
    }

    public function failed(?Throwable $exception): void
    {
        LegacyLink::query()
            ->whereKey($this->linkIds)
            ->where('file_status', LegacyLink::FILE_QUEUED)
            ->update(['file_status' => LegacyLink::FILE_ERROR, 'file_error' => mb_substr((string) $exception?->getMessage(), 0, 2000)]);
    }
}
