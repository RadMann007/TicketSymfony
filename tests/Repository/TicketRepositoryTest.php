<?php

namespace App\Tests\Repository;

use App\Dto\TicketSearch;
use App\Entity\Ticket;
use App\Entity\User;
use App\Enum\TicketPriority;
use App\Enum\TicketStatus;
use App\Repository\TicketRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

final class TicketRepositoryTest extends KernelTestCase
{
    /**
     * Date figée très éloignée de la date réelle pour prouver que le dépôt lit
     * l'heure via ClockInterface et non l'horloge système.
     */
    private const string NOW = '2001-02-03 00:30:00';

    private EntityManagerInterface $entityManager;
    private TicketRepository $repository;

    protected function setUp(): void
    {
        self::bootKernel();

        $container = static::getContainer();
        $container->set('clock', new MockClock(self::NOW));

        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->repository = $container->get(TicketRepository::class);

        $this->entityManager->createQuery('DELETE FROM App\Entity\Comment')->execute();
        $this->entityManager->createQuery('DELETE FROM App\Entity\Ticket')->execute();
        $this->entityManager->createQuery('DELETE FROM App\Entity\User')->execute();
    }

    private function createUser(string $email): User
    {
        $user = new User();
        $user->setEmail($email);
        $user->setPassword('password');

        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }

    private function createTicket(
        User $owner,
        string $name,
        ?\DateTimeImmutable $dueDate = null,
        TicketStatus $status = TicketStatus::Open,
        ?User $assignedTo = null,
        ?\DateTimeImmutable $createdAt = null,
    ): Ticket {
        $ticket = new Ticket();
        $ticket->setName($name);
        $ticket->setCreatedAt($createdAt ?? new \DateTimeImmutable('2001-02-01 09:00:00'));
        $ticket->setStatus($status);
        $ticket->setPriority(TicketPriority::Normal);
        $ticket->setDueDate($dueDate);
        $ticket->setOwner($owner);
        $ticket->setAssignedTo($assignedTo);

        $this->entityManager->persist($ticket);
        $this->entityManager->flush();

        return $ticket;
    }

    public function testFindVisibleToOverdueUsesInjectedClock(): void
    {
        $user = $this->createUser('alice@test.com');

        $this->createTicket($user, 'En retard', new \DateTimeImmutable('2001-02-02 00:00:00'));
        // Échéance le jour même (heure figée à 00:30) : pas encore en retard.
        $this->createTicket($user, "Échéance aujourd'hui", new \DateTimeImmutable('2001-02-03 00:00:00'));
        $this->createTicket($user, 'À venir', new \DateTimeImmutable('2001-02-04 00:00:00'));
        $this->createTicket($user, 'Déjà réglé', new \DateTimeImmutable('2001-02-02 00:00:00'), TicketStatus::Done);

        $tickets = $this->repository->findVisibleTo($user, new TicketSearch(overdue: true));

        self::assertCount(1, $tickets);
        self::assertSame('En retard', $tickets[0]->getName());
    }

    public function testCountOverdueForUserUsesInjectedClock(): void
    {
        $alice = $this->createUser('alice@test.com');
        $bob = $this->createUser('bob@test.com');
        $charlie = $this->createUser('charlie@test.com');

        $this->createTicket($alice, 'Retard Alice', new \DateTimeImmutable('2001-02-02 00:00:00'));
        $this->createTicket($alice, 'Assigné à Bob', new \DateTimeImmutable('2001-02-02 00:00:00'), assignedTo: $bob);
        $this->createTicket($alice, 'À venir', new \DateTimeImmutable('2001-02-04 00:00:00'));
        $this->createTicket($alice, 'Terminé', new \DateTimeImmutable('2001-02-02 00:00:00'), TicketStatus::Done);
        $this->createTicket($charlie, 'Celui de Charlie', new \DateTimeImmutable('2001-02-02 00:00:00'));

        self::assertSame(2, $this->repository->countOverdueForUser($alice));
        self::assertSame(1, $this->repository->countOverdueForUser($bob));
        self::assertSame(1, $this->repository->countOverdueForUser($charlie));
    }

    public function testAggregateAnalyticsNormalizesAssociativeWeekKeys(): void
    {
        $user = $this->createUser('alice@test.com');

        $this->createTicket(
            $user,
            'Créé dans la première semaine',
            createdAt: new \DateTimeImmutable('2026-11-03 10:15:00'),
        );

        $listWeeks = [
            new \DateTimeImmutable('2026-11-02 00:00:00'),
            new \DateTimeImmutable('2026-11-09 00:00:00'),
        ];
        $associativeWeeks = [
            'semaine-1' => new \DateTimeImmutable('2026-11-02 00:00:00'),
            'semaine-2' => new \DateTimeImmutable('2026-11-09 00:00:00'),
        ];

        $fromList = $this->repository->aggregateAnalytics($user, true, $listWeeks);
        $fromAssociative = $this->repository->aggregateAnalytics($user, true, $associativeWeeks);

        self::assertSame([1, 0], $fromList['createdPerWeek']);
        self::assertSame($fromList, $fromAssociative);
    }
}
