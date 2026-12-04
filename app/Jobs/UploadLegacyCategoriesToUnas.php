<?php

namespace App\Jobs;

use App\Exceptions\UnasApiException;
use App\Exceptions\UnasRateLimitException;
use App\Models\LegacyCategory;
use App\Services\LegacyCategoryUploadService;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Загружает все категории в статусе «в очереди» (уровень за уровнем). Одна такая задача одновременно. */
class UploadLegacyCategoriesToUnas implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 1800;

    public int $uniqueFor = 3600;

    public function retryUntil(): DateTimeInterface
    {
        return now()->addDays(2);
    }

    public function handle(LegacyCategoryUploadService $service): void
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
        LegacyCategory::query()
            ->where('unas_status', LegacyCategory::UNAS_QUEUED)
            ->update(['unas_status' => LegacyCategory::UNAS_ERROR, 'unas_error' => mb_substr($error, 0, 2000)]);
    }
}
