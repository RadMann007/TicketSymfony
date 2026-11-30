<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Remplace le booléen is_done par un statut à trois états (ouvert, en cours, terminé).
 */
final class Version20261127144707 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remplace is_done par un statut à trois états.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ticket ADD status VARCHAR(20) DEFAULT \'open\' NOT NULL');

        // Les tickets existants déjà terminés conservent leur état ; les autres
        // repartent « ouvert », le seul état antérieur disponible.
        $this->addSql("UPDATE ticket SET status = 'done' WHERE is_done = 1");

        $this->addSql('ALTER TABLE ticket DROP is_done');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ticket ADD is_done TINYINT DEFAULT 0 NOT NULL');

        $this->addSql("UPDATE ticket SET is_done = 1 WHERE status = 'done'");

        $this->addSql('ALTER TABLE ticket DROP status');
    }
}
