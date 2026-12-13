<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213225652 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The response archive: fetch runs and their responses';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE fetch_run (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, to_page INTEGER DEFAULT NULL, finished_at DATETIME DEFAULT NULL, outcome VARCHAR(16) DEFAULT NULL, error CLOB DEFAULT NULL, newest_bumped_at DATETIME DEFAULT NULL, mode VARCHAR(16) NOT NULL, from_page INTEGER NOT NULL, started_at DATETIME NOT NULL, place_id INTEGER NOT NULL, CONSTRAINT fetch_run_place FOREIGN KEY (place_id) REFERENCES source_place (id) NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX IDX_52279539DA6A219 ON fetch_run (place_id)');
        $this->addSql('CREATE TABLE fetch_response (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, fetched_at DATETIME NOT NULL, parsed_at DATETIME DEFAULT NULL, parse_error CLOB DEFAULT NULL, purged_at DATETIME DEFAULT NULL, url CLOB NOT NULL, status INTEGER NOT NULL, headers CLOB NOT NULL, body_sha256 VARCHAR(64) NOT NULL, run_id INTEGER NOT NULL, CONSTRAINT fetch_response_run FOREIGN KEY (run_id) REFERENCES fetch_run (id) NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX IDX_6C80801684E3FEC4 ON fetch_response (run_id)');
    }

    public function down(Schema $schema): void
    {
        // fetch_response first, because it references fetch_run: https://github.com/doctrine/dbal/issues/7647
        $this->addSql('DROP TABLE fetch_response');
        $this->addSql('DROP TABLE fetch_run');
    }
}
