<?php

declare(strict_types=1);

namespace SickDoggy\MessengerMonitoring\Client\Model;

use DateTimeImmutable;

/**
 * Nagłówek workera — ciało POST /api/workers (upsert po workerId).
 * Szkic kontraktu Worker (demo), docelowy zasób store'a — ARCHITECTURE.md.
 */
final readonly class Worker
{
    /**
     * @param list<string> $transports
     * @param list<string>|null $queueNames
     * @param list<string> $busNames busy obserwowane przez worker proces (rośnie w miarę konsumpcji)
     */
    public function __construct(
        public string $workerId,
        public string $hostname,
        public int $pid,
        public array $transports,
        public ?array $queueNames = null,
        public string $application = '',
        public ?string $environment = null,
        public array $busNames = [],
        public ?DateTimeImmutable $startedAt = null,
        public ?DateTimeImmutable $stoppedAt = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'workerId' => $this->workerId,
            'hostname' => $this->hostname,
            'pid' => $this->pid,
            'transports' => $this->transports,
            'queueNames' => $this->queueNames,
            'application' => $this->application,
            'environment' => $this->environment,
            'busNames' => $this->busNames,
            'startedAt' => $this->startedAt?->format(DATE_RFC3339_EXTENDED),
            'stoppedAt' => $this->stoppedAt?->format(DATE_RFC3339_EXTENDED),
        ];
    }
}
