<?php

namespace App\Tests\Enum;

use App\Enum\TicketPriority;
use PHPUnit\Framework\TestCase;

final class TicketPriorityTest extends TestCase
{
    public function testFilterChoicesFollowDisplayOrder(): void
    {
        $choices = TicketPriority::filterChoices();

        self::assertSame([TicketPriority::High, TicketPriority::Normal, TicketPriority::Low], $choices);
        self::assertSame(
            ['Haute', 'Normale', 'Basse'],
            array_map(static fn (TicketPriority $priority): string => $priority->label(), $choices),
        );
    }
}
