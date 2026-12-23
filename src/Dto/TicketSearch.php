<?php

namespace App\Dto;

use App\Entity\User;
use App\Enum\TicketPriority;
use App\Enum\TicketStatus;
use App\Repository\TicketRepository;

/**
 * Filtres de recherche des tickets, partagés par la liste, le Kanban,
 * l'export et l'API.
 *
 * L'objet reste modifiable : le formulaire GET l'hydrate champ par champ et
 * doit pouvoir ignorer un filtre invalide sans perdre les autres.
 */
final class TicketSearch
{
    public function __construct(
        public ?string $q = null,
        public ?TicketPriority $priority = null,
        public bool $overdue = false,
        public ?string $sort = TicketRepository::SORT_RECENT,
        public ?TicketStatus $status = null,
        public User|string|null $assignee = null,
        public ?User $owner = null,
        public ?\DateTimeImmutable $createdFrom = null,
        public ?\DateTimeImmutable $createdTo = null,
        public ?int $tagId = null,
    ) {
    }

    /**
     * Valeur du filtre « assigné » telle qu'elle apparaît dans l'URL :
     * identifiant utilisateur, « none » pour les non assignés, ou null.
     */
    public function getAssigneeValue(): int|string|null
    {
        return $this->assignee instanceof User ? $this->assignee->getId() : $this->assignee;
    }

    public function getOwnerId(): ?int
    {
        return $this->owner?->getId();
    }

    public function getSort(): string
    {
        return \is_string($this->sort) && \in_array($this->sort, TicketRepository::SORTS, true)
            ? $this->sort
            : TicketRepository::SORT_RECENT;
    }

    /**
     * Paramètres d'URL correspondant aux filtres actifs uniquement, pour les
     * liens, la pagination et les redirections.
     *
     * @return array<string, string|int>
     */
    public function toQueryParams(): array
    {
        $params = [];

        if (null !== $this->q && '' !== trim($this->q)) {
            $params['q'] = $this->q;
        }

        if (null !== $this->tagId) {
            $params['tag'] = $this->tagId;
        }

        if (null !== $this->priority) {
            $params['priority'] = $this->priority->value;
        }

        if ($this->overdue) {
            $params['overdue'] = 1;
        }

        $sort = $this->getSort();
        if (TicketRepository::SORT_RECENT !== $sort) {
            $params['tri'] = $sort;
        }

        if (null !== $this->status) {
            $params['status'] = $this->status->value;
        }

        $assignee = $this->getAssigneeValue();
        if (null !== $assignee) {
            $params['assignee'] = $assignee;
        }

        $ownerId = $this->getOwnerId();
        if (null !== $ownerId) {
            $params['owner'] = $ownerId;
        }

        if (null !== $this->createdFrom) {
            $params['from'] = $this->createdFrom->format('Y-m-d');
        }

        if (null !== $this->createdTo) {
            $params['to'] = $this->createdTo->format('Y-m-d');
        }

        return $params;
    }
}
