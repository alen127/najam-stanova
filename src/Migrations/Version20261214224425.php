<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214224425 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Listing details, detail claims, the listing of a detail response and the first response of a listing';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE detail_claim (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, source VARCHAR(16) NOT NULL, external_id VARCHAR(255) NOT NULL, run_id INTEGER NOT NULL, CONSTRAINT detail_claim_run FOREIGN KEY (run_id) REFERENCES fetch_run (id) NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_DA99157E5F8A7F739F75D7B0 ON detail_claim (source, external_id)');
        $this->addSql('CREATE INDEX IDX_DA99157E84E3FEC4 ON detail_claim (run_id)');
        $this->addSql('CREATE TABLE listing_detail (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, rooms DOUBLE PRECISION DEFAULT NULL, floor DOUBLE PRECISION DEFAULT NULL, floor_to DOUBLE PRECISION DEFAULT NULL, lat DOUBLE PRECISION DEFAULT NULL, lon DOUBLE PRECISION DEFAULT NULL, location_precision VARCHAR(16) DEFAULT NULL, published_at DATETIME DEFAULT NULL, gone BOOLEAN NOT NULL, description CLOB DEFAULT NULL, photos CLOB NOT NULL, attributes CLOB NOT NULL, listing_id INTEGER NOT NULL, response_id INTEGER NOT NULL, CONSTRAINT listing_detail_listing FOREIGN KEY (listing_id) REFERENCES listing (id) NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT listing_detail_response FOREIGN KEY (response_id) REFERENCES fetch_response (id) NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_CAFE5E40D4619D1A ON listing_detail (listing_id)');
        $this->addSql('CREATE INDEX IDX_CAFE5E40FBF32840 ON listing_detail (response_id)');
        $this->addSql('ALTER TABLE fetch_response ADD COLUMN detail_of VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE listing ADD COLUMN first_response_id INTEGER DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE detail_claim');
        $this->addSql('DROP TABLE listing_detail');
        // DBAL drops a column by rebuilding the table, and with the foreign keys on, DROP TABLE fails for a table that
        // other rows reference (docs/architecture.md, SQLite). A column without an index or a key drops in place.
        $this->addSql('ALTER TABLE fetch_response DROP COLUMN detail_of');
        $this->addSql('ALTER TABLE listing DROP COLUMN first_response_id');
    }
}
