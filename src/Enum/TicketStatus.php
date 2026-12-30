<?php

namespace App\Enum;

/**
 * Statut d'un ticket, stocké en base sous forme de chaîne courte.
 *
 * Le cycle de vie suit l'ordre ouvert → en cours → terminé → ouvert.
 */
enum TicketStatus: string
{
    case Open = 'open';
    case InProgress = 'in_progress';
    case Done = 'done';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Ouvert',
            self::InProgress => 'En cours',
            self::Done => 'Terminé',
        };
    }

    /**
     * Libellé du filtre de recherche, au pluriel à côté de « Tous ».
     * Distinct de label() qui sert aux badges, à l'historique et au dashboard.
     */
    public function filterLabel(): string
    {
        return match ($this) {
            self::Open => 'Ouverts',
            self::InProgress => 'En cours',
            self::Done => 'Terminés',
        };
    }

    /**
     * Variante de badge shadcn associée au statut.
     */
    public function badgeVariant(): string
    {
        return match ($this) {
            self::Open => 'outline',
            self::InProgress => 'warning',
            self::Done => 'success',
        };
    }

    /**
     * Poids utilisé pour trier les statuts du moins avancé au plus avancé.
     */
    public function weight(): int
    {
        return match ($this) {
            self::Open => 1,
            self::InProgress => 2,
            self::Done => 3,
        };
    }

    /**
     * Statut suivant dans le cycle de vie.
     */
    public function next(): self
    {
        return match ($this) {
            self::Open => self::InProgress,
            self::InProgress => self::Done,
            self::Done => self::Open,
        };
    }
}
