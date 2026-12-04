<?php

namespace App\Exceptions;

/**
 * Локальный лимитер не пустил запрос, чтобы UNAS не заблокировал IP.
 * Запрос НЕ был отправлен — его можно безопасно повторить через $retryAfter секунд.
 */
class UnasRateLimitException extends UnasApiException
{
    public function __construct(public readonly string $bucket, public readonly int $retryAfter)
    {
        parent::__construct("Лимит UNAS API ({$bucket}) исчерпан, повтор через {$retryAfter} с.");
    }
}
