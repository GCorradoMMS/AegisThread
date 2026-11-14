<?php

declare(strict_types=1);

namespace AegisThread\Infrastructure\Persistence\Doctrine\Type;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\DateTimeTzImmutableType;

/**
 * Immutable datetime type for PostgreSQL TIMESTAMPTZ columns (the schema
 * authority is the migration set — see VectorType for the same pattern).
 *
 * Registered in config/packages/doctrine.yaml under dbal.types as
 * 'timestamptz_immutable'; the ORM XML mappings reference it for every
 * TIMESTAMPTZ-mapped field.
 *
 * Why this type exists: the parent DateTimeTzImmutableType parses with the
 * platform's strict format string ("Y-m-d H:i:sO"), but PostgreSQL's
 * timestamptz text output carries microseconds and the SHORT UTC offset
 * form — "2026-11-08 19:57:26.412917+00" — which that format string
 * rejects outright (InvalidFormat on every hydration of a row written by
 * now()). PHP's own DateTimeImmutable constructor parses that exact form,
 * so it is tried first; anything it cannot read falls back to the parent's
 * platform-format parsing, keeping the parent's write behavior
 * (convertToDatabaseValue) untouched.
 */
final class TimestamptzImmutableType extends DateTimeTzImmutableType
{
    public const NAME = 'timestamptz_immutable';

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?\DateTimeImmutable
    {
        if (\is_string($value) && '' !== $value) {
            try {
                return new \DateTimeImmutable($value);
            } catch (\Exception) {
                // Not PostgreSQL text output — defer to the parent's
                // platform-format parser (which throws InvalidFormat for
                // genuinely unparseable database values).
            }
        }

        return parent::convertToPHPValue($value, $platform);
    }
}
