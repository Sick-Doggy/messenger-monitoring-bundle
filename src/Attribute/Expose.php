<?php

declare(strict_types=1);

namespace SickDoggy\MessengerMonitoring\Attribute;

use Attribute;

/**
 * Nadpisuje politykę (expose_all/exclude_all): ta wiadomość JEST monitorowana,
 * niezależnie od globalnej polityki.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Expose
{
}
