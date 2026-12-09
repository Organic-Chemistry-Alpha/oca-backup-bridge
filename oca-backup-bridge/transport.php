<?php
/** Private, authenticated off-site storage for complete Bridge recovery chains. */
namespace OCA\Bridge;

defined('ABSPATH') || exit;

function transport_setting(string $name): string {
    $constant = 'OCA_BRIDGE_REMOTE_' . $name;
    return defined($constant) ? (string) constant($constant) : '';
}

function transport_config(): array {
    $url = rtrim(transport_setting('URL'), '/');
    $parts = parse_url($url);
    $mode = $parts['scheme'] ?? '';
    $user = transport_setting('USER');
    $password = transport_setting('PASSWORD');
    $key = transport_setting('KEY');
    if (!is_array($parts) || !in_array($mode, ['https', 'ftps', 'ftp+tls'], true)
        || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
        || isset($parts['fragment']) || isset($parts['query']) || preg_match('/[\x00-\x20\x7f\\\\]/', $url)
        || $user === '' || $password === '' || !preg_match('/\A[0-9a-f]{64}\z/i', $key)) {
        throw new \RuntimeException('Configure a private HTTPS/FTPS folder, credentials and a separate 64-hex transport key on the server.');
    }
    if (!function_exists('curl_init')) {
        throw new \RuntimeException('The PHP cURL extension is required for off-site storage.');
    }
    $required_protocol = $mode === 'ftp+tls' ? 'ftp' : $mode;
    $features = curl_version();
    if (!(($features['features'] ?? 0) & CURL_VERSION_SSL) || !in_array($required_protocol, $features['protocols'] ?? [], true)) {
        throw new \RuntimeException('The PHP cURL build lacks the required TLS transport protocol.');
    }
    $ca = transport_setting('CA');
    if ($ca !== '' && (!str_starts_with($ca, DIRECTORY_SEPARATOR) || !is_readable($ca) || !is_file($ca))) {
        throw new \RuntimeException('The configured remote CA bundle is unavailable.');
    }
    return [
        'url' => $mode === 'ftp+tls' ? 'ftp://' . substr($url, 10) : $url,
        'mode' => $mode, 'user' => $user, 'password' => $password, 'key' => hex2bin($key), 'ca' => $ca,
    ];
}

function transport_enabled(): bool {
    try {
        transport_config();
        return true;
    } catch (\RuntimeException $error) {
        return false;
    }
}

function transport_check_id(string $id): void {
    if (!preg_match('/\A[0-9]{8}T[0-9]{6}Z-[0-9a-f]{12}\z/', $id)) {
        throw new \RuntimeException('Invalid Bridge snapshot ID.');
    }
}

/** Transfer one private, flat, generated object. GETs have a hard byte limit. */
function transport_request(array $config, string $object, $stream, bool $upload, int $size, bool $allow_missing = false): bool {
    if (!preg_match('/\A[a-zA-Z0-9._-]{1,160}\z/', $object) || $size < 0) {
        throw new \RuntimeException('Invalid remote object.');
    }
    $http = $config['mode'] === 'https';
    $curl = curl_init($config['url'] . '/' . rawurlencode($object));
    if ($curl === false) {
        throw new \RuntimeException('Could not initialize the transfer.');
    }
    $protocol = ['https' => CURLPROTO_HTTPS, 'ftps' => CURLPROTO_FTPS, 'ftp+tls' => CURLPROTO_FTP][$config['mode']];
    $count = 0;
    $options = [
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2, CURLOPT_USERNAME => $config['user'], CURLOPT_PASSWORD => $config['password'],
        CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 900, CURLOPT_LOW_SPEED_TIME => 60, CURLOPT_LOW_SPEED_LIMIT => 512,
        CURLOPT_FAILONERROR => true, CURLOPT_NOSIGNAL => true, CURLOPT_HEADER => false,
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use ($stream, $upload, $size, &$count): int {
            if ($upload) {
                return strlen($chunk); // Never echo a remote response into the administrator's page.
            }
            $length = strlen($chunk);
            if ($length > $size - $count) {
                return 0;
            }
            $written = fwrite($stream, $chunk);
            $count += (int) $written;
            return (int) $written;
        },
    ];
    if (defined('CURLOPT_PROTOCOLS_STR')) {
        $options[CURLOPT_PROTOCOLS_STR] = $config['mode'] === 'ftp+tls' ? 'ftp' : $config['mode'];
    } else {
        $options[CURLOPT_PROTOCOLS] = $protocol;
    }
    if ($config['ca'] !== '') {
        $options[CURLOPT_CAINFO] = $config['ca'];
    }
    if ($http) {
        $options[CURLOPT_HTTPAUTH] = CURLAUTH_BASIC;
    } else {
        $options[CURLOPT_USE_SSL] = CURLUSESSL_ALL; // Require TLS on both FTP channels.
        if (defined('CURLOPT_FTP_SKIP_PASV_IP')) {
            $options[CURLOPT_FTP_SKIP_PASV_IP] = true;
        }
    }
    if ($upload) {
        $options[CURLOPT_UPLOAD] = true;
        $options[CURLOPT_INFILE] = $stream;
        $options[CURLOPT_INFILESIZE] = $size;
        if ($http) {
            $options[CURLOPT_HTTPHEADER] = ['Content-Type: application/octet-stream'];
        }
    }
    if (!curl_setopt_array($curl, $options)) {
        throw new \RuntimeException('The PHP cURL build cannot enable the required transfer settings.');
    }
    $ok = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $code = curl_errno($curl);
    unset($curl);
    if ($allow_missing && !$upload && (($http && $status === 404) || (!$http && $status === 550 && in_array($code, [19, 78], true)))) {
        return false;
    }
    if ($ok === false || ($http && ($status < 200 || $status >= 300))) {
        throw new \RuntimeException(sprintf('Storage transfer failed (status %d, cURL %d).', $status, $code));
    }
    return true;
}

function transport_receipt(array $config, array $metadata): string {
    $payload = json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    return json_encode(['payload' => base64_encode($payload), 'mac' => hash_hmac('sha256', $payload, $config['key'])], JSON_THROW_ON_ERROR);
}

function transport_read_receipt(array $config, string $id, bool $allow_missing = false): ?array {
    transport_check_id($id);
    $file = fopen('php://temp', 'w+b');
    try {
        if (!transport_request($config, $id . '.receipt', $file, false, 8192, $allow_missing)) {
            return null;
        }
        rewind($file);
        $receipt = json_decode(stream_get_contents($file), true, 8);
    } finally {
        fclose($file);
    }
    $payload = is_array($receipt) && is_string($receipt['payload'] ?? null) ? base64_decode($receipt['payload'], true) : false;
    if (!is_string($payload) || !is_string($receipt['mac'] ?? null) || !hash_equals(hash_hmac('sha256', $payload, $config['key']), $receipt['mac'])) {
        throw new \RuntimeException('Snapshot receipt authentication failed. Verify the store-specific key and remote contents.');
    }
    $meta = json_decode($payload, true, 8);
    if (!is_array($meta) || ($meta['format'] ?? null) !== 1 || ($meta['id'] ?? null) !== $id || !is_string($meta['parent'] ?? null)) {
        throw new \RuntimeException('Invalid format or snapshot identity in the signed receipt.');
    }
    if ($meta['parent'] !== '') {
        transport_check_id($meta['parent']);
    }
    foreach (['archive.zip', 'manifest.json'] as $name) {
        $entry = $meta[$name] ?? [];
        if (!is_array($entry) || !is_int($entry['bytes'] ?? null) || $entry['bytes'] <= 0
            || !is_string($entry['sha256'] ?? null) || !preg_match('/\A[0-9a-f]{64}\z/', $entry['sha256'])) {
            throw new \RuntimeException('Invalid object details in the signed receipt.');
        }
    }
    return $meta;
}

function transport_local_metadata(string $id, string $directory): array {
    $manifest = $directory . '/manifest.json';
    $archive = $directory . '/archive.zip';
    if (!is_file($manifest) || !is_file($archive) || is_link($directory) || is_link($manifest) || is_link($archive)) {
        throw new \RuntimeException('A required snapshot is missing from private storage.');
    }
    $data = json_decode(file_get_contents($manifest), true, 512, JSON_THROW_ON_ERROR);
    if (($data['id'] ?? null) !== $id || !is_string($data['parent'] ?? null)
        || !is_string($data['archive_sha256'] ?? null) || !preg_match('/\A[0-9a-f]{64}\z/', $data['archive_sha256'])) {
        throw new \RuntimeException('Invalid local manifest.');
    }
    return [
        'format' => 1, 'id' => $id, 'parent' => $data['parent'],
        'archive.zip' => ['bytes' => filesize($archive), 'sha256' => $data['archive_sha256']],
        'manifest.json' => ['bytes' => filesize($manifest), 'sha256' => hash_file('sha256', $manifest)],
    ];
}

/** Collect before uploading, including every dependency; visit oldest first. */
function transport_chain(string $id, callable $read): array {
    $chain = [];
    do {
        transport_check_id($id);
        if (isset($chain[$id]) || count($chain) >= 100) {
            throw new \RuntimeException('Incomplete or cyclic snapshot chain.');
        }
        $chain[$id] = $read($id);
        $id = $chain[$id]['parent'];
    } while ($id !== '');
    return array_reverse($chain, true);
}

function transport_object(array $meta, string $name): string {
    return $meta['id'] . '-' . $meta[$name]['sha256'] . '-' . $name;
}

function transport_push(string $id, bool $force = false): array {
    $config = transport_config();
    return backup_lock(static function () use ($id, $config, $force) {
        $snapshots = backup_storage() . '/snapshots';
        $chain = transport_chain($id, static fn($key) => transport_local_metadata($key, $snapshots . '/' . $key));
        $sent = 0;
        foreach ($chain as $key => $meta) {
            $existing = transport_read_receipt($config, $key, true);
            if ($existing !== null && $existing !== $meta) {
                throw new \RuntimeException('A different authenticated snapshot already uses this ID on remote storage.');
            }
            if ($existing !== null && !$force) {
                continue;
            }
            $directory = $snapshots . '/' . $key;
            backup_validate_archive($key, $directory);
            foreach (['archive.zip', 'manifest.json'] as $name) {
                $file = fopen($directory . '/' . $name, 'rb');
                if (!$file) {
                    throw new \RuntimeException('Cannot open a local snapshot object.');
                }
                try {
                    transport_request($config, transport_object($meta, $name), $file, true, $meta[$name]['bytes']);
                } finally {
                    fclose($file);
                }
            }
            // Only a completed set of objects receives an authenticated commit marker.
            $encoded = transport_receipt($config, $meta);
            $file = fopen('php://temp', 'w+b');
            try {
                fwrite($file, $encoded);
                rewind($file);
                transport_request($config, $key . '.receipt', $file, true, strlen($encoded));
            } finally {
                fclose($file);
            }
            ++$sent;
        }
        return ['id' => $id, 'transferred' => $sent, 'skipped' => count($chain) - $sent];
    });
}

function transport_pull(string $id): array {
    $config = transport_config();
    return backup_lock(static function () use ($id, $config) {
        $snapshots = backup_storage() . '/snapshots';
        if (!is_dir($snapshots) && !mkdir($snapshots, 0700, true) && !is_dir($snapshots)) {
            throw new \RuntimeException('Cannot create private snapshots directory.');
        }
        $chain = transport_chain($id, static fn($key) => transport_read_receipt($config, $key));
        $received = 0;
        foreach ($chain as $key => $meta) {
            $destination = $snapshots . '/' . $key;
            if (is_dir($destination)) {
                if (transport_local_metadata($key, $destination) !== $meta) {
                    throw new \RuntimeException('A different local snapshot already uses the requested ID.');
                }
                backup_validate_archive($key, $destination);
                continue;
            }
            // Use the core staging convention so interrupted transfers are reaped on a later backup.
            $stage = $snapshots . '/.build-' . $key . '-' . bin2hex(random_bytes(6));
            if (!mkdir($stage, 0700)) {
                throw new \RuntimeException('Cannot allocate a private transfer directory.');
            }
            try {
                foreach (['manifest.json', 'archive.zip'] as $name) {
                    $path = $stage . '/' . $name;
                    $file = fopen($path, 'xb');
                    if (!$file) {
                        throw new \RuntimeException('Cannot open private staging file.');
                    }
                    try {
                        chmod($path, 0600);
                        transport_request($config, transport_object($meta, $name), $file, false, $meta[$name]['bytes']);
                    } finally {
                        fclose($file);
                    }
                    if (filesize($path) !== $meta[$name]['bytes'] || !hash_equals($meta[$name]['sha256'], hash_file('sha256', $path))) {
                        throw new \RuntimeException('Downloaded snapshot object failed integrity verification.');
                    }
                }
                if (transport_local_metadata($key, $stage) !== $meta) {
                    throw new \RuntimeException('Signed receipt and downloaded manifest disagree.');
                }
                backup_validate_archive($key, $stage);
                if (!rename($stage, $destination)) {
                    throw new \RuntimeException('Cannot commit the downloaded snapshot.');
                }
            } finally {
                if (is_dir($stage)) {
                    foreach (['manifest.json', 'archive.zip'] as $file) {
                        if (is_file($stage . '/' . $file)) {
                            unlink($stage . '/' . $file);
                        }
                    }
                    rmdir($stage);
                }
            }
            ++$received;
        }
        return ['id' => $id, 'transferred' => $received, 'skipped' => count($chain) - $received];
    });
}

if (defined('WP_CLI') && WP_CLI) {
    foreach (['push', 'pull'] as $verb) {
        \WP_CLI::add_command('oca-bridge ' . $verb, static function ($args, $options) use ($verb) {
            try {
                $result = $verb === 'push' ? transport_push($args[0], isset($options['force'])) : transport_pull($args[0]);
                \WP_CLI::success(sprintf('%s: %d transferred, %d already present.', $result['id'], $result['transferred'], $result['skipped']));
            } catch (\Throwable $error) {
                \WP_CLI::error($error->getMessage());
            }
        }, ['shortdesc' => $verb === 'push' ? 'Upload a verified backup chain to private storage.' : 'Retrieve a signed backup chain into private storage.',
            'synopsis' => $verb === 'push' ? '<id> [--force]' : '<id>']);
    }
}
