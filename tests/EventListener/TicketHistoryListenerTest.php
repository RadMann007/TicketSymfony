<?php

namespace App\Tests\EventListener;

use App\Entity\Tag;
use App\Entity\Ticket;
use App\Entity\TicketEvent;
use App\Entity\User;
use App\Enum\TagColor;
use App\Enum\TicketPriority;
use App\Enum\TicketStatus;
use App\Repository\TicketEventRepository;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class TicketHistoryListenerTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->purge();
    }

    protected function tearDown(): void
    {
        $this->purge();

        parent::tearDown();
    }

    public function testRecordsChangesMadeOutsideAController(): void
    {
        $owner = new User();
        $owner->setEmail('history@test.com');
        $owner->setPassword('irrelevant');

        $this->entityManager->persist($owner);
        $this->entityManager->flush();

        $ticket = new Ticket();
        $ticket->setName('Ticket initial');
        $ticket->setStatus(TicketStatus::Open);
        $ticket->setCreatedAt(new DateTimeImmutable());
        $ticket->setOwner($owner);

        $this->entityManager->persist($ticket);
        $this->entityManager->flush();

        // Modification directe via l'EntityManager, sans passer par un contrôleur.
        $ticket->setName('Ticket renommé');
        $ticket->setPriority(TicketPriority::High);
        $ticket->setDueDate(new DateTimeImmutable('2027-03-01'));
        $ticket->setStatus(TicketStatus::InProgress);
        $this->entityManager->flush();

        $events = static::getContainer()->get(TicketEventRepository::class)->findBy(['ticket' => $ticket->getId()]);
        self::assertCount(5, $events);

        $byType = [];
        foreach ($events as $event) {
            $byType[$event->getType()] = $event;
            self::assertNull($event->getActor(), 'Hors requête HTTP, l\'acteur est inconnu.');
        }

        self::assertSame('Ticket initial', $byType[TicketEvent::TYPE_CREATED]->getNewValue());

        self::assertSame('Ticket initial', $byType[TicketEvent::TYPE_UPDATED]->getOldValue());
        self::assertSame('Ticket renommé', $byType[TicketEvent::TYPE_UPDATED]->getNewValue());

        self::assertSame('Normale', $byType[TicketEvent::TYPE_PRIORITY_CHANGED]->getOldValue());
        self::assertSame('Haute', $byType[TicketEvent::TYPE_PRIORITY_CHANGED]->getNewValue());

        self::assertSame('Aucune', $byType[TicketEvent::TYPE_DUE_DATE_CHANGED]->getOldValue());
        self::assertSame('01/03/2027', $byType[TicketEvent::TYPE_DUE_DATE_CHANGED]->getNewValue());

        self::assertSame('Ouvert', $byType[TicketEvent::TYPE_STATUS_CHANGED]->getOldValue());
        self::assertSame('En cours', $byType[TicketEvent::TYPE_STATUS_CHANGED]->getNewValue());
    }

    public function testRecordsTagChanges(): void
    {
        $owner = new User();
        $owner->setEmail('history@test.com');
        $owner->setPassword('irrelevant');
        $this->entityManager->persist($owner);

        $bug = new Tag();
        $bug->setName('Bug');
        $bug->setColor(TagColor::Red);
        $this->entityManager->persist($bug);

        $improvement = new Tag();
        $improvement->setName('Amélioration');
        $improvement->setColor(TagColor::Green);
        $this->entityManager->persist($improvement);
        $this->entityManager->flush();

        $ticket = new Ticket();
        $ticket->setName('Ticket étiqueté');
        $ticket->setStatus(TicketStatus::Open);
        $ticket->setCreatedAt(new DateTimeImmutable());
        $ticket->setOwner($owner);
        // Une étiquette posée à la création fait partie de l'événement
        // « Ticket créé » : aucun événement d'étiquettes séparé.
        $ticket->addTag($bug);
        $this->entityManager->persist($ticket);
        $this->entityManager->flush();

        self::assertSame([], $this->tagEvents($ticket));

        $ticket->removeTag($bug);
        $ticket->addTag($improvement);
        $this->entityManager->flush();

        $tagEvents = $this->tagEvents($ticket);
        self::assertCount(1, $tagEvents);
        self::assertSame('Bug', $tagEvents[0]->getOldValue());
        self::assertSame('Amélioration', $tagEvents[0]->getNewValue());
    }

    /**
     * @return list<TicketEvent>
     */
    private function tagEvents(Ticket $ticket): array
    {
        $events = static::getContainer()->get(TicketEventRepository::class)
            ->findBy(['ticket' => $ticket->getId()], ['id' => 'ASC']);

        return array_values(array_filter(
            $events,
            static fn (TicketEvent $event): bool => TicketEvent::TYPE_TAGS_CHANGED === $event->getType(),
        ));
    }

    private function purge(): void
    {
        $this->entityManager->createQuery('DELETE FROM App\Entity\Ticket')->execute();
        $this->entityManager->createQuery('DELETE FROM App\Entity\Tag')->execute();
        $this->entityManager->createQuery('DELETE FROM App\Entity\User')->execute();
    }
}
