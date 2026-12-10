<?php

declare(strict_types=1);

namespace SickDoggy\MessengerMonitoring\Attribute;

use SickDoggy\MessengerMonitoring\Exception\MonitoringPolicyException;

/**
 * Rozstrzyga, czy wiadomość jest monitorowana: atrybut na konkretnej klasie
 * wygrywa z polityką globalną (expose_all/exclude_all). Polityka pyta tylko
 * strona producenta — konsumpcja działa na obecność MonitoringStamp.
 * Rezultat cache'owany per klasa (atrybuty nie dotykają rodziców ani interfejsów).
 */
final class InclusionResolver
{
    public const POLICY_EXPOSE_ALL = 'expose_all';
    public const POLICY_EXCLUDE_ALL = 'exclude_all';

    /**
     * @var array<class-string, bool>
     */
    private array $cache = [];

    public function __construct(
        private string $policy = self::POLICY_EXPOSE_ALL,
    ) {
    }

    public function isMonitored(object $message): bool
    {
        $cached = $this->cache[$message::class] ?? null;
        if (\is_bool($cached)) {
            return $cached;
        }

        return $this->cache[$message::class] = $this->resolve($message::class);
    }

    private function resolve(string $class): bool
    {
        if (!\class_exists($class)) {
            throw new MonitoringPolicyException(sprintf('Nie znaleziono klasy wiadomości: %s', $class));
        }

        $reflection = new \ReflectionClass($class);
        $expose = \count($reflection->getAttributes(Expose::class)) > 0;
        $exclude = \count($reflection->getAttributes(Exclude::class)) > 0;

        if ($expose && $exclude) {
            throw new MonitoringPolicyException(sprintf(
                'Wiadomość %s ma jednocześnie #[Expose] i #[Exclude] — wybierz jedno (błąd konfiguracji).',
                $class,
            ));
        }

        return match (true) {
            $expose => true,
            $exclude => false,
            default => $this->policy === self::POLICY_EXPOSE_ALL,
        };
    }
}
