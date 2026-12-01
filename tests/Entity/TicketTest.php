<?php

namespace App\Tests\Entity;

use App\Entity\Ticket;
use App\Enum\TicketStatus;
use PHPUnit\Framework\TestCase;

final class TicketTest extends TestCase
{
    public function testCompletingTicketSetsCompletedAtOnceAndClearsItWhenReopened(): void
    {
        $ticket = new Ticket();

        $ticket->setStatus(TicketStatus::Done);
        $completedAt = $ticket->getCompletedAt();

        self::assertNotNull($completedAt);

        // Repasser par « terminé » ne change pas la date de clôture.
        $ticket->setStatus(TicketStatus::Done);
        self::assertSame($completedAt, $ticket->getCompletedAt());

        $ticket->setStatus(TicketStatus::Open);
        self::assertNull($ticket->getCompletedAt());
    }

    public function testTicketStartsOpenAndCyclesThroughStatuses(): void
    {
        $ticket = new Ticket();

        self::assertSame(TicketStatus::Open, $ticket->getStatus());
        self::assertFalse($ticket->isDone());

        $ticket->setStatus(TicketStatus::InProgress);
        self::assertSame(TicketStatus::InProgress, $ticket->getStatus());
        self::assertFalse($ticket->isDone());
        self::assertNull($ticket->getCompletedAt());

        $ticket->setStatus(TicketStatus::Done);
        self::assertTrue($ticket->isDone());
        self::assertNotNull($ticket->getCompletedAt());
    }

    public function testOverdueIgnoresDoneTickets(): void
    {
        $ticket = new Ticket();
        $ticket->setDueDate(new \DateTimeImmutable('-2 days'));

        self::assertTrue($ticket->isOverdue());

        $ticket->setStatus(TicketStatus::Done);
        self::assertFalse($ticket->isOverdue());

        $ticket->setStatus(TicketStatus::InProgress);
        self::assertTrue($ticket->isOverdue());
    }
}
