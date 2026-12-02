<?php

namespace App\Service;

use App\Entity\User;
use App\Enum\TagColor;
use App\Enum\TicketPriority;
use App\Repository\TicketRepository;
use DateTimeImmutable;
use Symfony\Component\Clock\ClockInterface;

/**
 * Calcule les indicateurs du tableau de bord à partir des tickets visibles.
 */
final readonly class DashboardAnalytics
{
    private const WEEK_COUNT = 8;

    public function __construct(
        private TicketRepository $tickets,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array{
     *     averageResolutionDays: ?float,
     *     resolvedCount: int,
     *     onTimeRate: ?int,
     *     onTimeCount: int,
     *     dueDateCount: int,
     *     maxWeekly: int,
     *     weeks: list<array{start: DateTimeImmutable, created: int, resolved: int}>,
     *     openTotal: int,
     *     openByPriority: list<array{priority: TicketPriority, count: int, share: int}>,
     *     openByTag: list<array{id: int, name: string, color: TagColor, count: int, share: int}>
     * }
     */
    public function summarize(User $user, bool $seeAll): array
    {
        $today = $this->clock->now()->setTime(0, 0);
        $weeks = $this->emptyWeeks($today);
        $weekList = array_values($weeks);

        // Une seule requête agrégée : on ne hydrate plus tous les tickets
        // visibles (potentiellement toute la base pour un administrateur).
        $aggregates = $this->tickets->aggregateAnalytics(
            $user,
            $seeAll,
            array_map(static fn (array $week): DateTimeImmutable => $week['start'], $weekList),
        );

        foreach ($weekList as $index => $week) {
            $key = $week['start']->format('Y-m-d');
            $weeks[$key]['created'] = $aggregates['createdPerWeek'][$index];
            $weeks[$key]['resolved'] = $aggregates['resolvedPerWeek'][$index];
        }

        $maxWeekly = 1;
        foreach ($weeks as $week) {
            $maxWeekly = max($maxWeekly, $week['created'], $week['resolved']);
        }

        $openTotal = $aggregates['openTotal'];
        $openByPriority = [];
        foreach (TicketPriority::cases() as $priority) {
            $count = $aggregates['openByPriority'][$priority->value] ?? 0;
            $openByPriority[] = [
                'priority' => $priority,
                'count' => $count,
                'share' => $openTotal > 0 ? (int) round($count / $openTotal * 100) : 0,
            ];
        }

        $resolvedCount = $aggregates['resolvedCount'];
        $dueDateCount = $aggregates['dueDateCount'];
        $onTimeCount = $aggregates['onTimeCount'];

        $openByTag = [];
        foreach ($this->tickets->countOpenTicketsByTag($user, $seeAll) as $row) {
            $openByTag[] = [
                'id' => $row['id'],
                'name' => $row['name'],
                'color' => TagColor::tryFrom($row['color']) ?? TagColor::Slate,
                'count' => $row['count'],
                'share' => $openTotal > 0 ? (int) round($row['count'] / $openTotal * 100) : 0,
            ];
        }

        return [
            'averageResolutionDays' => $resolvedCount > 0
                ? round($aggregates['resolutionSeconds'] / 86400 / $resolvedCount, 1)
                : null,
            'resolvedCount' => $resolvedCount,
            'onTimeRate' => $dueDateCount > 0 ? (int) round($onTimeCount / $dueDateCount * 100) : null,
            'onTimeCount' => $onTimeCount,
            'dueDateCount' => $dueDateCount,
            'maxWeekly' => $maxWeekly,
            'weeks' => array_values($weeks),
            'openTotal' => $openTotal,
            'openByPriority' => $openByPriority,
            'openByTag' => $openByTag,
        ];
    }

    /**
     * @return array<string, array{start: DateTimeImmutable, created: int, resolved: int}>
     */
    private function emptyWeeks(DateTimeImmutable $today): array
    {
        $currentWeek = $this->weekStart($today);
        $weeks = [];

        for ($offset = self::WEEK_COUNT - 1; $offset >= 0; --$offset) {
            $start = $currentWeek->modify(sprintf('-%d weeks', $offset));
            $weeks[$start->format('Y-m-d')] = [
                'start' => $start,
                'created' => 0,
                'resolved' => 0,
            ];
        }

        return $weeks;
    }

    private function weekStart(DateTimeImmutable $date): DateTimeImmutable
    {
        return $date->setTime(0, 0)->modify('monday this week');
    }
}
