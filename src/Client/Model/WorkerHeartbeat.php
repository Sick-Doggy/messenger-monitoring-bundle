<?php

declare(strict_types=1);

namespace SickDoggy\MessengerMonitoring\Client\Model;

/**
 * Znak życia workera — ciało POST /api/workers/{workerId}/heartbeats.
 * phase: 'running' (obrót pętli) albo 'stopped' (czysty stop — SIGTERM/messenger:stop);
 * brak heartbeatów przy stopped=null to sygnał crasha po stronie store'a (staleness).
 * Tożsamość procesu (application/environment/transports/queueNames) jest tylko
 * w nagłówku (POST /api/workers) — jest stała przez życie procesu, heartbeat
 * niesie wyłącznie to, co dynamiczne (busNames rośnie w miarę konsumpcji).
 */
final readonly class WorkerHeartbeat
{
    private const PHASE_RUNNING = 'running';
    private const PHASE_STOPPED = 'stopped';

    /**
     * @param list<string> $busNames
     */
    public function __construct(
        public string $phase,
        array $busNames = [],
        public \DateTimeImmutable $occurredAt = new \DateTimeImmutable(),
        public bool $isIdle = true,
        public ?\DateTimeImmutable $stoppedAt = null,
    ) {
        if (!\in_array($this->phase, [self::PHASE_RUNNING, self::PHASE_STOPPED], true)) {
            throw new \InvalidArgumentException('Nieznana faza workera: '.$this->phase);
        }

        $this->busNames = $busNames;
    }

    /** @var list<string> */
    public array $busNames;

    /**
     * @param list<string> $busNames
     */
    public static function running(array $busNames, bool $isIdle): self
    {
        return new self(phase: self::PHASE_RUNNING, busNames: $busNames, isIdle: $isIdle);
    }

    /**
     * @param list<string> $busNames
     */
    public static function stopped(array $busNames): self
    {
        // jeden timestamp: occurredAt i stoppedAt = moment czystego stopu
        $now = new \DateTimeImmutable();

        return new self(phase: self::PHASE_STOPPED, busNames: $busNames, occurredAt: $now, stoppedAt: $now);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'phase' => $this->phase,
            'busNames' => $this->busNames,
            'occurredAt' => $this->occurredAt->format(DATE_RFC3339_EXTENDED),
            'isIdle' => $this->isIdle,
            'stoppedAt' => $this->stoppedAt?->format(DATE_RFC3339_EXTENDED),
        ];
    }
}
