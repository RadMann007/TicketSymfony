<?php

namespace App\Tests\Service;

use App\Service\DeadlineCalendar;
use PHPUnit\Framework\TestCase;

final class DeadlineCalendarTest extends TestCase
{
    public function testCountsOneDayBetweenUtcTodayAndParisTomorrow(): void
    {
        $today = new \DateTimeImmutable('2026-11-25 00:00:00', new \DateTimeZone('UTC'));
        $dueDate = new \DateTimeImmutable('2026-11-26 00:00:00', new \DateTimeZone('Europe/Paris'));

        self::assertSame(1, DeadlineCalendar::daysUntil($today, $dueDate));
    }

    public function testCountsOneDayBetweenParisTodayAndUtcTomorrow(): void
    {
        $today = new \DateTimeImmutable('2026-11-25 00:00:00', new \DateTimeZone('Europe/Paris'));
        $dueDate = new \DateTimeImmutable('2026-11-26 00:00:00', new \DateTimeZone('UTC'));

        self::assertSame(1, DeadlineCalendar::daysUntil($today, $dueDate));
    }

    public function testSameCalendarDayIsZeroWhateverTheTimezone(): void
    {
        $today = new \DateTimeImmutable('2026-11-25 00:00:00', new \DateTimeZone('UTC'));
        $dueDate = new \DateTimeImmutable('2026-11-25 23:59:59', new \DateTimeZone('Europe/Paris'));

        self::assertSame(0, DeadlineCalendar::daysUntil($today, $dueDate));
    }

    public function testCountsWholeDaysAcrossDaylightSavingTime(): void
    {
        // Passage à l'heure d'été en Europe le 29 mars 2026.
        $today = new \DateTimeImmutable('2026-04-05 00:00:00', new \DateTimeZone('Europe/Paris'));
        $dueDate = new \DateTimeImmutable('2026-03-29 00:00:00', new \DateTimeZone('Europe/Paris'));

        self::assertSame(-7, DeadlineCalendar::daysUntil($today, $dueDate));
    }
}
