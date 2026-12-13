<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213230424 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Listings and their price points';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE listing (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, source VARCHAR(16) NOT NULL, external_id VARCHAR(255) NOT NULL, url CLOB NOT NULL, title VARCHAR(255) NOT NULL, price_eur INTEGER DEFAULT NULL, previous_price_eur INTEGER DEFAULT NULL, price_changed_at DATETIME DEFAULT NULL, area_m2 DOUBLE PRECISION DEFAULT NULL, rooms DOUBLE PRECISION DEFAULT NULL, floor DOUBLE PRECISION DEFAULT NULL, floor_to DOUBLE PRECISION DEFAULT NULL, lat DOUBLE PRECISION DEFAULT NULL, lon DOUBLE PRECISION DEFAULT NULL, location_precision VARCHAR(16) DEFAULT NULL, private_seller BOOLEAN NOT NULL, photo_url CLOB DEFAULT NULL, published_at DATETIME DEFAULT NULL, bumped_at DATETIME NOT NULL, first_seen_at DATETIME NOT NULL, last_seen_at DATETIME NOT NULL, place_id INTEGER NOT NULL, last_response_id INTEGER NOT NULL, CONSTRAINT listing_place FOREIGN KEY (place_id) REFERENCES source_place (id) NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT listing_last_response FOREIGN KEY (last_response_id) REFERENCES fetch_response (id) NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_CB0048D45F8A7F739F75D7B0 ON listing (source, external_id)');
        $this->addSql('CREATE INDEX IDX_CB0048D4DA6A219 ON listing (place_id)');
        $this->addSql('CREATE INDEX IDX_CB0048D4BBC5574C ON listing (last_response_id)');
        $this->addSql('CREATE TABLE price_point (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, seen_at DATETIME DEFAULT NULL, price_eur INTEGER NOT NULL, listing_id INTEGER NOT NULL, response_id INTEGER DEFAULT NULL, CONSTRAINT price_point_listing FOREIGN KEY (listing_id) REFERENCES listing (id) NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT price_point_response FOREIGN KEY (response_id) REFERENCES fetch_response (id) NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX IDX_9C6CFB44D4619D1A ON price_point (listing_id)');
        $this->addSql('CREATE INDEX IDX_9C6CFB44FBF32840 ON price_point (response_id)');
    }

    public function down(Schema $schema): void
    {
        // price_point first, because it references listing: https://github.com/doctrine/dbal/issues/7647
        $this->addSql('DROP TABLE price_point');
        $this->addSql('DROP TABLE listing');
    }
}
