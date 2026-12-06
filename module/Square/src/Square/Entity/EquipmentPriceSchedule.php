<?php

namespace Square\Entity;

use DateTimeImmutable;
use InvalidArgumentException;

final class EquipmentPriceSchedule
{
    public static function parse($input): array
    {
        if (!is_string($input)) throw new InvalidArgumentException('Invalid price schedule');
        $schedule = [];
        foreach (preg_split('/\R/', trim($input)) as $line) {
            if (trim($line) === '') continue;
            if (!preg_match('/^\s*(\d{2}\.\d{2}\.\d{4}|\d{4}-\d{2}-\d{2})\s*;\s*(\d{1,7})(?:[,.](\d{1,2}))?\s*$/D', $line, $m)) {
                throw new InvalidArgumentException('Invalid price schedule row');
            }
            $format = strpos($m[1], '.') !== false ? 'd.m.Y' : 'Y-m-d';
            $date = DateTimeImmutable::createFromFormat('!' . $format, $m[1]);
            if (!$date || $date->format($format) !== $m[1] || $date->format('Y') === '0000') {
                throw new InvalidArgumentException('Invalid date');
            }
            $key = $date->format('Y-m-d');
            if (array_key_exists($key, $schedule)) throw new InvalidArgumentException('Duplicate date');
            $schedule[$key] = (int)$m[2] * 100 + (int)str_pad($m[3] ?? '', 2, '0');
        }
        ksort($schedule);
        return $schedule;
    }

    public static function format(array $schedule): string
    {
        ksort($schedule);
        $lines = [];
        foreach ($schedule as $date => $price) {
            $lines[] = (new DateTimeImmutable($date))->format('d.m.Y') . '; ' . number_format($price / 100, 2, ',', '');
        }
        return implode("\n", $lines);
    }
}
