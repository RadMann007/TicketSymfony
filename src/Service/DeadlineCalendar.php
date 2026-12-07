<?php

namespace App\Service;

/**
 * Compare des échéances exprimées en date seule, indépendamment du fuseau
 * horaire dans lequel les objets DateTimeImmutable ont été créés.
 *
 * Une échéance lue depuis la base (type DATE) est reconstruite à minuit dans
 * le fuseau par défaut de PHP, alors que l'horloge applicative peut être dans
 * un autre fuseau. Comparer directement les deux objets donnerait une
 * différence faussée (par exemple 0 jour au lieu de 1). On ramène donc chaque
 * date à minuit UTC avant de calculer l'écart.
 */
final class DeadlineCalendar
{
    public static function daysUntil(\DateTimeImmutable $today, \DateTimeImmutable $dueDate): int
    {
        return (int) self::utcMidnight($today)
            ->diff(self::utcMidnight($dueDate))
            ->format('%r%a');
    }

    private static function utcMidnight(\DateTimeImmutable $date): \DateTimeImmutable
    {
        return new \DateTimeImmutable($date->format('Y-m-d'), new \DateTimeZone('UTC'));
    }
}
