<?php

namespace App\Repository;

use App\Entity\Tag;
use App\Entity\Ticket;
use App\Entity\User;
use App\Enum\TicketPriority;
use App\Enum\TicketStatus;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Ticket>
 */
class TicketRepository extends ServiceEntityRepository
{
    public const SORT_RECENT = 'recent';
    public const SORT_OLDEST = 'oldest';
    public const SORT_PRIORITY = 'priority';
    public const SORT_DUE = 'due';

    /**
     * @var list<string>
     */
    public const SORTS = [self::SORT_RECENT, self::SORT_OLDEST, self::SORT_PRIORITY, self::SORT_DUE];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Ticket::class);
    }

    public function findByOwner(User $owner, ?string $q = null): array
    {
        $qb = $this->createQueryBuilder('t')
        ->andWhere('t.owner = :owner')
        ->setParameter('owner', $owner);

        $this->applySearch($qb, $q);
        $this->applySort($qb, self::SORT_RECENT);

        return $qb->getQuery()->getResult();
    }

    /**
     * Tickets owned by or assigned to the given user.
     *
     * Pass $seeAll = true (e.g. for an admin, whose TICKET_VIEW voter always
     * grants access) to skip that restriction and reach every ticket.
     *
     * @param list<Tag> $tags étiquettes que le ticket doit toutes porter
     */
    public function findVisibleTo(
        User $user,
        ?string $q = null,
        ?TicketPriority $priority = null,
        bool $overdueOnly = false,
        string $sort = self::SORT_RECENT,
        ?TicketStatus $status = null,
        ?User $assignee = null,
        bool $unassignedOnly = false,
        ?User $owner = null,
        ?DateTimeImmutable $createdFrom = null,
        ?DateTimeImmutable $createdTo = null,
        array $tags = [],
        bool $activeOnly = false,
        bool $seeAll = false,
    ): array {
        $qb = $this->createQueryBuilder('t')
            // Les étiquettes sont affichées avec chaque ticket (liste, Kanban,
            // export, API). Sans ce fetch join, Doctrine les charge paresseusement
            // ticket par ticket : une requête SQL par ticket (N+1).
            ->leftJoin('t.tags', 'tg')
            ->addSelect('tg');

        $this->applyVisibility($qb, $user, $seeAll);
        $this->applySearch($qb, $q);

        if (null !== $priority) {
            $qb->andWhere('t.priority = :priority')
                ->setParameter('priority', $priority);
        }

        if ($overdueOnly) {
            $qb->andWhere('t.status != :done')
                ->andWhere('t.dueDate IS NOT NULL')
                ->andWhere('t.dueDate < :today')
                ->setParameter('done', TicketStatus::Done)
                ->setParameter('today', new DateTimeImmutable('today'));
        }

        if ($activeOnly) {
            // « Non terminés » n'est pas un statut mais une union ouvert + en
            // cours : le tableau de bord s'en sert pour rester cohérent avec
            // ses compteurs, qui excluent les tickets terminés.
            $qb->andWhere('t.status != :activeDone')
                ->setParameter('activeDone', TicketStatus::Done);
        }

        if (null !== $status) {
            $qb->andWhere('t.status = :status')
                ->setParameter('status', $status);
        }

        if ($unassignedOnly) {
            $qb->andWhere('t.assignedTo IS NULL');
        } elseif (null !== $assignee) {
            $qb->andWhere('t.assignedTo = :assignee')
                ->setParameter('assignee', $assignee);
        }

        if (null !== $owner) {
            $qb->andWhere('t.owner = :owner')
                ->setParameter('owner', $owner);
        }

        if (null !== $createdFrom) {
            $qb->andWhere('t.createdAt >= :createdFrom')
                ->setParameter('createdFrom', $createdFrom);
        }

        if (null !== $createdTo) {
            $createdTo = $createdTo->modify('+1 day');
            $qb->andWhere('t.createdAt < :createdTo')
                ->setParameter('createdTo', $createdTo);
        }

        if ([] !== $tags) {
            // Toutes les étiquettes cochées doivent être présentes (ET) : c'est
            // le comportement attendu d'un filtre qui restreint la liste.
            foreach (array_values($tags) as $index => $tag) {
                $qb->andWhere(sprintf(':tag%d MEMBER OF t.tags', $index))
                    ->setParameter('tag'.$index, $tag);
            }
        }

        $this->applySort($qb, $sort);

        return $qb->getQuery()->getResult();
    }

    private function applySearch(QueryBuilder $qb, ?string $q): void
    {
        if ($q !== null && trim($q) !== '') {
            $qb->andWhere('(t.name LIKE :q OR t.comment LIKE :q)')
                ->setParameter('q', '%' . $q . '%');
        }
    }

    /**
     * Restreint la requête aux tickets visibles par l'utilisateur, sauf si
     * celui-ci peut tout voir (administrateur).
     */
    private function applyVisibility(QueryBuilder $qb, User $user, bool $seeAll): void
    {
        if ($seeAll) {
            return;
        }

        $qb->andWhere('(t.owner = :user OR t.assignedTo = :user)')
            ->setParameter('user', $user);
    }

    private function applySort(QueryBuilder $qb, string $sort): void
    {
        match ($sort) {
            self::SORT_OLDEST => $qb->orderBy('t.createdAt', 'ASC'),
            self::SORT_PRIORITY => $qb
                ->addSelect("CASE t.priority WHEN 'high' THEN 3 WHEN 'normal' THEN 2 ELSE 1 END AS HIDDEN priorityWeight")
                ->orderBy('priorityWeight', 'DESC')
                ->addOrderBy('t.createdAt', 'DESC'),
            self::SORT_DUE => $qb
                ->addSelect('CASE WHEN t.dueDate IS NULL THEN 1 ELSE 0 END AS HIDDEN dueMissing')
                ->orderBy('dueMissing', 'ASC')
                ->addOrderBy('t.dueDate', 'ASC'),
            default => $qb->orderBy('t.createdAt', 'DESC'),
        };

        $qb->addOrderBy('t.id', 'DESC');
    }

    public function countByOwnerAndStatus(User $owner, ?TicketStatus $status = null): int
    {
        $qb = $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->andWhere('t.owner = :owner')
            ->setParameter('owner', $owner);

        if (null !== $status) {
            $qb->andWhere('t.status = :status')
                ->setParameter('status', $status);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    public function findLatestByOwner(User $owner, int $limit = 5): array
    {
        return $this->createQueryBuilder('t')
            ->andWhere('t.owner = :owner')
            ->setParameter('owner', $owner)
            ->orderBy('t.createdAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    public function findLatestForUser(User $user, int $limit = 5): array
    {
        return $this->createQueryBuilder('t')
            ->andWhere('(t.owner = :user OR t.assignedTo = :user)')
            ->setParameter('user', $user)
            ->orderBy('t.createdAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    public function countAssignedTo(User $user, ?TicketStatus $status = null): int
    {
        $qb = $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->andWhere('t.assignedTo = :user')
            ->setParameter('user', $user);

        if (null !== $status) {
            $qb->andWhere('t.status = :status')
                ->setParameter('status', $status);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Tickets visibles par l'utilisateur (possédés ou assignés) dont l'échéance est passée.
     */
    public function countOverdueForUser(User $user): int
    {
        return (int) $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->andWhere('(t.owner = :user OR t.assignedTo = :user)')
            ->andWhere('t.status != :done')
            ->andWhere('t.dueDate IS NOT NULL')
            ->andWhere('t.dueDate < :today')
            ->setParameter('user', $user)
            ->setParameter('done', TicketStatus::Done)
            ->setParameter('today', new DateTimeImmutable('today'))
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Tickets non terminés à rappeler aujourd'hui.
     *
     * Règle : un rappel la veille de l'échéance (J-1), un le lendemain (J+1),
     * puis un par semaine (J+7, J+14…). Sans cette périodicité, un ticket
     * oublié générerait un e-mail par jour indéfiniment.
     *
     * Les tickets dus aujourd'hui sont exclus : ils ont déjà fait l'objet du
     * rappel de la veille.
     *
     * Le filtrage périodique se fait en PHP : la différence relative à la date
     * du jour n'est pas exprimable en DQL portable.
     *
     * @return list<Ticket>
     */
    public function findDeadlineReminders(DateTimeImmutable $today): array
    {
        $tickets = $this->createQueryBuilder('t')
            ->addSelect('o', 'a')
            ->leftJoin('t.owner', 'o')
            ->leftJoin('t.assignedTo', 'a')
            ->andWhere('t.status != :done')
            ->andWhere('t.dueDate IS NOT NULL')
            ->andWhere('t.dueDate <= :tomorrow')
            ->setParameter('tomorrow', $today->modify('+1 day'))
            ->setParameter('done', TicketStatus::Done)
            ->orderBy('t.dueDate', 'ASC')
            ->addOrderBy('t.id', 'ASC')
            ->getQuery()
            ->getResult();

        return array_values(array_filter(
            $tickets,
            static fn (Ticket $ticket): bool => self::isReminderDay($today, $ticket->getDueDate()),
        ));
    }

    /**
     * Vrai si l'échéance tombe un jour de rappel : demain, hier, ou un
     * multiple de sept jours de retard.
     */
    private static function isReminderDay(DateTimeImmutable $today, ?DateTimeImmutable $dueDate): bool
    {
        if (null === $dueDate) {
            return false;
        }

        $daysUntilDue = (int) $today->diff($dueDate)->format('%r%a');

        // Rappel de la veille.
        if (1 === $daysUntilDue) {
            return true;
        }

        $daysLate = -$daysUntilDue;

        // Rappel du lendemain, puis hebdomadaire.
        return $daysLate >= 1 && (1 === $daysLate || 0 === $daysLate % 7);
    }

    /**
     * Agrégats du tableau de bord, calculés en base pour ne pas charger tous
     * les tickets visibles à chaque affichage.
     *
     * Le SQL est volontairement spécifique à MySQL (TIMESTAMPDIFF, DATE_ADD) :
     * l'application cible MySQL 8 et les agrégats d'intervalle ne sont pas
     * exprimables en DQL portable.
     *
     * @param list<DateTimeImmutable> $weekStarts débuts des semaines affichées, du plus ancien au plus récent
     *
     * @return array{
     *     resolvedCount: int,
     *     resolutionSeconds: int,
     *     onTimeCount: int,
     *     dueDateCount: int,
     *     openTotal: int,
     *     openByPriority: array<string, int>,
     *     createdPerWeek: list<int>,
     *     resolvedPerWeek: list<int>
     * }
     */
    public function aggregateAnalytics(User $user, bool $seeAll, array $weekStarts): array
    {
        $connection = $this->getEntityManager()->getConnection();

        $createdSelects = [];
        $resolvedSelects = [];
        $params = [];

        foreach (array_values($weekStarts) as $index => $start) {
            $end = $start->modify('+1 week');

            $createdSelects[] = sprintf(
                'SUM(CASE WHEN t.created_at >= :createdStart%d AND t.created_at < :createdEnd%d THEN 1 ELSE 0 END) AS created%d',
                $index,
                $index,
                $index,
            );
            $resolvedSelects[] = sprintf(
                'SUM(CASE WHEN t.completed_at >= :resolvedStart%d AND t.completed_at < :resolvedEnd%d THEN 1 ELSE 0 END) AS resolved%d',
                $index,
                $index,
                $index,
            );

            $params['createdStart'.$index] = $start->format('Y-m-d H:i:s');
            $params['createdEnd'.$index] = $end->format('Y-m-d H:i:s');
            $params['resolvedStart'.$index] = $start->format('Y-m-d H:i:s');
            $params['resolvedEnd'.$index] = $end->format('Y-m-d H:i:s');
        }

        if ($seeAll) {
            $visibility = '1 = 1';
        } else {
            $visibility = '(t.owner_id = :userId OR t.assigned_to_id = :userId)';
            $params['userId'] = (int) $user->getId();
        }

        $sql = sprintf(
            <<<'SQL'
                SELECT
                    COUNT(t.completed_at) AS resolvedCount,
                    COALESCE(SUM(CASE WHEN t.completed_at IS NOT NULL AND t.created_at IS NOT NULL
                        THEN TIMESTAMPDIFF(SECOND, t.created_at, t.completed_at) ELSE 0 END), 0) AS resolutionSeconds,
                    COALESCE(SUM(CASE WHEN t.completed_at IS NOT NULL AND t.due_date IS NOT NULL
                        AND t.completed_at < DATE_ADD(t.due_date, INTERVAL 1 DAY) THEN 1 ELSE 0 END), 0) AS onTimeCount,
                    COALESCE(SUM(CASE WHEN t.completed_at IS NOT NULL AND t.due_date IS NOT NULL THEN 1 ELSE 0 END), 0) AS dueDateCount,
                    COALESCE(SUM(CASE WHEN t.status <> 'done' THEN 1 ELSE 0 END), 0) AS openTotal,
                    COALESCE(SUM(CASE WHEN t.status <> 'done' AND t.priority = 'low' THEN 1 ELSE 0 END), 0) AS openLow,
                    COALESCE(SUM(CASE WHEN t.status <> 'done' AND t.priority = 'normal' THEN 1 ELSE 0 END), 0) AS openNormal,
                    COALESCE(SUM(CASE WHEN t.status <> 'done' AND t.priority = 'high' THEN 1 ELSE 0 END), 0) AS openHigh,
                    %s,
                    %s
                FROM ticket t
                WHERE %s
                SQL,
            implode(",\n", $createdSelects),
            implode(",\n", $resolvedSelects),
            $visibility,
        );

        $row = $connection->fetchAssociative($sql, $params) ?: [];

        $createdPerWeek = [];
        $resolvedPerWeek = [];

        foreach (array_keys(array_values($weekStarts)) as $index) {
            $createdPerWeek[] = (int) ($row['created'.$index] ?? 0);
            $resolvedPerWeek[] = (int) ($row['resolved'.$index] ?? 0);
        }

        return [
            'resolvedCount' => (int) ($row['resolvedCount'] ?? 0),
            'resolutionSeconds' => (int) ($row['resolutionSeconds'] ?? 0),
            'onTimeCount' => (int) ($row['onTimeCount'] ?? 0),
            'dueDateCount' => (int) ($row['dueDateCount'] ?? 0),
            'openTotal' => (int) ($row['openTotal'] ?? 0),
            'openByPriority' => [
                TicketPriority::Low->value => (int) ($row['openLow'] ?? 0),
                TicketPriority::Normal->value => (int) ($row['openNormal'] ?? 0),
                TicketPriority::High->value => (int) ($row['openHigh'] ?? 0),
            ],
            'createdPerWeek' => $createdPerWeek,
            'resolvedPerWeek' => $resolvedPerWeek,
        ];
    }

    /**
     * Répartition des tickets encore ouverts par étiquette, pour le tableau de
     * bord. Un ticket peut porter plusieurs étiquettes : les comptes ne
     * s'additionnent donc pas au total des tickets en cours.
     *
     * @return list<array{id: int, name: string, color: string, count: int}>
     */
    public function countOpenTicketsByTag(User $user, bool $seeAll, int $limit = 5): array
    {
        $connection = $this->getEntityManager()->getConnection();
        $params = [];

        if ($seeAll) {
            $visibility = '1 = 1';
        } else {
            $visibility = '(t.owner_id = :userId OR t.assigned_to_id = :userId)';
            $params['userId'] = (int) $user->getId();
        }

        $sql = sprintf(
            <<<'SQL'
                SELECT tg.id AS tagId, tg.name AS tagName, tg.color AS tagColor, COUNT(t.id) AS openCount
                FROM ticket t
                INNER JOIN ticket_tag tt ON tt.ticket_id = t.id
                INNER JOIN tag tg ON tg.id = tt.tag_id
                WHERE t.status <> 'done' AND %s
                GROUP BY tg.id, tg.name, tg.color
                ORDER BY openCount DESC, tg.name ASC
                LIMIT %d
                SQL,
            $visibility,
            $limit,
        );

        $rows = $connection->fetchAllAssociative($sql, $params);

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['tagId'],
            'name' => (string) $row['tagName'],
            'color' => (string) $row['tagColor'],
            'count' => (int) $row['openCount'],
        ], $rows);
    }

    public function countAll(): int
    {
        return (int) $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function countByStatus(TicketStatus $status): int
    {
        return (int) $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->andWhere('t.status = :status')
            ->setParameter('status', $status)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Tickets non terminés (ouverts ou en cours).
     */
    public function countNotDone(): int
    {
        return (int) $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->andWhere('t.status != :done')
            ->setParameter('done', TicketStatus::Done)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @return array<int, array{ownerId: int, email: string, total: int, open: int, done: int}>
     */
    public function countByOwner(): array
    {
        $rows = $this->createQueryBuilder('t')
            ->select(
                'u.id AS ownerId',
                'u.email AS email',
                'COUNT(t.id) AS total',
                'SUM(CASE WHEN t.status = :done THEN 1 ELSE 0 END) AS done'
            )
            ->join('t.owner', 'u')
            ->setParameter('done', TicketStatus::Done)
            ->groupBy('u.id, u.email')
            ->getQuery()
            ->getArrayResult();

        $result = [];
        foreach ($rows as $row) {
            $total = (int) $row['total'];
            $done = (int) $row['done'];
            $result[] = [
                'ownerId' => (int) $row['ownerId'],
                'email' => (string) $row['email'],
                'total' => $total,
                'done' => $done,
                'open' => $total - $done,
            ];
        }

        return $result;
    }

//    /**
//     * @return Ticket[] Returns an array of Ticket objects
//     */
//    public function findByExampleField($value): array
//    {
//        return $this->createQueryBuilder('t')
//            ->andWhere('t.exampleField = :val')
//            ->setParameter('val', $value)
//            ->orderBy('t.id', 'ASC')
//            ->setMaxResults(10)
//            ->getQuery()
//            ->getResult()
//        ;
//    }

//    public function findOneBySomeField($value): ?Ticket
//    {
//        return $this->createQueryBuilder('t')
//            ->andWhere('t.exampleField = :val')
//            ->setParameter('val', $value)
//            ->getQuery()
//            ->getOneOrNullResult()
//        ;
//    }
}
