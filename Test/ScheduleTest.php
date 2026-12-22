<?php

namespace Kanboard\Plugin\Foreman\Test;

use DateTimeImmutable;
use DateTimeZone;
use Kanboard\Plugin\Foreman\Model\Schedule;
use PHPUnit\Framework\TestCase;

class ScheduleTest extends TestCase
{
    /** @dataProvider nextDueCases */
    public function testNextDue(array $job, string $status, string $finished, int|string $expected): void
    {
        $tz = new DateTimeZone('America/New_York');
        $now = (new DateTimeImmutable($finished, $tz))->getTimestamp();
        $due = Schedule::nextDue($job, $status, $now, $now, $tz);

        if (is_int($expected)) {
            $this->assertSame($now + $expected, $due);
        } else {
            $localDue = (new DateTimeImmutable('@'.$due))->setTimezone($tz);
            $this->assertSame($expected, $localDue->format('Y-m-d H:i'));
        }
    }

    public static function nextDueCases(): array
    {
        $daily = ['interval' => 86400, 'hour' => 8];
        $finished = '2026-11-23 09:00';

        return [
            'more' => [$daily, 'more', $finished, 0],
            'failed retry cap' => [['interval' => 3600], 'failed', $finished, 900],
            'failed short interval' => [['interval' => 300], 'failed', $finished, 300],
            'done without hour' => [['interval' => 300], 'done', $finished, 300],
            'done after scheduled hour' => [$daily, 'done', $finished, '2026-11-24 08:00'],
            'done at scheduled hour' => [$daily, 'done', '2026-11-23 08:00', '2026-11-24 08:00'],
            'done before scheduled hour' => [$daily, 'done', '2026-11-23 07:00', '2026-11-23 08:00'],
            'done before spring forward' => [$daily, 'done', '2026-03-07 09:00', '2026-03-08 08:00'],
            'done after spring forward' => [$daily, 'done', '2026-03-08 09:00', '2026-03-09 08:00'],
        ];
    }

    /** @dataProvider longRunCases */
    public function testARunThatTakesTimeKeepsItsPlace(array $job, string $status, string $started, string $finished, string $expected): void
    {
        $tz = new DateTimeZone('America/New_York');
        $at = static fn (string $time): int => (new DateTimeImmutable('2026-11-23 '.$time, $tz))->getTimestamp();
        $due = Schedule::nextDue($job, $status, $at($started), $at($finished), $tz);

        $this->assertSame($expected, (new DateTimeImmutable('@'.$due))->setTimezone($tz)->format('Y-m-d H:i:s'));
    }

    public static function longRunCases(): array
    {
        $minute = ['interval' => 60];

        return [
            'a minute job lands on the next minute' => [$minute, 'done', '09:00:02', '09:00:11', '2026-11-23 09:01:00'],
            'a job started late does not push the next' => [$minute, 'done', '09:00:48', '09:00:50', '2026-11-23 09:01:00'],
            'a failed minute job tries the next minute' => [$minute, 'failed', '09:00:02', '09:00:11', '2026-11-23 09:01:00'],
            'a longer interval counts from the start' => [['interval' => 300], 'done', '09:00:02', '09:01:30', '2026-11-23 09:05:00'],
            'more carries on at once' => [$minute, 'more', '09:00:02', '09:00:50', '2026-11-23 09:00:50'],
            'a daily run that crosses its hour waits a day' => [['interval' => 86400, 'hour' => 8], 'done', '07:59:55', '08:00:05', '2026-11-24 08:00:00'],
        ];
    }

    public function testFirstDueWaitsUntilTheScheduledHour(): void
    {
        $tz = new DateTimeZone('America/New_York');
        $early = (new DateTimeImmutable('2026-11-23 06:00', $tz))->getTimestamp();
        $target = (new DateTimeImmutable('2026-11-23 08:00', $tz))->getTimestamp();
        $late = (new DateTimeImmutable('2026-11-23 10:00', $tz))->getTimestamp();
        $job = ['interval' => 86400, 'hour' => 8];

        $this->assertSame($target, Schedule::firstDue($job, $early, $tz));
        $this->assertSame($late, Schedule::firstDue($job, $late, $tz));
        $this->assertSame($early, Schedule::firstDue(['interval' => 300], $early, $tz));
        $this->assertSame($early, Schedule::firstDue(['interval' => 300, 'hour' => null], $early, $tz));
    }
}
