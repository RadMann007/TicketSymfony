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

        foreach ($uow->getScheduledCollectionUpdates() as $collection) {
            $ticket = $collection->getOwner();

            if (!$ticket instanceof Ticket || 'tags' !== $collection->getMapping()['fieldName']) {
                continue;
            }

            // Les étiquettes d'un ticket qu'on vient de créer font partie de
            // l'événement « Ticket créé » : pas de doublon dans l'historique.
            if (in_array($ticket, $insertions, true) || in_array($ticket, $deletions, true)) {
                continue;
            }

            $added = $this->tagNames($collection->getInsertDiff());
            $removed = $this->tagNames($collection->getDeleteDiff());

            if ([] === $added && [] === $removed) {
                continue;
            }

            $after = $this->tagNames($collection->toArray());
            $before = array_values(array_diff($after, $added));
            // `after - added` ne suffit pas quand une étiquette est retirée et
            // une autre ajoutée dans le même flush : il faut réintégrer les
            // retirées pour reconstituer l'état d'avant.
            $before = array_merge($before, $removed);
            sort($before);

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
