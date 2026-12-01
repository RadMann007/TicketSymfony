<?php

namespace App\Enum;

/**
 * Couleur d'une étiquette, stockée en base sous forme courte.
 *
 * Les variantes de badge associées viennent du composant Badge du design
 * system : on reste dans la palette existante plutôt que de composer des
 * classes Tailwind dynamiques, que le compilateur ne saurait pas générer.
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
     * Variante de badge shadcn associée à la couleur.
     */
    public function badgeVariant(): string
    {
        return match ($this) {
            self::Slate => 'secondary',
            self::Red => 'destructive',
            self::Amber => 'warning',
            self::Green => 'success',
        };
    }
}
