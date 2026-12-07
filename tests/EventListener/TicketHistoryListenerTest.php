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

    public function testRecordsTagAddedToTicketWithoutTags(): void
    {
        $owner = $this->createOwner();
        $bug = $this->createTag('Bug');

        $ticket = $this->createTicket($owner);
        $this->entityManager->flush();
        self::assertSame([], $this->tagEvents($ticket));

        $ticket->addTag($bug);
        $this->entityManager->flush();

        $tagEvents = $this->tagEvents($ticket);
        self::assertCount(1, $tagEvents);
        self::assertSame('Aucune', $tagEvents[0]->getOldValue());
        self::assertSame('Bug', $tagEvents[0]->getNewValue());
    }

    public function testRecordsRemovalOfTheLastTag(): void
    {
        $owner = $this->createOwner();
        $bug = $this->createTag('Bug');

        $ticket = $this->createTicket($owner);
        $ticket->addTag($bug);
        $this->entityManager->flush();
        self::assertSame([], $this->tagEvents($ticket));

        $ticket->removeTag($bug);
        $this->entityManager->flush();

        $tagEvents = $this->tagEvents($ticket);
        self::assertCount(1, $tagEvents);
        self::assertSame('Bug', $tagEvents[0]->getOldValue());
        self::assertSame('Aucune', $tagEvents[0]->getNewValue());
    }

    public function testRecordsClearingAllTags(): void
    {
        $owner = $this->createOwner();
        $bug = $this->createTag('Bug');
        $improvement = $this->createTag('Amélioration', TagColor::Green);

        $ticket = $this->createTicket($owner);
        $ticket->addTag($bug);
        $ticket->addTag($improvement);
        $this->entityManager->flush();
        self::assertSame([], $this->tagEvents($ticket));

        // clear() est planifié en collection deletion, pas en update.
        $ticket->getTags()->clear();
        $this->entityManager->flush();

        $tagEvents = $this->tagEvents($ticket);
        self::assertCount(1, $tagEvents);
        self::assertSame('Amélioration, Bug', $tagEvents[0]->getOldValue());
        self::assertSame('Aucune', $tagEvents[0]->getNewValue());
    }

    public function testRecordsNoTagEventWhenNothingChanges(): void
    {
        $owner = $this->createOwner();
        $bug = $this->createTag('Bug');

        $ticket = $this->createTicket($owner);
        $ticket->addTag($bug);
        $this->entityManager->flush();

        // Un flush sans modification ne doit produire aucun événement.
        $this->entityManager->flush();

        self::assertSame([], $this->tagEvents($ticket));
    }

    public function testRecordsTagDeletionForEachAffectedTicket(): void
    {
        $owner = $this->createOwner();
        $bug = $this->createTag('Bug');

        $first = $this->createTicket($owner, 'Premier ticket');
        $first->addTag($bug);
        $second = $this->createTicket($owner, 'Second ticket');
        $second->addTag($bug);
        $untagged = $this->createTicket($owner, 'Sans étiquette');
        $this->entityManager->flush();

        // Suppression « admin » : la cascade SQL vide ticket_tag, mais le
        // listener doit écrire un événement pour chaque ticket concerné.
        $this->entityManager->remove($bug);
        $this->entityManager->flush();

        foreach ([$first, $second] as $ticket) {
            $tagEvents = $this->tagEvents($ticket);
            self::assertCount(1, $tagEvents);
            self::assertSame('Bug', $tagEvents[0]->getOldValue());
            self::assertSame('Aucune', $tagEvents[0]->getNewValue());
        }

        self::assertSame([], $this->tagEvents($untagged));

        // Les tickets survivent à la suppression de l'étiquette, désormais
        // détachée par la cascade de la base.
        $firstId = (int) $first->getId();
        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Ticket::class, $firstId);
        self::assertNotNull($reloaded);
        self::assertCount(0, $reloaded->getTags());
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

    private function createOwner(): User
    {
        $owner = new User();
        $owner->setEmail('history@test.com');
        $owner->setPassword('irrelevant');
        $this->entityManager->persist($owner);
        $this->entityManager->flush();

        return $owner;
    }

    private function createTag(string $name, TagColor $color = TagColor::Red): Tag
    {
        $tag = new Tag();
        $tag->setName($name);
        $tag->setColor($color);
        $this->entityManager->persist($tag);

        return $tag;
    }

    private function createTicket(User $owner, string $name = 'Ticket étiqueté'): Ticket
    {
        $ticket = new Ticket();
        $ticket->setName($name);
        $ticket->setStatus(TicketStatus::Open);
        $ticket->setCreatedAt(new DateTimeImmutable());
        $ticket->setOwner($owner);
        $this->entityManager->persist($ticket);

        return $ticket;
    }

    private function purge(): void
    {
        $this->entityManager->createQuery('DELETE FROM App\Entity\Ticket')->execute();
        $this->entityManager->createQuery('DELETE FROM App\Entity\Tag')->execute();
        $this->entityManager->createQuery('DELETE FROM App\Entity\User')->execute();
    }
}
