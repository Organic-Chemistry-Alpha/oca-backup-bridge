<?php
/** WP-CLI-only import of a verified Bridge export into a separate empty staging database. */
namespace OCA\Bridge;

defined('ABSPATH') || exit;

function restore_db_signature(array $manifest): string {
    $payload = $manifest['id'] . '|' . $manifest['origin'] . '|' . $manifest['sql']['sha256'];
    return hash_hmac('sha256', $payload, wp_salt('auth'));
}

/** Only the local creator writes this marker; the off-site transport never downloads it. */
function restore_db_stamp(string $stage, array $manifest): void {
    $path = $stage . '/local-sql.proof';
    $sig = restore_db_signature($manifest);
    if (file_put_contents($path, $sig) !== strlen($sig)) {
        throw new \RuntimeException('Unable to write the local database recovery proof.');
    }
    chmod($path, 0600);
}

function restore_db_setting(string $field): string {
    $name = 'OCA_BRIDGE_RESTORE_' . $field;
    return defined($name) ? (string)constant($name) : (string)getenv($name);
}

function restore_db_connect(): \mysqli {
    $name = restore_db_setting('NAME');
    $user = restore_db_setting('USER');
    $password = restore_db_setting('PASSWORD');
    $port = restore_db_setting('PORT');
    $socket = restore_db_setting('SOCKET');
    if (!preg_match('/\A[A-Za-z0-9_]{1,64}\z/', $name) || !preg_match('/\A[A-Za-z0-9_]{1,32}\z/', $user)
        || $password === '' || in_array(strtolower($name), [strtolower(DB_NAME),'mysql','information_schema','performance_schema','sys'], true)
        || in_array(strtolower($user), [strtolower(DB_USER),'root'], true)) {
        throw new \RuntimeException('Configure a separate staging database, dedicated recovery user and password on the server.');
    }
    if (($socket !== '' && (!str_starts_with($socket, '/') || !file_exists($socket)))
        || ($port !== '' && (!ctype_digit($port) || (int)$port < 1 || (int)$port > 65535))) {
        throw new \RuntimeException('Invalid local recovery socket or port.');
    }
    if (!extension_loaded('mysqli')) { throw new \RuntimeException('Recovery needs the mysqli extension.'); }
    $db = mysqli_init();
    if (!$db) { throw new \RuntimeException('Cannot initialize the recovery connection.'); }
    try {
        $db->options(MYSQLI_OPT_CONNECT_TIMEOUT, 10);
        $db->options(MYSQLI_OPT_LOCAL_INFILE, 0);
        if (!@$db->real_connect($socket === '' ? '127.0.0.1' : 'localhost', $user, $password, $name, $port === '' ? 3306 : (int)$port, $socket ?: null)) {
            throw new \RuntimeException('Cannot connect to the isolated recovery database.');
        }
        $info = $db->query('SELECT DATABASE(), SUBSTRING_INDEX(CURRENT_USER(),\'@\',1)');
        if (!$info || $info->fetch_row() !== [$name, $user]) {
            throw new \RuntimeException('The actual recovery database or authenticated user differs from its configured identity.');
        }
        $grants = $db->query('SHOW GRANTS');
        if (!$grants) { throw new \RuntimeException('Cannot inspect the rights of the recovery account.'); }
        $allowed = ['SELECT','CREATE','INSERT','REFERENCES'];
        $active = [];
        while ($row = $grants->fetch_row()) {
            $grant = $row[0];
            if (stripos($grant, 'WITH GRANT OPTION') !== false) {
                throw new \RuntimeException('The recovery account must have no grant option.');
            }
            if (preg_match('/^GRANT USAGE ON \*\.\* TO /i', $grant)) { continue; }
            if (!preg_match('/^GRANT ([A-Z, ]+) ON `([a-zA-Z0-9_\\\\]+)`\.\* TO /', $grant, $parts)
                || str_replace('\\_', '', $parts[2]) !== str_replace('_', '', $name)
                || str_replace('\\_', '_', $parts[2]) !== $name) {
                throw new \RuntimeException('Recovery requires direct grants scoped solely to the exact staging database. Escape underscores in schema grants.');
            }
            foreach (explode(', ', $parts[1]) as $privilege) {
                if (!in_array($privilege, $allowed, true)) { throw new \RuntimeException('Unexpected privilege on the recovery account.'); }
                $active[$privilege] = true;
            }
        }
        if (array_diff(['CREATE','INSERT','SELECT'], array_keys($active))) {
            throw new \RuntimeException('Grant CREATE, SELECT and INSERT on the dedicated staging database.');
        }
        return $db;
    } catch (\Throwable $error) {
        $db->close();
        if ($error instanceof \mysqli_sql_exception) { throw new \RuntimeException('Staging connection or authorization failed (MySQL ' . (int)$error->getCode() . ').'); }
        throw $error;
    }
}

/** Accept only the fixed grammar emitted by backup_export_sql. No shell, SQL script client, or multi_query. */
function restore_db_walk_sql($stream, ?\mysqli $db): array {
    $seen = [];
    $current = '';
    $rows = 0;
    $ddl = '';
    $limit = 64 * 1024 * 1024;
    $exec = static function(string $sql) use ($db): void {
        if ($db && !$db->query($sql)) { throw new \RuntimeException('MySQL refused a staging statement.'); }
    };
    $prefix = [
        '-- OCA Backup Bridge. Import into an empty database.',
        'SET NAMES utf8mb4;',
        'SET FOREIGN_KEY_CHECKS=0;',
        "SET SESSION sql_mode='NO_AUTO_VALUE_ON_ZERO';",
        "SET SESSION time_zone='+00:00';",
    ];
    rewind($stream);
    foreach ($prefix as $n => $expected) {
        if (rtrim((string)fgets($stream, 1024), "\r\n") !== $expected) { throw new \RuntimeException('Unexpected SQL export header.'); }
        if ($n) { $exec($expected); }
    }
    while (($raw = fgets($stream, $limit + 1)) !== false) {
        if (!str_ends_with($raw, "\n") || strlen($raw) >= $limit) {
            throw new \RuntimeException('Unsupported incomplete or oversized SQL statement.');
        }
        $line = rtrim($raw, "\r\n");
        if ($ddl !== '') {
            if (str_contains($line, ';') && !preg_match('/^\) ENGINE=InnoDB\b[^;]*;$/iD', $line)) {
                throw new \RuntimeException('Unsupported recovery DDL. Review the export manually in an isolated environment.');
            }
            if (strlen($ddl) + strlen($line) > 1024 * 1024 || preg_match('~(?:/\*|\*/|\b(?:TABLESPACE|DIRECTORY|CONNECTION|UNION|SELECT)\b)~i', $line)) {
                throw new \RuntimeException('This table schema requires a manual isolated import.');
            }
            $ddl .= "\n" . $line;
            if (str_ends_with($line, ';')) {
                $exec($ddl);
                $ddl = '';
            }
            continue;
        }
        if (preg_match('/^CREATE TABLE `([A-Za-z0-9_]+)` \($/D', $line, $match)) {
            $current = $match[1];
            if (isset($seen[$current])) { throw new \RuntimeException('Duplicate SQL table definition.'); }
            $seen[$current] = true;
            $ddl = $line;
            continue;
        }
        if ($line === 'SET FOREIGN_KEY_CHECKS=1;' && $seen && fgetc($stream) === false) {
            $exec($line);
            return ['tables'=>count($seen), 'rows'=>$rows];
        }
        if ($current === '' || !str_starts_with($line, "INSERT INTO `$current` (") || !str_ends_with($line, ');')) {
            throw new \RuntimeException('Unexpected statement in the staged SQL export.');
        }
        $start = strlen("INSERT INTO `$current` (");
        $values_at = strpos($line, ') VALUES (', $start);
        if ($values_at === false) { throw new \RuntimeException('Unsupported SQL row format.'); }
        $columns = substr($line, $start, $values_at - $start);
        if (!preg_match('/^\x60[A-Za-z0-9_]+\x60(?:,\x60[A-Za-z0-9_]+\x60)*$/D', $columns)) {
            throw new \RuntimeException('Unsupported exported column identifier.');
        }
        $values = explode(',', substr($line, $values_at + 10, -2));
        if (count($values) !== substr_count($columns, ',') + 1) { throw new \RuntimeException('SQL row width mismatch.'); }
        foreach ($values as $value) {
            if ($value === 'NULL') { continue; }
            if (!str_starts_with($value, "UNHEX('") || !str_ends_with($value, "')")) {
                throw new \RuntimeException('Unexpected SQL data expression.');
            }
            $hex = substr($value, 7, -2);
            if (strlen($hex) % 2 || ($hex !== '' && !ctype_xdigit($hex))) { throw new \RuntimeException('Invalid binary SQL value.'); }
        }
        $exec($line);
        ++$rows;
        if ($db && $rows % 500 === 0 && !$db->commit()) { throw new \RuntimeException('Staging batch commit failed.'); }
    }
    throw new \RuntimeException('Incomplete SQL export.');
}

function restore_database(string $id): array {
    if (PHP_SAPI !== 'cli' || !backup_id_valid($id)) { throw new \RuntimeException('Staging database recovery requires CLI and a valid snapshot ID.'); }
    $manifest = backup_manifest_raw(backup_storage() . '/snapshots/' . $id);
    if (empty($manifest['database']) || !backup_valid_digest($manifest['sql']['sha256'] ?? '')) {
        throw new \RuntimeException('The selected snapshot contains no verified SQL export.');
    }
    $digest = $manifest['sql']['sha256'];
    $marker = backup_storage() . '/snapshots/' . $id . '/local-sql.proof';
    $local = is_file($marker) && !is_link($marker) && hash_equals(restore_db_signature($manifest), (string)file_get_contents($marker));
    $pinned = restore_db_setting('SQL_SHA256');
    if (!$local && (!backup_valid_digest($pinned) || !hash_equals($pinned, $digest))) {
        throw new \RuntimeException('A local creation proof or independently preserved SQL SHA-256 pinned on the server is required.');
    }
    $db = restore_db_connect();
    $stream = null;
    $recovery = [];
    $writes = false;
    try {
        $lockname = 'oca-restore-' . substr(hash('sha256', strtolower(restore_db_setting('NAME'))), 0, 42);
        $locked = $db->query("SELECT GET_LOCK('$lockname',0)");
        if (!$locked || (int)$locked->fetch_row()[0] !== 1) { throw new \RuntimeException('Another staging recovery is active.'); }
        $objects = $db->query('SHOW FULL TABLES');
        if (!$objects || $objects->num_rows !== 0) { throw new \RuntimeException('Staging database must be empty. Choose a new database.'); }
        $recovery = backup_recover($id);
        $sql = $recovery['path'] . '/database.sql';
        if (!hash_equals($digest, hash_file('sha256', $sql))) { throw new \RuntimeException('SQL digest mismatch after private extraction.'); }
        $stream = fopen($sql, 'rb');
        if (!$stream) { throw new \RuntimeException('Unable to open the private SQL export.'); }
        $counts = restore_db_walk_sql($stream, null);
        if ($counts['tables'] !== $manifest['sql']['tables'] || $counts['rows'] !== $manifest['sql']['rows']) {
            throw new \RuntimeException('SQL totals differ from the snapshot manifest.');
        }
        if (!$db->autocommit(false)) { throw new \RuntimeException('Could not start staging import transactions.'); }
        $writes = true;
        $actual = restore_db_walk_sql($stream, $db);
        if ($actual !== $counts) { throw new \RuntimeException('Staging SQL totals changed during import.'); }
        if (!$db->commit()) { throw new \RuntimeException('Final staging commit failed.'); }
        return ['id'=>$id, 'database'=>restore_db_setting('NAME'), 'path'=>$recovery['path']] + $actual;
    } catch (\Throwable $error) {
        $detail = $error instanceof \mysqli_sql_exception ? 'MySQL error ' . (int)$error->getCode() . '.' : $error->getMessage();
        throw new \RuntimeException(($writes ? 'Staging database may be partially populated. Use a fresh empty target. ' : '') . $detail);
    } finally {
        if (is_resource($stream)) { fclose($stream); }
        $db->close(); // Connection teardown releases the staging-only advisory lock.
    }
}

if (defined('WP_CLI') && WP_CLI) {
    \WP_CLI::add_command('oca-bridge restore-db', static function ($args) {
        try {
            \WP_CLI::line(wp_json_encode(restore_database((string)($args[0] ?? '')), JSON_UNESCAPED_SLASHES));
        } catch (\Throwable $error) { \WP_CLI::error($error->getMessage()); }
    });
}
