<?php

namespace App\Enum;

/**
 * Couleur d'une étiquette, stockée en base sous forme courte.
 *
 * Chaque couleur fournit ses propres classes de badge plutôt qu'une variante
 * du design system : la variante `destructive` du thème est très sombre et ne
 * se lit pas comme du rouge, ce qui rendait les étiquettes rouges grises.
 */
enum TagColor: string
{
    case Slate = 'slate';
    case Red = 'red';
    case Amber = 'amber';
    case Green = 'green';

    public function label(): string
    {
        return match ($this) {
            self::Slate => 'Gris',
            self::Red => 'Rouge',
            self::Amber => 'Orange',
            self::Green => 'Vert',
        };
    }

    /**
     * Classes Tailwind du badge, appliquées par-dessus la variante `secondary`.
     *
     * Elles sont écrites en clair (et non composées dynamiquement) pour que le
     * compilateur Tailwind les détecte dans les templates.
     */
    public function badgeClass(): string
    {
        return match ($this) {
            self::Slate => 'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-200',
            self::Red => 'bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-300',
            self::Amber => 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300',
            self::Green => 'bg-green-100 text-green-700 dark:bg-green-900/40 dark:text-green-300',
        };
    }

    /**
     * Couleur pleine, utilisée pour les barres de répartition du tableau de bord.
     */
    public function barClass(): string
    {
        return match ($this) {
            self::Slate => 'bg-slate-400',
            self::Red => 'bg-red-500',
            self::Amber => 'bg-amber-500',
            self::Green => 'bg-green-500',
        };
    }
}
