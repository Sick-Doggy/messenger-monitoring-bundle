<?php

declare(strict_types=1);

namespace SickDoggy\MessengerMonitoring\Client\Exception;

/**
 * HTTP 404 na POST heartbeatu — nagłówek workera nie istnieje (nowy proces
 * albo zgubiony upsert) — moment na fallback z upsertem przed ponowną próbą.
 */
final class WorkerNotFoundException extends \RuntimeException
{
    public function __construct(string $workerId)
    {
        parent::__construct(sprintf('Nieznany worker: %s (HTTP 404)', $workerId));
    }
}
