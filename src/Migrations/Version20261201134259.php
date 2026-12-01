<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Ajoute les étiquettes partagées et leur table de liaison avec les tickets.
 */
final class Version20261201134259 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute les étiquettes partagées (tag) et la table de liaison ticket_tag.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE tag (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(40) NOT NULL, color VARCHAR(20) DEFAULT \'slate\' NOT NULL, UNIQUE INDEX uniq_tag_name (name), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE ticket_tag (ticket_id INT NOT NULL, tag_id INT NOT NULL, INDEX IDX_F06CAF700047D2 (ticket_id), INDEX IDX_F06CAFBAD26311 (tag_id), PRIMARY KEY (ticket_id, tag_id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE ticket_tag ADD CONSTRAINT FK_F06CAF700047D2 FOREIGN KEY (ticket_id) REFERENCES ticket (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE ticket_tag ADD CONSTRAINT FK_F06CAFBAD26311 FOREIGN KEY (tag_id) REFERENCES tag (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ticket_tag DROP FOREIGN KEY FK_F06CAF700047D2');
        $this->addSql('ALTER TABLE ticket_tag DROP FOREIGN KEY FK_F06CAFBAD26311');
        $this->addSql('DROP TABLE ticket_tag');
        $this->addSql('DROP TABLE tag');
    }
}
