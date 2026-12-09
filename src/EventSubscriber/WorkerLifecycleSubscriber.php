<?php

declare(strict_types=1);

namespace SickDoggy\MessengerMonitoring\EventSubscriber;

use SickDoggy\MessengerMonitoring\Client\Exception\WorkerNotFoundException;
use SickDoggy\MessengerMonitoring\Client\Model\Worker;
use SickDoggy\MessengerMonitoring\Client\Model\WorkerHeartbeat;
use SickDoggy\MessengerMonitoring\Client\StoreClient;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\Event\WorkerStoppedEvent;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Uid\Uuid;
use Throwable;

/**
 * Monitoring cyklu życia workerów (opt-in przez worker.enabled):
 * start → upsert nagłówka, obrót pętli → heartbeat z throttlem (event tickuje
 * ~100 ms przy idle), czysty stop → heartbeat stopped. Crash nie wysyła niczego —
 * detekcja = staleness po stronie store'a. Błąd POST → warning, nigdy wyjątek
 * (worker nie może umrzeć z powodu monitoringu).
 *
 * Bus, z których worker konsumuje, nie leży w WorkerMetadata — zbiór obserwowanych
 * busów nabywamy z kopert WorkerMessageReceivedEvent (BusNameStamp) i doklejamy do
 * upsertu i heartbeatów, żeby API widziało źródło konsumencji.
 */
final class WorkerLifecycleSubscriber implements EventSubscriberInterface
{
    private const DEFAULT_PID = 0;
    private const DEFAULT_HOSTNAME = 'unknown';

    private ?string $workerId = null;
    private ?\DateTimeImmutable $startedAt = null;
    private ?int $lastHeartbeatAt = null;

    /** @var list<string> */
    private array $transports = [];

    /** @var list<string>|null */
    private ?array $queueNames = null;

    /** @var list<string> */
    private array $busNames = [];

    public function __construct(
        private StoreClient $client,
        private string $application,
        private int $heartbeatInterval = 30,
        private ?string $environment = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            WorkerStartedEvent::class => 'onWorkerStarted',
            WorkerRunningEvent::class => 'onWorkerRunning',
            WorkerStoppedEvent::class => 'onWorkerStopped',
            WorkerMessageReceivedEvent::class => 'onMessageReceived',
        ];
    }

    public function onWorkerStarted(WorkerStartedEvent $event): void
    {
        try {
            $metadata = $event->getWorker()->getMetadata();
            $this->workerId = Uuid::v4()->toRfc4122();
            $this->startedAt = new \DateTimeImmutable();
            $this->transports = array_values($metadata->getTransportNames());
            $queueNames = $metadata->getQueueNames();
            $this->queueNames = $queueNames === null ? null : array_values($queueNames);
            $this->busNames = [];

            $this->upsertWorker();
        } catch (Throwable $exception) {
            $this->logger?->warning('messenger-monitoring: worker upsert failed', ['error' => $exception::class.': '.$exception->getMessage()]);
        }
    }

    public function onMessageReceived(WorkerMessageReceivedEvent $event): void
    {
        $busName = $event->getEnvelope()->last(BusNameStamp::class)?->getBusName();

        if ($busName === null || in_array($busName, $this->busNames, true)) {
            return;
        }

        $this->busNames[] = $busName;
    }

    public function onWorkerRunning(WorkerRunningEvent $event): void
    {
        if ($this->workerId === null) {
            return;
        }

        $now = (int) microtime(true);
        if ($this->lastHeartbeatAt !== null && $now - $this->lastHeartbeatAt < $this->heartbeatInterval) {
            return;
        }
        $this->lastHeartbeatAt = $now;

        try {
            $this->heartbeat(WorkerHeartbeat::running($this->busNames, $event->isWorkerIdle()));
        } catch (Throwable $exception) {
            $this->logger?->warning('messenger-monitoring: worker heartbeat failed', ['error' => $exception::class.': '.$exception->getMessage()]);
        }
    }

    public function onWorkerStopped(WorkerStoppedEvent $event): void
    {
        if ($this->workerId === null) {
            return;
        }

        try {
            $this->heartbeat(WorkerHeartbeat::stopped($this->busNames));
        } catch (Throwable $exception) {
            $this->logger?->warning('messenger-monitoring: worker stop failed', ['error' => $exception::class.': '.$exception->getMessage()]);
        }
    }

    private function heartbeat(WorkerHeartbeat $heartbeat): void
    {
        try {
            $this->client->heartbeatWorker((string) $this->workerId, $heartbeat);
        } catch (WorkerNotFoundException) {
            $this->upsertWorker();
            $this->client->heartbeatWorker((string) $this->workerId, $heartbeat);
        }
    }

    private function upsertWorker(): void
    {
        $this->client->upsertWorker(new Worker(
            workerId: (string) $this->workerId,
            hostname: gethostname() ?: self::DEFAULT_HOSTNAME,
            pid: getmypid() ?: self::DEFAULT_PID,
            transports: $this->transports,
            queueNames: $this->queueNames,
            application: $this->application,
            environment: $this->environment,
            busNames: $this->busNames,
            startedAt: $this->startedAt,
        ));
    }
}
