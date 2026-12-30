<?php

namespace App\Tests\Enum;

use App\Enum\TicketStatus;
use PHPUnit\Framework\TestCase;

final class TicketStatusTest extends TestCase
{
    public function testFilterLabelsArePluralWhileLabelsStaySingular(): void
    {
        $statuses = TicketStatus::cases();

        self::assertSame(
            ['Ouvert', 'En cours', 'Terminé'],
            array_map(static fn (TicketStatus $status): string => $status->label(), $statuses),
        );
        self::assertSame(
            ['Ouverts', 'En cours', 'Terminés'],
            array_map(static fn (TicketStatus $status): string => $status->filterLabel(), $statuses),
        );
    }
}
