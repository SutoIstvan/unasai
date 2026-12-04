<?php

namespace App\Jobs;

use App\Exceptions\UnasRateLimitException;
use App\Models\ProductFile;
use App\Services\ProductFileService;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class UploadProductFilesToUnas implements ShouldQueue
{
    use Queueable;

    // retry_after очереди (DB_QUEUE_RETRY_AFTER) должен быть больше этого значения
    public int $timeout = 1500;

    /**
     * @param  array<int, int>  $fileIds
     */
    public function __construct(public array $fileIds) {}

    /** Повторы по лимитам ограничены временем, а не числом попыток. */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addDays(2);
    }

    public function handle(ProductFileService $service): void
    {
        try {
            $service->uploadToUnas($this->fileIds);
        } catch (UnasRateLimitException $exception) {
            $this->release($exception->retryAfter + random_int(5, 60));
        }
    }

    public function failed(?Throwable $exception): void
    {
        ProductFile::whereIn('id', $this->fileIds)
            ->where('upload_status', ProductFile::STATUS_QUEUED)
            ->update([
                'upload_status' => ProductFile::STATUS_ERROR,
                'error' => mb_substr((string) $exception?->getMessage(), 0, 2000),
            ]);
    }
}
