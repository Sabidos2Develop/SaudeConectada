<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Http;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

final class UtcDateRange
{
    public static function parse(string $value): ?DateTimeImmutable
    {
        if (preg_match(
            '/\A(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.(\d{1,6}))?(Z|[+-]\d{2}:\d{2})\z/',
            $value,
            $matches
        ) !== 1) {
            return null;
        }
        $year = (int) $matches[1];
        $month = (int) $matches[2];
        $day = (int) $matches[3];
        $hour = (int) $matches[4];
        $minute = (int) $matches[5];
        $second = (int) $matches[6];
        if (!checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
            return null;
        }

        $offset = $matches[8];
        if ($offset !== 'Z') {
            $offsetHour = (int) substr($offset, 1, 2);
            $offsetMinute = (int) substr($offset, 4, 2);
            if ($offsetHour > 14 || $offsetMinute > 59 || ($offsetHour === 14 && $offsetMinute !== 0)) {
                return null;
            }
        } else {
            $offset = '+00:00';
        }

        $fraction = str_pad($matches[7] ?? '', 6, '0');
        $normalised = sprintf(
            '%04d-%02d-%02dT%02d:%02d:%02d.%s%s',
            $year, $month, $day, $hour, $minute, $second, $fraction, $offset
        );
        $date = DateTimeImmutable::createFromFormat(
            '!Y-m-d\TH:i:s.uP',
            $normalised,
            new DateTimeZone('UTC')
        );
        $errors = DateTimeImmutable::getLastErrors();
        if ($date === false || (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }
        $utcYear = (int) $date->setTimezone(new DateTimeZone('UTC'))->format('Y');
        return $utcYear >= 1000 && $utcYear <= 9999 ? $date : null;
    }

    public static function sql(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    public static function iso(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }

    public static function nowUtc(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public static function isWithinNinetyDays(DateTimeImmutable $from, DateTimeImmutable $to): bool
    {
        $microseconds = (((int) $to->format('U') - (int) $from->format('U')) * 1000000)
            + ((int) $to->format('u') - (int) $from->format('u'));
        return $microseconds <= 90 * 24 * 60 * 60 * 1000000;
    }
}
