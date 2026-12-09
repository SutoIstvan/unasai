<?php

namespace App\Jobs;

use App\Exceptions\UnasApiException;
use App\Exceptions\UnasRateLimitException;
use App\Models\LegacyGallery;
use App\Services\LegacyGalleryUploadService;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Загружает все галереи в статусе «в очереди». Одна такая задача одновременно. */
class UploadLegacyGalleriesToUnas implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 900;

    public int $uniqueFor = 3600;

    public function retryUntil(): DateTimeInterface
    {
        return now()->addDays(2);
    }

    public function handle(LegacyGalleryUploadService $service): void
    {
        try {
            $service->uploadQueued();
        } catch (UnasRateLimitException $exception) {
            $this->release($exception->retryAfter + random_int(5, 60));
        } catch (UnasApiException $exception) {
            $this->markQueued($exception->getMessage());
        }
    }

    public function failed(?Throwable $exception): void
    {
        $this->markQueued((string) $exception?->getMessage());
    }

    private function markQueued(string $error): void
    {
        LegacyGallery::query()
            ->where('unas_status', LegacyGallery::UNAS_QUEUED)
            ->update(['unas_status' => LegacyGallery::UNAS_ERROR, 'unas_error' => mb_substr($error, 0, 2000)]);
    }
}
