<?php

namespace Kanboard\Plugin\Foreman\Model;

use DateTimeImmutable;
use DateTimeZone;
use DateInvalidTimeZoneException;
use Pimple\Container;

class Schedule
{
    public static function tz(Container $c): DateTimeZone
    {
        $timezone = $c['configModel']->get('application_timezone', 'UTC');
        try {
            return new DateTimeZone($timezone ?: 'UTC');
        } catch (DateInvalidTimeZoneException) {
            return new DateTimeZone('UTC');
        }
    }

    public static function firstDue(array $job, int $now, DateTimeZone $tz): int
    {
        $hour = $job['hour'] ?? null;
        if ($hour === null) {
            return $now;
        }

        $localNow = (new DateTimeImmutable('@'.$now))->setTimezone($tz);
        return max($now, $localNow->setTime($hour, 0)->getTimestamp());
    }

    public static function nextDue(array $job, string $status, int $started, int $finished, DateTimeZone $tz): int
    {
        if ($status === 'more') {
            return $finished;
        }
        if ($status === 'failed') {
            return self::after($started, min($job['interval'], 900));
        }

        $hour = $job['hour'] ?? null;
        if ($hour === null) {
            return self::after($started, $job['interval']);
        }

        // From the finish, so a run that crosses its own hour does not run again that day.
        $localNow = (new DateTimeImmutable('@'.$finished))->setTimezone($tz);
        $today = $localNow->setTime($hour, 0)->getTimestamp();
        if ($today > $finished) {
            return $today;
        }

        return $localNow->modify('+1 day')->setTime($hour, 0)->getTimestamp();
    }

    /**
     * Cron ticks once a minute, a second or so late and never by the same amount. Counting from the start and
     * landing on the whole minute keeps a job on its interval: counted from the finish, a 60-second job missed
     * every other tick.
     */
    private static function after(int $started, int $seconds): int
    {
        return intdiv($started + $seconds, 60) * 60;
    }
}
