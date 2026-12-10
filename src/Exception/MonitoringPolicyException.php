<?php

declare(strict_types=1);

namespace SickDoggy\MessengerMonitoring\Exception;

/**
 * Błąd konfiguracji polityki monitorowania (konflikt atrybutów #[Expose] i #[Exclude]
 * na jednej klasie wiadomości) — fail-fast, konwencja błędów opt-in pakietu.
 */
final class MonitoringPolicyException extends \DomainException
{
}
