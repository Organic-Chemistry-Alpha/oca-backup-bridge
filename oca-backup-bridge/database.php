<?php
/** Consistent, binary-safe logical export of this store's prefixed InnoDB tables. */
namespace OCA\Bridge;

defined('ABSPATH') || exit;

function backup_sql_identifier(string $name): string {
    return '`' . str_replace('`', '``', $name) . '`';
}

function backup_write($file, string $bytes): void {
    $len = strlen($bytes);
    $offset = 0;
    while ($offset < $len) {
        $written = fwrite($file, substr($bytes, $offset));
        if (!$written) {
            throw new \RuntimeException('Could not write private backup data. Check free disk space.');
        }
        $offset += $written;
    }
}

function backup_export_sql(string $target): array {
    global $wpdb;
    if (!extension_loaded('mysqli') || !($wpdb->dbh instanceof \mysqli)) {
        throw new \RuntimeException('The SQL module requires WordPress on MySQL or MariaDB with mysqli and InnoDB.');
    }

    // An independent connection keeps the snapshot transaction separate from WordPress callbacks.
    $host = $wpdb->parse_db_host(DB_HOST);
    if (!$host) {
        throw new \RuntimeException('Unsupported database host configuration.');
    }
    [$hostname, $port, $socket, $ipv6] = $host;
    if ($ipv6 && extension_loaded('mysqlnd')) {
        $hostname = '[' . $hostname . ']';
    }
    $db = mysqli_init();
    if (!$db) {
        throw new \RuntimeException('Unable to initialize the SQL connection.');
    }
    $file = fopen($target, 'xb');
    if (!$file) {
        throw new \RuntimeException('Cannot write the SQL snapshot.');
    }
    $prefix = (string) $wpdb->prefix;
    if ($prefix === '') {
        fclose($file);
        throw new \RuntimeException('An explicit WordPress table prefix is required.');
    }
    $tables = [];
    $rows = 0;
    try {
        $db->options(MYSQLI_OPT_CONNECT_TIMEOUT, 10);
        if (!@$db->real_connect($hostname, DB_USER, DB_PASSWORD, DB_NAME, $port, $socket, defined('MYSQL_CLIENT_FLAGS') ? MYSQL_CLIENT_FLAGS : 0)) {
            throw new \RuntimeException('Unable to connect for a consistent SQL snapshot.');
        }
        $query = static function (string $sql, int $mode = MYSQLI_STORE_RESULT) use ($db) {
            $result = $db->query($sql, $mode);
            if ($result === false) {
                throw new \RuntimeException('MySQL rejected a backup query.');
            }
            return $result;
        };
        $db->set_charset('utf8mb4');
        $query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $query('START TRANSACTION WITH CONSISTENT SNAPSHOT');
        $catalog = $query('SELECT TABLE_NAME, TABLE_TYPE, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME');
        while ($table = $catalog->fetch_row()) {
            if (!str_starts_with($table[0], $prefix)) {
                continue;
            }
            if ($table[1] !== 'BASE TABLE' || strcasecmp((string)$table[2], 'InnoDB') !== 0) {
                throw new \RuntimeException('The selected database includes a view or non-InnoDB table; a consistent dump requires InnoDB base tables.');
            }
            $tables[] = $table[0];
        }
        $catalog->free();
        if (!$tables) {
            throw new \RuntimeException('No prefixed WordPress tables were found.');
        }
        $triggers = $query('SHOW TRIGGERS');
        while ($row = $triggers->fetch_assoc()) {
            if (in_array($row['Table'], $tables, true)) {
                throw new \RuntimeException('Custom database triggers require a host-level SQL export.');
            }
        }
        $triggers->free();
        foreach ($tables as $table) {
            // Hold metadata locks so later DDL cannot change a table during this transaction.
            $metadata = $query('SELECT 1 FROM ' . backup_sql_identifier($table) . ' LIMIT 0');
            $metadata->free();
        }
        $query('SET SESSION character_set_results=binary');
        $query("SET SESSION time_zone='+00:00'");
        backup_write($file, "-- OCA Backup Bridge. Import into an empty database.\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SESSION sql_mode='NO_AUTO_VALUE_ON_ZERO';\nSET SESSION time_zone='+00:00';\n");
        foreach ($tables as $table) {
            $ident = backup_sql_identifier($table);
            $schema = $query("SHOW CREATE TABLE $ident");
            $ddl = $schema->fetch_row()[1];
            $schema->free();
            backup_write($file, $ddl . ";\n");
            $fields = $query("SHOW FULL COLUMNS FROM $ident");
            $names = [];
            while ($col = $fields->fetch_assoc()) {
                if (!preg_match('/\b(?:STORED|VIRTUAL) GENERATED\b/i', $col['Extra'])) {
                    $names[] = backup_sql_identifier($col['Field']);
                }
            }
            $fields->free();
            if (!$names) {
                throw new \RuntimeException('Unsupported table without writable columns.');
            }
            $cols = implode(',', $names);
            $data = $query("SELECT $cols FROM $ident", MYSQLI_USE_RESULT);
            while ($row = $data->fetch_row()) {
                $values = array_map(static fn($v) => $v === null ? 'NULL' : "UNHEX('" . bin2hex((string)$v) . "')", $row);
                backup_write($file, "INSERT INTO $ident ($cols) VALUES (" . implode(',', $values) . ");\n");
                ++$rows;
            }
            $data->free();
        }
        backup_write($file, "SET FOREIGN_KEY_CHECKS=1;\n");
        $query('COMMIT');
    } catch (\mysqli_sql_exception $e) {
        throw new \RuntimeException('Database export failed (MySQL error ' . (int)$e->getCode() . '). Check privileges, available storage, and the database engine.');
    } finally {
        fclose($file);
        $db->close();
    }
    return ['size' => filesize($target), 'sha256' => hash_file('sha256', $target), 'tables' => count($tables), 'rows' => $rows];
}
