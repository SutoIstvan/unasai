<?php

namespace App\Services;

use App\Exceptions\UnasRateLimitException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Скользящее окно в 1 час по каждому эндпоинту UNAS + общий лимит на IP.
 * Превышение лимитов UNAS = бан IP минимум на час, поэтому проверяем ДО отправки запроса.
 * Состояние в кэше, поэтому лимит общий для всех воркеров очереди и веб-запросов.
 */
class UnasRateLimiter
{
    private const WINDOW = 3600;

    private const BAN_KEY = 'unas-banned-until';

    /** Запас после окончания бана, чтобы не попасть в границу по часам сервера UNAS. */
    private const BAN_MARGIN = 300;

    /**
     * Резервирует вызов или бросает UnasRateLimitException (без записи вызова).
     */
    public function attempt(string $endpoint, bool $multi = false): void
    {
        $banSeconds = $this->banRemaining();

        if ($banSeconds !== null) {
            throw new UnasRateLimitException('ban', $banSeconds);
        }

        $limits = (array) config('services.unas.rate_limits', []);
        $bucket = $multi && isset($limits["{$endpoint}:multi"]) ? "{$endpoint}:multi" : $endpoint;
        $buckets = array_filter([
            'global' => $limits['global'] ?? null,
            $bucket => $limits[$bucket] ?? null,
        ], fn ($limit): bool => $limit !== null);

        if ($buckets === []) {
            return;
        }

        Cache::lock('unas-rate-limiter', 10)->block(10, function () use ($buckets): void {
            $now = microtime(true);
            $history = [];

            foreach ($buckets as $name => $limit) {
                $history[$name] = array_values(array_filter(
                    (array) Cache::get($this->key($name), []),
                    fn (float $time): bool => $time > $now - self::WINDOW,
                ));

                if (count($history[$name]) >= (int) $limit) {
                    $retryAfter = $history[$name] === []
                        ? self::WINDOW // лимит 0 — эндпоинт отключён
                        : (int) ceil(min($history[$name]) + self::WINDOW - $now) + 1;

                    throw new UnasRateLimitException($name, max(1, $retryAfter));
                }
            }

            foreach ($history as $name => $times) {
                $times[] = $now;
                Cache::put($this->key($name), $times, self::WINDOW + 60);
            }
        });
    }

    /**
     * Сколько вызовов осталось в текущем окне (для подсказок в интерфейсе).
     */
    public function remaining(string $bucket): ?int
    {
        $limit = config("services.unas.rate_limits.{$bucket}");

        if ($limit === null) {
            return null;
        }

        $now = microtime(true);
        $used = count(array_filter(
            (array) Cache::get($this->key($bucket), []),
            fn (float $time): bool => $time > $now - self::WINDOW,
        ));

        return max(0, (int) $limit - $used);
    }

    public function reset(): void
    {
        foreach (array_keys((array) config('services.unas.rate_limits', [])) as $bucket) {
            Cache::forget($this->key($bucket));
        }

        Cache::forget(self::BAN_KEY);
    }

    /**
     * Распознаёт ответ UNAS о бане и запоминает его. Возвращает, сколько секунд ждать, или null.
     */
    public function registerBanFromResponse(string $body): ?int
    {
        if (! preg_match('~banned\s+till\s+(\d{2})\.(\d{2})\.(\d{4})\s+(\d{1,2}:\d{2}:\d{2})~i', $body, $match)) {
            return null;
        }

        // Текст UNAS называет эндпоинт, за который бан («Too much getProduct query, IP is banned till …»)
        Log::warning('UNAS ban response: '.mb_substr(trim(strip_tags($body)), 0, 300));

        // UNAS пишет время в формате MM.DD.YYYY по венгерскому времени
        try {
            $until = CarbonImmutable::createFromFormat(
                'm.d.Y H:i:s',
                "{$match[1]}.{$match[2]}.{$match[3]} {$match[4]}",
                (string) config('services.unas.timezone', 'Europe/Budapest'),
            );
        } catch (Throwable) {
            $until = null;
        }

        // Если дату не разобрать или она в прошлом — ждём час, как минимум по документации
        $timestamp = $until && $until->getTimestamp() > now()->getTimestamp() ? $until->getTimestamp() : now()->getTimestamp() + self::WINDOW;

        return $this->registerBan($timestamp);
    }

    /**
     * Блокирует все вызовы UNAS до $untilTimestamp (+ запас). Возвращает секунды ожидания.
     */
    public function registerBan(int $untilTimestamp): int
    {
        $untilTimestamp += self::BAN_MARGIN;
        $current = (int) Cache::get(self::BAN_KEY, 0);
        $untilTimestamp = max($current, $untilTimestamp);

        Cache::put(self::BAN_KEY, $untilTimestamp, max(60, $untilTimestamp - now()->getTimestamp() + 60));
        Log::warning('UNAS API banned this IP; all UNAS calls paused until '.date('Y-m-d H:i:s T', $untilTimestamp));

        return max(1, $untilTimestamp - now()->getTimestamp());
    }

    /** Секунд до окончания бана или null, если бана нет. */
    public function banRemaining(): ?int
    {
        $until = (int) Cache::get(self::BAN_KEY, 0);

        return $until > now()->getTimestamp() ? $until - now()->getTimestamp() : null;
    }

    private function key(string $bucket): string
    {
        return 'unas-rate:'.$bucket;
    }
}
