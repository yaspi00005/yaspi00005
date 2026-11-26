<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261126090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Colis : camion qui a ramassé le colis';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE colis ADD camion_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE colis ADD CONSTRAINT FK_470BDFF93A706D3 FOREIGN KEY (camion_id) REFERENCES camion (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_470BDFF93A706D3 ON colis (camion_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE colis DROP FOREIGN KEY FK_470BDFF93A706D3');
        $this->addSql('DROP INDEX IDX_470BDFF93A706D3 ON colis');
        $this->addSql('ALTER TABLE colis DROP camion_id');
    }
}
