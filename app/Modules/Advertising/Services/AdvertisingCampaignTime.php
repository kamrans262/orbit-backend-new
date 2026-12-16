<?php

namespace App\Modules\Advertising\Services;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class AdvertisingCampaignTime
{
    public static function zones(): array
    {
        // Include browser-reported IANA aliases (e.g. Asia/Calcutta).
        // Exclude legacy abbreviations and non-zone metadata exposed by some PHP builds.
        return array_values(array_filter(DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC),
            static fn(string $zone): bool => $zone === 'UTC' || str_contains($zone, '/')));
    }

    public static function toUtc(string $value, string $timezone): string
    {
        if (!in_array($timezone, self::zones(), true)) {
            throw new InvalidArgumentException('Select a valid timezone.');
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2})?$/D', $value)) {
            throw new InvalidArgumentException('Enter a valid date and time.');
        }
        $wall = str_replace('T', ' ', $value);
        if (strlen($wall) === 16) $wall .= ':00';
        $utc = new DateTimeZone('UTC');
        $zone = new DateTimeZone($timezone);
        $naive = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $wall, $utc);
        if (!$naive || $naive->format('Y-m-d H:i:s') !== $wall || (int)$naive->format('Y') < 1000) {
            throw new InvalidArgumentException('Enter a valid calendar date and time.');
        }

        // Find all UTC instants that map to this wall time. Do not silently
        // normalize a DST gap or guess which occurrence of a repeated hour.
        $stamp = $naive->getTimestamp();
        $transitions = $zone->getTransitions($stamp - 172800, $stamp + 172800);
        $offsets = $transitions === false
            ? [$zone->getOffset($naive)]
            : array_unique(array_column($transitions, 'offset'));
        $matches = [];
        foreach ($offsets as $offset) {
            $candidate = $naive->setTimestamp($stamp - $offset);
            if ($candidate->setTimezone($zone)->format('Y-m-d H:i:s') === $wall) {
                $matches[] = $candidate;
            }
        }
        if (count($matches) !== 1) {
            throw new InvalidArgumentException(count($matches) === 0
                ? 'This local time does not exist because of a clock change. Choose another time.'
                : 'This local time occurs twice because of a clock change. Choose another time or use UTC.');
        }
        $year = (int)$matches[0]->format('Y');
        if ($year < 1000 || $year > 9999) {
            throw new InvalidArgumentException('The converted date is outside the supported range.');
        }
        return $matches[0]->format('Y-m-d H:i:s');
    }

    public static function display(string $utc, string $timezone, string $format = 'Y-m-d H:i:s T (P)'): string
    {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone($timezone))->format($format);
    }
}
