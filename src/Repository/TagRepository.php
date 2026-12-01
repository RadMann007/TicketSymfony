<?php

namespace App\Repository;

use App\Entity\Tag;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Tag>
 */
class TagRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Tag::class);
    }

    /**
     * Étiquettes triées par nom, pour les listes déroulantes et les filtres.
     *
     * @return list<Tag>
     */
    public function findAllOrdered(): array
    {
        return $this->createQueryBuilder('t')
            ->orderBy('t.name', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Nombre de tickets portant chaque étiquette, en une seule requête.
     *
     * Évite un chargement paresseux de la collection par étiquette dans la
     * page d'administration.
     *
     * @return array<int, int> identifiant d'étiquette => nombre de tickets
     */
    public function countTicketsByTag(): array
    {
        $rows = $this->createQueryBuilder('t')
            ->select('t.id AS tagId', 'COUNT(tk.id) AS usageCount')
            ->leftJoin('t.tickets', 'tk')
            ->groupBy('t.id')
            ->getQuery()
            ->getArrayResult();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['tagId']] = (int) $row['usageCount'];
        }

        return $counts;
    }
}
