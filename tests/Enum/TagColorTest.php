<?php

namespace App\Tests\Enum;

use App\Enum\TagColor;
use PHPUnit\Framework\TestCase;

final class TagColorTest extends TestCase
{
    /**
     * Chaque couleur doit produire un badge réellement coloré et distinct :
     * réutiliser une variante du thème rendait le rouge gris.
     */
    public function testEachColourHasItsOwnBadgeClasses(): void
    {
        $classes = array_map(
            static fn (TagColor $color): string => $color->badgeClass(),
            TagColor::cases(),
        );

        self::assertCount(count(TagColor::cases()), array_unique($classes));

        foreach (TagColor::cases() as $color) {
            self::assertStringContainsString('bg-' . $color->value . '-', $color->badgeClass(), $color->label());
            self::assertStringContainsString('text-' . $color->value . '-', $color->badgeClass(), $color->label());
        }
    }

    public function testEachColourHasItsOwnBarClass(): void
    {
        $classes = array_map(
            static fn (TagColor $color): string => $color->barClass(),
            TagColor::cases(),
        );

        self::assertCount(count(TagColor::cases()), array_unique($classes));

        foreach (TagColor::cases() as $color) {
            self::assertStringContainsString('bg-' . $color->value . '-', $color->barClass(), $color->label());
        }
    }
}
