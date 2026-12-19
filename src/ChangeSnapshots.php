<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\PlatformAuditDatabase;

use InvalidArgumentException;
use JsonException;
use VnrLabs\Beehive\PlatformContracts\FieldChange;
use VnrLabs\Beehive\PlatformContracts\FieldChangeCollection;
use VnrLabs\Beehive\PlatformContracts\FieldValue;

/** @internal */
final class ChangeSnapshots
{
    public static function encode(?FieldChangeCollection $changes): ?string
    {
        return $changes === null ? null : json_encode($changes, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    public static function decode(?string $json): ?FieldChangeCollection
    {
        if ($json === null) {
            return null;
        }

        try {
            $items = json_decode($json, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $failure) {
            throw new InvalidArgumentException('platform-audit-database::audit.invalid_changes', previous: $failure);
        }
        if (! str_starts_with(ltrim($json), '[') || ! is_array($items) || ! array_is_list($items)) {
            throw new InvalidArgumentException('platform-audit-database::audit.invalid_changes');
        }

        $changes = [];
        foreach ($items as $item) {
            if (! is_array($item) || count($item) !== 4 || ! is_string($item['field'] ?? null)
                || ! is_bool($item['masked'] ?? null)) {
                throw new InvalidArgumentException('platform-audit-database::audit.invalid_changes');
            }
            $changes[] = new FieldChange(
                $item['field'],
                self::value($item['before'] ?? null),
                self::value($item['after'] ?? null),
                $item['masked'],
            );
        }

        return new FieldChangeCollection($changes);
    }

    private static function value(mixed $side): FieldValue
    {
        if (is_array($side) && ($side['present'] ?? null) === true && count($side) === 2 && array_key_exists('value', $side)) {
            return FieldValue::present($side['value']);
        }
        if ($side === ['present' => false]) {
            return FieldValue::absent();
        }

        throw new InvalidArgumentException('platform-audit-database::audit.invalid_changes');
    }
}
