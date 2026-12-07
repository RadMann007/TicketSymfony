<?php

namespace App\EventListener;

use App\Entity\Attachment;
use App\Entity\Comment;
use App\Entity\Tag;
use App\Entity\Ticket;
use App\Entity\TicketEvent;
use App\Entity\User;
use App\Enum\TicketPriority;
use App\Enum\TicketStatus;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\UnitOfWork;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Alimente l'historique des tickets depuis le changeset Doctrine.
 *
 * Toutes les modifications passent par l'EntityManager (web, API, commandes,
 * fixtures…), donc aucun contrôleur ne doit créer les événements à la main.
 */
#[AsDoctrineListener(event: Events::onFlush)]
final readonly class TicketHistoryListener
{
    /**
     * Champs Doctrine suivis => [type d'événement, libellé du champ].
     */
    private const TRACKED_FIELDS = [
        'name' => [TicketEvent::TYPE_UPDATED, 'name'],
        'comment' => [TicketEvent::TYPE_UPDATED, 'comment'],
        'priority' => [TicketEvent::TYPE_PRIORITY_CHANGED, 'priority'],
        'dueDate' => [TicketEvent::TYPE_DUE_DATE_CHANGED, 'due_date'],
        'status' => [TicketEvent::TYPE_STATUS_CHANGED, 'status'],
        'assignedTo' => [TicketEvent::TYPE_ASSIGNED, 'assigned_to'],
    ];

    public function __construct(
        private Security $security,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $em = $args->getObjectManager();

        if (!$em instanceof EntityManagerInterface) {
            return;
        }

        $uow = $em->getUnitOfWork();
        $deletions = $uow->getScheduledEntityDeletions();
        $insertions = $uow->getScheduledEntityInsertions();
        $actor = $this->security->getUser();

        foreach ($insertions as $entity) {
            if ($entity instanceof Ticket) {
                $this->record($em, $uow, $entity, $actor, TicketEvent::TYPE_CREATED, null, null, $entity->getName());

                continue;
            }

            if ($entity instanceof Comment) {
                $ticket = $entity->getTicket();
                if (!$ticket instanceof Ticket || in_array($ticket, $deletions, true)) {
                    continue;
                }

                $this->record($em, $uow, $ticket, $actor, TicketEvent::TYPE_COMMENT_ADDED, 'comment', null, $entity->getContent());

                continue;
            }

            if ($entity instanceof Attachment) {
                $ticket = $entity->getTicket();
                if (!$ticket instanceof Ticket || in_array($ticket, $deletions, true)) {
                    continue;
                }

                $this->record($em, $uow, $ticket, $actor, TicketEvent::TYPE_ATTACHMENT_ADDED, 'attachment', null, $entity->getOriginalName());
            }
        }

        foreach ($uow->getScheduledEntityUpdates() as $entity) {
            if (!$entity instanceof Ticket || in_array($entity, $deletions, true)) {
                continue;
            }

            foreach ($uow->getEntityChangeSet($entity) as $field => [$oldValue, $newValue]) {
                if (!isset(self::TRACKED_FIELDS[$field])) {
                    continue;
                }

                [$type, $label] = self::TRACKED_FIELDS[$field];

                $this->record(
                    $em,
                    $uow,
                    $entity,
                    $actor,
                    $type,
                    $label,
                    $this->formatValue($field, $oldValue),
                    $this->formatValue($field, $newValue),
                );
            }
        }

        foreach ([...$uow->getScheduledCollectionUpdates(), ...$uow->getScheduledCollectionDeletions()] as $collection) {
            $ticket = $collection->getOwner();

            if (!$ticket instanceof Ticket || 'tags' !== $collection->getMapping()['fieldName']) {
                continue;
            }

            // Les étiquettes d'un ticket qu'on vient de créer font partie de
            // l'événement « Ticket créé » : pas de doublon dans l'historique.
            if (in_array($ticket, $insertions, true) || in_array($ticket, $deletions, true)) {
                continue;
            }

            // `getSnapshot()` est l'état de la collection avant les changements
            // pour add/remove. En revanche clear() prend un snapshot vide juste
            // après avoir planifié la suppression : pour ce cas on relit l'état
            // encore présent en base (les DELETE n'ont pas encore eu lieu).
            $isDeletion = in_array($collection, $uow->getScheduledCollectionDeletions(), true);
            $before = $isDeletion
                ? $this->databaseTagNames($em, $ticket)
                : $this->tagNames($collection->getSnapshot());
            $after = $this->tagNames($collection->toArray());

            if ($before === $after) {
                continue;
            }

            $this->record(
                $em,
                $uow,
                $ticket,
                $actor,
                TicketEvent::TYPE_TAGS_CHANGED,
                'tags',
                $this->formatTagList($before),
                $this->formatTagList($after),
            );
        }

        foreach ($deletions as $entity) {
            if ($entity instanceof Tag) {
                $this->recordTagDeletion($em, $uow, $entity, $actor, $deletions);

                continue;
            }

            if (!$entity instanceof Attachment) {
                continue;
            }

            $ticket = $entity->getTicket();
            if (!$ticket instanceof Ticket || in_array($ticket, $deletions, true)) {
                continue;
            }

            $this->record($em, $uow, $ticket, $actor, TicketEvent::TYPE_ATTACHMENT_REMOVED, 'attachment', $entity->getOriginalName(), null);
        }
    }

    /**
     * Trace la disparition d'une étiquette du vocabulaire sur chaque ticket.
     *
     * La suppression du Tag ne modifie aucune collection côté Doctrine : c'est
     * la cascade SQL qui vide `ticket_tag`. Au moment du onFlush les lignes
     * existent encore, ce qui permet de retrouver les tickets concernés.
     *
     * @param list<object> $deletions entités supprimées dans le même flush
     */
    private function recordTagDeletion(
        EntityManagerInterface $em,
        UnitOfWork $uow,
        Tag $tag,
        ?UserInterface $actor,
        array $deletions,
    ): void {
        $tickets = $em->createQuery(
            'SELECT t, tg FROM '.Ticket::class.' t JOIN t.tags tg WHERE tg = :tag',
        )
            ->setParameter('tag', $tag)
            ->getResult();

        foreach ($tickets as $ticket) {
            if (!$ticket instanceof Ticket || in_array($ticket, $deletions, true)) {
                continue;
            }

            $before = $this->tagNames($ticket->getTags()->toArray());
            $after = array_values(array_diff($before, [(string) $tag->getName()]));

            if ($before === $after) {
                continue;
            }

            $this->record(
                $em,
                $uow,
                $ticket,
                $actor,
                TicketEvent::TYPE_TAGS_CHANGED,
                'tags',
                $this->formatTagList($before),
                $this->formatTagList($after),
            );
        }
    }

    /**
     * Noms des étiquettes encore présentes en base pour ce ticket.
     *
     * Utilisé pour les collection deletions (`clear()`) : Doctrine a déjà
     * remplacé le snapshot par l'état vide, mais les lignes `ticket_tag` ne
     * sont pas encore supprimées au moment du onFlush.
     *
     * @return list<string>
     */
    private function databaseTagNames(EntityManagerInterface $em, Ticket $ticket): array
    {
        $names = $em->createQuery(
            'SELECT tg.name FROM '.Ticket::class.' t JOIN t.tags tg WHERE t = :ticket',
        )
            ->setParameter('ticket', $ticket)
            ->getSingleColumnResult();

        sort($names);

        return array_values($names);
    }

    private function record(
        EntityManagerInterface $em,
        UnitOfWork $uow,
        Ticket $ticket,
        ?UserInterface $actor,
        string $type,
        ?string $field = null,
        ?string $oldValue = null,
        ?string $newValue = null,
    ): void {
        $event = new TicketEvent();
        $event->setTicket($ticket);
        $event->setType($type);
        $event->setField($field);
        $event->setOldValue($oldValue);
        $event->setNewValue($newValue);

        if ($actor instanceof User) {
            $event->setActor($actor);
        }

        $em->persist($event);
        // Un simple persist() dans onFlush ne suffit pas : il faut calculer le
        // changeset pour que Doctrine planifie l'INSERT dans ce même flush.
        $uow->computeChangeSet($em->getClassMetadata(TicketEvent::class), $event);
    }

    private function formatValue(string $field, mixed $value): ?string
    {
        return match ($field) {
            'priority' => match (true) {
                $value instanceof TicketPriority => $value->label(),
                is_string($value) => TicketPriority::tryFrom($value)?->label(),
                default => null,
            },
            'dueDate' => $value instanceof \DateTimeInterface ? $value->format('d/m/Y') : 'Aucune',
            'status' => match (true) {
                $value instanceof TicketStatus => $value->label(),
                is_string($value) => TicketStatus::tryFrom($value)?->label(),
                default => null,
            },
            'assignedTo' => $value instanceof User ? $value->getEmail() : 'Non assigné',
            'name', 'comment' => is_string($value) ? $value : null,
            default => null,
        };
    }

    /**
     * @param iterable<Tag> $tags
     *
     * @return list<string>
     */
    private function tagNames(iterable $tags): array
    {
        $names = [];

        foreach ($tags as $tag) {
            $names[] = (string) $tag->getName();
        }

        sort($names);

        return $names;
    }

    /**
     * @param list<string> $names
     */
    private function formatTagList(array $names): string
    {
        return [] === $names ? 'Aucune' : implode(', ', $names);
    }
}
