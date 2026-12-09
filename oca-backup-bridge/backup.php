<?php
/** Private, chain-aware store snapshots and offline recovery drills. */
namespace OCA\Bridge;

defined('ABSPATH') || exit;
require_once __DIR__ . '/database.php';

function backup_id_valid(string $id): bool {
    return (bool)preg_match('/\A[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}\z/D', $id);
}

function backup_private_dir(string $path): void {
    if (is_link($path) || (!is_dir($path) && !mkdir($path, 0700, true) && !is_dir($path))) {
        throw new \RuntimeException('Cannot create a private directory for Backup Bridge.');
    }
    if ((fileperms($path) & 0077) !== 0 || !is_writable($path)) {
        throw new \RuntimeException('Backup directory must be writable and accessible only to its owner (0700).');
    }
}

function backup_within(string $path, string $parent): bool {
    return $path === $parent || str_starts_with($path, rtrim($parent, '/') . '/');
}

function backup_storage(): string {
    $document_root = (string)($_SERVER['DOCUMENT_ROOT'] ?? '');
    if (!defined('OCA_BRIDGE_STORAGE') && ($document_root === '' || !is_dir($document_root) || realpath($document_root) === false)) {
        throw new \RuntimeException('The public document root is unknown. Define OCA_BRIDGE_STORAGE in wp-config.php as a dedicated private directory outside every web root and alias.');
    }
    $roots = [];
    foreach ([ABSPATH, WP_CONTENT_DIR, $_SERVER['DOCUMENT_ROOT'] ?? ''] as $candidate) {
        if ($candidate !== '' && ($real = realpath($candidate)) !== false) {
            $roots[] = wp_normalize_path($real);
        }
    }
    usort($roots, static fn($a, $b) => strlen($a) <=> strlen($b));
    $site = realpath(ABSPATH);
    $default = dirname($roots[0]) . '/oca-bridge-' . substr(hash('sha256', (string)$site), 0, 16);
    $raw = wp_normalize_path(defined('OCA_BRIDGE_STORAGE') ? (string)OCA_BRIDGE_STORAGE : $default);
    if (!str_starts_with($raw, '/') || preg_match('~(?:^|/)(?:\.|\.\.)(?:/|$)|[\x00-\x1f]~', $raw)) {
        throw new \RuntimeException('OCA_BRIDGE_STORAGE must be an absolute private filesystem path.');
    }
    $path = rtrim($raw, '/');
    if ($path === '') {
        throw new \RuntimeException('Refusing to use the root directory for backups.');
    }
    for ($cursor = $path; $cursor !== dirname($cursor); $cursor = dirname($cursor)) {
        if (is_link($cursor)) {
            throw new \RuntimeException('The private backup path must not use symbolic links.');
        }
    }
    foreach ($roots as $root) {
        if (backup_within($path, $root) || backup_within($root, $path)) {
            throw new \RuntimeException('Set OCA_BRIDGE_STORAGE to a dedicated private directory outside the site and document roots.');
        }
    }
    backup_private_dir($path);
    backup_private_dir($path . '/snapshots');
    backup_private_dir($path . '/recoveries');
    return $path;
}

function backup_lock(callable $work) {
    $lock = fopen(backup_storage() . '/operation.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        if ($lock) { fclose($lock); }
        throw new \RuntimeException('Another Backup Bridge operation is active. Retry after it completes.');
    }
    try {
        return $work();
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function backup_delete_tree(string $path): void {
    if (is_link($path) || is_file($path)) {
        if (!unlink($path)) { throw new \RuntimeException('Could not remove a private backup file.'); }
        return;
    }
    if (!is_dir($path)) { return; }
    foreach (new \FilesystemIterator($path, \FilesystemIterator::SKIP_DOTS) as $entry) {
        backup_delete_tree($entry->getPathname());
    }
    if (!rmdir($path)) { throw new \RuntimeException('Could not remove a private backup directory.'); }
}

function backup_sections(): array {
    return ['uploads','plugins','themes','content','config'];
}

function backup_path_valid(string $name): bool {
    if ($name === 'wp-config.php') { return true; }
    if (!str_starts_with($name, 'wp-content/') || strlen($name) > 4096 || preg_match('/[\x00-\x1f\x7f\\\\:]/', $name)) {
        return false;
    }
    foreach (explode('/', $name) as $component) {
        if ($component === '' || $component === '.' || $component === '..') { return false; }
    }
    return true;
}

function backup_omitted(string $dirname, string $parent): bool {
    $directory = strtolower($dirname);
    if (in_array($directory, ['.git','.svn'], true)) { return true; }
    // A plugins/.../Cache class directory is application code, not disposable cache data.
    return in_array($parent, ['wp-content','wp-content/uploads'], true)
        && in_array($directory, ['cache','upgrade','upgrade-temp-backup','oca-backup-bridge-private',
            'updraft','ai1wm-backups','wpvividbackups','backwpup','wflogs','litespeed','wc-logs'], true);
}

function backup_walk(string $physical, string $relative): \Generator {
    if (is_link($physical)) { return; }
    if (is_file($physical)) {
        if (!backup_path_valid($relative) || !is_readable($physical)) {
            throw new \RuntimeException('Cannot safely read a selected store file.');
        }
        yield $relative => $physical;
        return;
    }
    if (!is_dir($physical)) { return; }
    foreach (new \FilesystemIterator($physical, \FilesystemIterator::SKIP_DOTS) as $item) {
        if ($item->isLink() || ($item->isDir() && backup_omitted($item->getFilename(), $relative))) { continue; }
        yield from backup_walk($item->getPathname(), $relative . '/' . $item->getFilename());
    }
}

function backup_sources(array $sections): \Generator {
    $upload = wp_get_upload_dir();
    $dirs = ['uploads'=>$upload['basedir'], 'plugins'=>WP_PLUGIN_DIR, 'themes'=>get_theme_root()];
    $covered = array_map(static fn($v) => wp_normalize_path((string)realpath($v)), $dirs);
    foreach ($sections as $section) {
        if (isset($dirs[$section])) {
            $dir = $dirs[$section];
            if (is_link($dir)) { throw new \RuntimeException('Selected source directory is a symbolic link. Choose a physical source.'); }
            if (is_dir($dir) && backup_within(backup_storage(), wp_normalize_path(realpath($dir)))) {
                throw new \RuntimeException('A source directory contains the backup destination.');
            }
            yield from backup_walk($dir, 'wp-content/' . $section);
        } elseif ($section === 'config') {
            $path = ABSPATH . 'wp-config.php';
            if (!is_file($path) && !is_file(dirname(ABSPATH) . '/wp-settings.php')) {
                $path = dirname(ABSPATH) . '/wp-config.php';
            }
            if (!is_file($path) || is_link($path)) { throw new \RuntimeException('No regular wp-config.php was found.'); }
            yield from backup_walk($path, 'wp-config.php');
        } elseif ($section === 'content') {
            foreach (new \FilesystemIterator(WP_CONTENT_DIR, \FilesystemIterator::SKIP_DOTS) as $entry) {
                $name = $entry->getFilename();
                if ($entry->isLink() || backup_omitted($name, 'wp-content') || in_array($name, ['uploads','themes','plugins','debug.log'], true)
                    || in_array(wp_normalize_path((string)$entry->getRealPath()), $covered, true)) { continue; }
                yield from backup_walk($entry->getPathname(), 'wp-content/' . $name);
            }
        }
    }
}

function backup_manifest_raw(string $dir): array {
    $path = $dir . '/manifest.json';
    if (is_link($dir) || is_link($path) || !is_file($path)) {
        throw new \RuntimeException('Snapshot manifest is missing.');
    }
    $manifest = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($manifest) || ($manifest['format'] ?? 0) !== 1 || !backup_id_valid((string)($manifest['id'] ?? ''))) {
        throw new \RuntimeException('Unrecognized snapshot format or identifier.');
    }
    return $manifest;
}

function backup_summary(array $manifest): array {
    unset($manifest['index'], $manifest['changed_paths']);
    return $manifest;
}

function backup_list(): array {
    $base = backup_storage() . '/snapshots';
    $list = [];
    foreach (new \FilesystemIterator($base, \FilesystemIterator::SKIP_DOTS) as $item) {
        if ($item->isDir() && !$item->isLink() && backup_id_valid($item->getFilename())) {
            $m = backup_manifest_raw($item->getPathname());
            if ($m['id'] !== $item->getFilename()) { throw new \RuntimeException('Mismatched snapshot label.'); }
            $list[] = backup_summary($m);
        }
    }
    usort($list, static fn($a,$b) => strcmp($b['created'], $a['created']));
    return $list;
}

function backup_zip(string $path, int $mode): \ZipArchive {
    if (!class_exists(\ZipArchive::class)) { throw new \RuntimeException('Enable the PHP zip extension to create or open store backups.'); }
    $zip = new \ZipArchive();
    if ($zip->open($path, $mode) !== true) { throw new \RuntimeException('Unable to open the snapshot ZIP.'); }
    return $zip;
}

function backup_hashed_copy($input, $output = null): array {
    if (!$input) { throw new \RuntimeException('Missing snapshot data.'); }
    $hash = hash_init('sha256');
    $size = 0;
    try {
        while (!feof($input)) {
            $block = fread($input, 65536);
            if ($block === false || ($block === '' && !feof($input))) { throw new \RuntimeException('Snapshot read failed.'); }
            $size += strlen($block); hash_update($hash, $block);
            if ($output) { backup_write($output, $block); }
        }
    } finally {
        fclose($input);
    }
    return ['size'=>$size, 'sha256'=>hash_final($hash)];
}

function backup_json(array $data): string {
    return json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

function backup_valid_digest($hash): bool {
    return is_string($hash) && preg_match('/\A[a-f0-9]{64}\z/D', $hash) === 1;
}

function backup_validate_archive(string $id, string $dir, bool $deep = true): array {
    if (!backup_id_valid($id)) { throw new \RuntimeException('Invalid snapshot ID.'); }
    $m = backup_manifest_raw($dir);
    $archive = $dir . '/archive.zip';
    if ($m['id'] !== $id || !in_array($m['type'] ?? null, ['full','incremental'], true)
        || !is_array($m['index'] ?? null) || !is_array($m['changed_paths'] ?? null)
        || !is_array($m['sections'] ?? null) || array_diff($m['sections'], backup_sections())
        || !backup_valid_digest($m['origin'] ?? null) || !backup_valid_digest($m['archive_sha256'] ?? null)
        || !is_file($archive) || is_link($archive) || !hash_equals($m['archive_sha256'], hash_file('sha256', $archive))) {
        throw new \RuntimeException('Snapshot package failed its manifest or SHA-256 integrity check.');
    }
    if (($m['type'] === 'full' && ($m['parent'] ?? null) !== '') || ($m['type'] === 'incremental' && !backup_id_valid((string)($m['parent'] ?? '')))) {
        throw new \RuntimeException('Invalid snapshot ancestry.');
    }
    $zip = backup_zip($archive, \ZipArchive::RDONLY);
    try {
        $embedded = $m;
        unset($embedded['archive_sha256']);
        $inner = $zip->getFromName('_bridge/index.json', strlen(backup_json($embedded)) + 1);
        if (!is_string($inner) || !hash_equals(backup_json($embedded), $inner)) {
            throw new \RuntimeException('The external and internal snapshot manifests differ.');
        }
        $entries = [];
        foreach ($m['index'] as $name => $record) {
            if (!is_string($name) || !backup_path_valid($name) || !is_array($record)
                || !is_int($record['size'] ?? null) || $record['size'] < 0 || !backup_valid_digest($record['sha256'] ?? null)
                || !backup_id_valid((string)($record['source'] ?? ''))) { throw new \RuntimeException('Invalid file inventory.'); }
            if ($record['source'] === $id) { $entries[$name] = $record; }
            elseif ($m['type'] === 'full') { throw new \RuntimeException('Full snapshot depends on another copy.'); }
        }
        if ($m['changed_paths'] !== array_keys($entries) || count($m['index']) !== $m['files'] || count($entries) !== $m['changed']) {
            throw new \RuntimeException('Unexpected file set in the snapshot.');
        }
        if (!empty($m['database'])) {
            if (!is_array($m['sql'] ?? null) || !backup_valid_digest($m['sql']['sha256'] ?? null) || !is_int($m['sql']['size'] ?? null)) {
                throw new \RuntimeException('Invalid SQL backup metadata.');
            }
            $entries['database.sql'] = $m['sql'];
        }
        if ($zip->numFiles !== count($entries) + 1) { throw new \RuntimeException('Unexpected ZIP members.'); }
        foreach ($entries as $name => $expected) {
            $stat = $zip->statName($name);
            if (!$stat || $stat['size'] !== $expected['size']) { throw new \RuntimeException('A ZIP member has an unexpected length.'); }
            if (!$deep) { continue; }
            $actual = backup_hashed_copy($zip->getStream($name));
            if ($actual['size'] !== $expected['size'] || !hash_equals($expected['sha256'], $actual['sha256'])) {
                throw new \RuntimeException('A snapshot member failed verification.');
            }
        }
    } finally {
        $zip->close();
    }
    return $m;
}

/** Return oldest-to-newest manifests, checking ID links, scope and inherited file digests. */
function backup_chain(string $id, bool $deep = true): array {
    $base = backup_storage() . '/snapshots';
    $chain = [];
    while ($id !== '') {
        if (!backup_id_valid($id) || isset($chain[$id]) || count($chain) >= 100) {
            throw new \RuntimeException('The snapshot chain is invalid or too long.');
        }
        $m = backup_validate_archive($id, $base . '/' . $id, $deep);
        $chain[$id] = $m;
        $id = $m['parent'];
    }
    $chain = array_reverse($chain, true);
    $prev = null;
    foreach ($chain as $key => $m) {
        if ($prev && ($m['sections'] !== $prev['sections'] || $m['database'] !== $prev['database'] || $m['origin'] !== $prev['origin'])) {
            throw new \RuntimeException('Incompatible snapshot sections in chain.');
        }
        foreach ($m['index'] as $name => $record) {
            if ($record['source'] !== $key && ($prev['index'][$name] ?? null) !== $record) {
                throw new \RuntimeException('File metadata does not match the previous snapshot.');
            }
        }
        $prev = $m;
    }
    if (!$chain) { throw new \RuntimeException('No snapshot ID was provided.'); }
    return $chain;
}

function backup_verify(string $id): array {
    return backup_lock(static function() use ($id) {
        $chain = backup_chain($id);
        return backup_summary($chain[$id]) + ['verified'=>true, 'chain_length'=>count($chain)];
    });
}

function backup_prune(int $keep, string $origin): void {
    // Keep recovery points imported from a different site outside this site's rotation policy.
    $list = array_values(array_filter(backup_list(), static fn($m) => ($m['origin'] ?? '') === $origin));
    $by_id = array_column($list, null, 'id');
    $base = backup_storage() . '/snapshots';
    $cycles = [];
    // The most recent recovery point determines the age of its whole chain. This also handles imported forks.
    foreach ($list as $m) {
        $seen = [];
        $cursor = $m;
        while ($cursor['type'] === 'incremental' && isset($by_id[$cursor['parent']]) && !isset($seen[$cursor['id']])) {
            $seen[$cursor['id']] = true;
            $cursor = $by_id[$cursor['parent']];
        }
        if ($cursor['type'] === 'full') { $cycles[$cursor['id']][] = $m; }
    }
    foreach (array_slice($cycles, $keep) as $expired) {
        foreach ($expired as $m) {
            $source = $base . '/' . $m['id'];
            $retired = $base . '/.prune-' . $m['id'];
            if (rename($source, $retired)) { backup_delete_tree($retired); }
        }
    }
}

function backup_cleanup_incomplete(string $base): void {
    foreach (new \FilesystemIterator($base, \FilesystemIterator::SKIP_DOTS) as $entry) {
        if (preg_match('/\A\.(?:build|prune|recover)-[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}(?:-[a-f0-9]{12})?\z/', $entry->getFilename())
            && $entry->getMTime() < time()-DAY_IN_SECONDS) {
            backup_delete_tree($entry->getPathname());
        }
    }
}

function backup_create(array $settings = [], bool $force_full = false): array {
    if (is_multisite()) { throw new \RuntimeException('This edition supports single-site WordPress installations.'); }
    $sections = $settings['sections'] ?? ['uploads','plugins','themes','content'];
    if (!is_array($sections) || array_diff($sections, backup_sections())) { throw new \RuntimeException('Unsupported backup section.'); }
    $sections = array_values(array_unique($sections));
    sort($sections);
    $database = (bool)($settings['database'] ?? true);
    if (!$sections && !$database) { throw new \RuntimeException('Select at least one file section or the database.'); }
    $keep = max(1, min(30, (int)($settings['retention'] ?? 3)));
    $interval = max(1, min(30, (int)($settings['full_every'] ?? 7)));
    return backup_lock(static function() use ($sections, $database, $keep, $interval, $force_full) {
        $base = backup_storage() . '/snapshots';
        backup_cleanup_incomplete($base);
        $origin = hash('sha256', home_url('/') . '|' . realpath(ABSPATH) . '|' . $GLOBALS['wpdb']->prefix);
        $list = array_values(array_filter(backup_list(), static fn($m) => ($m['origin'] ?? '') === $origin));
        $prev = null;
        $reason = $force_full ? 'manual-full' : 'new-cycle';
        if (!$force_full && $list && $list[0]['sections'] === $sections && $list[0]['database'] === $database && $list[0]['depth'] < $interval-1) {
            try {
                $chain = backup_chain($list[0]['id'], false);
                $prev = $chain[$list[0]['id']];
                unset($chain);
                $reason = 'incremental';
            } catch (\Exception $e) {
                // Refuse to extend a damaged chain. A new complete copy protects later recovery points.
                $reason = 'previous-chain-invalid';
            }
        }
        $time = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $id = $time->format('Ymd\THis\Z') . '-' . bin2hex(random_bytes(6));
        $stage = $base . '/.build-' . $id;
        backup_private_dir($stage);
        $zip = null;
        try {
            $zip = backup_zip($stage . '/archive.zip', \ZipArchive::CREATE | \ZipArchive::EXCL);
            $index = [];
            $bytes = 0;
            foreach (backup_sources($sections) as $name => $source) {
                $record = backup_hashed_copy(fopen($source, 'rb'));
                $before = $prev['index'][$name] ?? null;
                if ($before && $before['sha256'] === $record['sha256'] && $before['size'] === $record['size']) {
                    $record['source'] = $before['source'];
                } else {
                    $record['source'] = $id;
                    if (!$zip->addFile($source, $name)) { throw new \RuntimeException('Could not package a changed store file.'); }
                }
                $index[$name] = $record;
                $bytes += $record['size'];
            }
            ksort($index, SORT_STRING);
            $changed = array_keys(array_filter($index, static fn($r) => $r['source'] === $id));
            $sql = null;
            if ($database) {
                $sql = backup_export_sql($stage . '/database.sql');
                if (!$zip->addFile($stage . '/database.sql', 'database.sql')) { throw new \RuntimeException('Could not package the SQL snapshot.'); }
            }
            $m = [
                'format'=>1, 'id'=>$id, 'origin'=>$origin, 'created'=>$time->format('Y-m-d\TH:i:s.u\Z'), 'type'=>$prev ? 'incremental' : 'full',
                'parent'=>$prev['id'] ?? '', 'depth'=>$prev ? $prev['depth']+1 : 0, 'reason'=>$reason, 'sections'=>$sections,
                'database'=>$database, 'sql'=>$sql, 'files'=>count($index), 'changed'=>count($changed),
                'deleted'=>count(array_diff_key($prev['index'] ?? [], $index)), 'bytes'=>$bytes,
                'index'=>$index, 'changed_paths'=>$changed,
            ];
            if (!$zip->addFromString('_bridge/index.json', backup_json($m))) { throw new \RuntimeException('Cannot write the archive manifest.'); }
            $closed = $zip->close();
            $zip = null;
            if (!$closed) { throw new \RuntimeException('Could not finalize the ZIP. A source may have moved or disk space may be exhausted.'); }
            if ($database && !unlink($stage . '/database.sql')) { throw new \RuntimeException('Could not remove temporary SQL data.'); }
            $m['archive_sha256'] = hash_file('sha256', $stage . '/archive.zip');
            $json = backup_json($m);
            if (file_put_contents($stage . '/manifest.json', $json) !== strlen($json)) { throw new \RuntimeException('Manifest write failed.'); }
            // ZipArchive reads file contents on close. Reject sources that changed after they were fingerprinted.
            backup_validate_archive($id, $stage);
            if ($database && function_exists(__NAMESPACE__ . '\\restore_db_stamp')) { restore_db_stamp($stage, $m); }
            if (!rename($stage, $base . '/' . $id)) { throw new \RuntimeException('Could not publish the completed snapshot.'); }
        } finally {
            if ($zip instanceof \ZipArchive) { @$zip->close(); }
            if (is_dir($stage)) { backup_delete_tree($stage); }
        }
        // A cleanup problem must not report a successfully committed backup as missing.
        $summary = backup_summary($m);
        try { backup_prune($keep, $origin); }
        catch (\Throwable $e) { $summary['retention_warning'] = 'The snapshot is saved. Inspect the private storage before the next cleanup.'; }
        return $summary;
    });
}

function backup_restore_entry(\ZipArchive $zip, string $name, string $stage, array $expected): void {
    $dest = $stage . '/' . $name;
    if (!is_dir(dirname($dest)) && !mkdir(dirname($dest), 0700, true) && !is_dir(dirname($dest))) {
        throw new \RuntimeException('Could not create the recovery directory tree.');
    }
    $output = fopen($dest, 'xb');
    if (!$output) { throw new \RuntimeException('Could not create a new recovery file.'); }
    try {
        $actual = backup_hashed_copy($zip->getStream($name), $output);
        if ($actual['size'] !== $expected['size'] || !hash_equals($expected['sha256'], $actual['sha256'])) {
            throw new \RuntimeException('The restored file failed verification.');
        }
    } finally { fclose($output); }
    chmod($dest, 0600);
}

function backup_recover(string $id): array {
    return backup_lock(static function() use ($id) {
        $chain = backup_chain($id);
        $target = $chain[$id];
        $root = backup_storage();
        $base = $root . '/recoveries';
        backup_cleanup_incomplete($base);
        $name = $id . '-' . bin2hex(random_bytes(6));
        $stage = $base . '/.recover-' . $name;
        backup_private_dir($stage);
        try {
            $grouped = [];
            foreach ($target['index'] as $file => $record) { $grouped[$record['source']][$file] = $record; }
            if ($target['database']) { $grouped[$id]['database.sql'] = $target['sql']; }
            foreach ($grouped as $source => $files) {
                if (!isset($chain[$source])) { throw new \RuntimeException('Payload source was not in the verified chain.'); }
                $zip = backup_zip($root . '/snapshots/' . $source . '/archive.zip', \ZipArchive::RDONLY);
                try {
                    foreach ($files as $file => $record) { backup_restore_entry($zip, $file, $stage, $record); }
                } finally { $zip->close(); }
            }
            $final = $base . '/' . $name;
            if (!rename($stage, $final)) { throw new \RuntimeException('Could not finalize the private recovery drill.'); }
            return backup_summary($target) + ['path'=>$final, 'verified'=>true, 'chain_length'=>count($chain)];
        } finally {
            if (is_dir($stage)) { backup_delete_tree($stage); }
        }
    });
}
