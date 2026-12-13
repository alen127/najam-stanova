<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213225201 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Locations and the places of the sites';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE location (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, kind VARCHAR(16) NOT NULL, name VARCHAR(255) NOT NULL, ref VARCHAR(255) NOT NULL, parent_id INTEGER DEFAULT NULL, CONSTRAINT location_parent FOREIGN KEY (parent_id) REFERENCES location (id) NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_5E9E89CB146F3EA3 ON location (ref)');
        $this->addSql('CREATE INDEX IDX_5E9E89CB727ACA70 ON location (parent_id)');
        $this->addSql('CREATE TABLE source_place (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, mapped BOOLEAN NOT NULL, source VARCHAR(16) NOT NULL, external_id VARCHAR(255) DEFAULT NULL, name VARCHAR(255) NOT NULL, watched BOOLEAN NOT NULL, location_id INTEGER NOT NULL, parent_id INTEGER DEFAULT NULL, CONSTRAINT source_place_location FOREIGN KEY (location_id) REFERENCES location (id) NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT source_place_parent FOREIGN KEY (parent_id) REFERENCES source_place (id) NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_ED1588F25F8A7F739F75D7B0 ON source_place (source, external_id)');
        $this->addSql('CREATE INDEX IDX_ED1588F264D218E ON source_place (location_id)');
        $this->addSql('CREATE INDEX IDX_ED1588F2727ACA70 ON source_place (parent_id)');
    }

    public function down(Schema $schema): void
    {
        // source_place first, because it references location: https://github.com/doctrine/dbal/issues/7647
        $this->addSql('DROP TABLE source_place');
        $this->addSql('DROP TABLE location');
    }
}
