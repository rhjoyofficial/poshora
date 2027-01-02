<?php

namespace App\Support;

use Illuminate\Database\Connectors\PostgresConnector;
use PDO;

/**
 * A new connection for every page costs more than the questions of most pages. So the website keeps
 * them open. A kept one still knows the shop and the person of the page before, and would show their
 * rows. Here, before anybody can ask anything, it forgets all of that.
 */
final class KeptConnector extends PostgresConnector
{
    /**
     * @param  string  $dsn
     * @param  array<string, mixed>  $config
     * @param  array<int, mixed>  $options
     */
    public function createConnection($dsn, array $config, array $options): PDO
    {
        $connection = parent::createConnection($dsn, $config, $options);
        if ($options[PDO::ATTR_PERSISTENT] ?? false) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            $connection->exec('RESET ALL; DEALLOCATE ALL; SELECT pg_advisory_unlock_all()');
        }

        return $connection;
    }
}
