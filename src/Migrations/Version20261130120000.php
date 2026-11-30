<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Corrige les dates de complétion déduites de la date de création.
 *
 * La migration précédente renseignait completed_at = created_at pour les
 * tickets terminés sans historique, ce qui donnait un temps de résolution nul
 * et faussait la moyenne. Une date inconnue reste désormais NULL.
 */
final class Version20261130120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Annule les dates de complétion déduites de la date de création.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            UPDATE ticket t
            SET completed_at = NULL
            WHERE t.status = 'done'
              AND t.completed_at IS NOT NULL
              AND t.completed_at = t.created_at
              AND NOT EXISTS (
                  SELECT 1
                  FROM ticket_event e
                  WHERE e.ticket_id = t.id
                    AND e.type = 'status_changed'
              )
            SQL);
    }

    public function down(Schema $schema): void
    {
        // Irréversible : la date de complétion réelle n'est pas connue.
    }
}
