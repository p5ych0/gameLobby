<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tools;

use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Storage\Isolation;

require dirname(__DIR__).'/vendor/autoload.php';

(new Isolation((new Connection())->open()))->initialize(file_get_contents(dirname(__DIR__).'/schema.sql'));
echo "Initialized an empty isolated PostgreSQL database.\n";
