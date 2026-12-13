<?php

use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__).'/.env');

if ($_SERVER['APP_DEBUG']) {
    umask(0000);
}

// The folder of the SQLite file (DATABASE_URL). The container mounts a volume there; a fresh checkout has none.
is_dir(dirname(__DIR__).'/var/data') || mkdir(dirname(__DIR__).'/var/data', recursive: true);
