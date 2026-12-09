#!/usr/bin/env python3
"""Exercise the installed PHP transport against an isolated, authenticated HTTPS repository."""
import base64
import hashlib
import http.server
import json
import os
from pathlib import Path
import secrets
import ssl
import subprocess
import sys
import tempfile
import threading
import zipfile


FULL = "20261209T120000Z-000000000001"
DELTA = "20261209T120001Z-000000000002"


class Vault(http.server.BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"

    def log_message(self, *_):
        pass

    def serve(self, upload=False):
        if self.headers.get("Authorization") != self.server.authentication:
            self.send_error(401)
            return
        path = self.path.removeprefix("/private/")
        if self.path != "/private/" + path or not path or "/" in path or ".." in path:
            self.send_error(404)
            return
        target = self.server.directory / path
        if upload:
            length = int(self.headers["Content-Length"])
            if length > 1024 * 1024:
                self.send_error(413)
                return
            target.write_bytes(self.rfile.read(length))
            body = b""
        elif not target.exists():
            self.send_error(404)
            return
        else:
            body = target.read_bytes()
        self.send_response(201 if upload else 200)
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self):
        self.serve()

    def do_PUT(self):
        self.serve(True)


DRIVER = r'''<?php
namespace OCA\Bridge;
if (PHP_SAPI !== 'cli') { exit(1); }
define('ABSPATH', __DIR__ . '/wordpress/');
define('OCA_BRIDGE_REMOTE_URL', getenv('TEST_URL'));
define('OCA_BRIDGE_REMOTE_USER', 'qa');
define('OCA_BRIDGE_REMOTE_PASSWORD', getenv('TEST_PASSWORD'));
define('OCA_BRIDGE_REMOTE_KEY', getenv('TEST_KEY'));
define('OCA_BRIDGE_REMOTE_CA', getenv('TEST_CA'));
require $argv[1];
// Transport is isolated from WordPress here. The full integration suite separately
// exercises the real snapshot validator and backup format against WordPress/MySQL.
function backup_storage(): string { return getenv('TEST_LOCAL'); }
function backup_lock(callable $fn) { return $fn(); }
function backup_validate_archive(string $id, string $dir): array {
    $meta = json_decode(file_get_contents($dir . '/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
    $zip = new \ZipArchive();
    if ($zip->open($dir . '/archive.zip', \ZipArchive::CHECKCONS) !== true
        || $meta['id'] !== $id || hash_file('sha256', $dir . '/archive.zip') !== $meta['archive_sha256']) {
        throw new \RuntimeException('Invalid fixture ZIP or manifest.');
    }
    $zip->close();
    return $meta;
}
try {
    $result = $argv[2] === 'pull' ? transport_pull($argv[3]) : transport_push($argv[3], ($argv[4] ?? '') === 'force');
    echo json_encode($result, JSON_THROW_ON_ERROR);
} catch (\Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
'''


def snapshot(vault, id_, parent, contents):
    folder = vault / "snapshots" / id_
    folder.mkdir(parents=True)
    with zipfile.ZipFile(folder / "archive.zip", "w") as archive:
        archive.writestr("payload/example.txt", contents)
    digest = hashlib.sha256((folder / "archive.zip").read_bytes()).hexdigest()
    (folder / "manifest.json").write_text(json.dumps({"id": id_, "parent": parent, "archive_sha256": digest}))


def exercise(plugin, temp):
    cert = temp / "qa.pem"
    key = temp / "qa.key"
    subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1",
                    "-subj", "/CN=localhost", "-addext", "subjectAltName=IP:127.0.0.1",
                    "-keyout", str(key), "-out", str(cert)], capture_output=True, check=True)
    server = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Vault)
    transport = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    transport.load_cert_chain(cert, key)
    server.socket = transport.wrap_socket(server.socket, server_side=True)
    server.directory = temp / "remote"
    server.directory.mkdir()
    password = secrets.token_hex(16)
    server.authentication = "Basic " + base64.b64encode(("qa:" + password).encode()).decode()
    thread = threading.Thread(target=server.serve_forever, daemon=True)
    thread.start()
    env = dict(os.environ, TEST_URL=f"https://127.0.0.1:{server.server_port}/private",
               TEST_KEY=secrets.token_hex(32), TEST_PASSWORD=password, TEST_CA=str(cert))
    driver = temp / "test.php"
    driver.write_text(DRIVER)
    source = temp / "source"
    dest = temp / "dest"

    def invoke(verb, vault, extra=(), overrides=None, expected_error=None):
        output = subprocess.run([os.environ.get("PHP_BINARY", "php"), str(driver), str(plugin), verb, DELTA, *extra],
                                env=dict(env, TEST_LOCAL=str(vault), **(overrides or {})),
                                timeout=45, capture_output=True, text=True)
        if expected_error is not None:
            if output.returncode == 0 or expected_error not in output.stderr:
                raise RuntimeError(f"Expected {expected_error!r}, received {output.stderr!r}")
            return
        if output.returncode:
            raise RuntimeError(output.stderr)
        return json.loads(output.stdout)

    try:
        snapshot(source, FULL, "", b"Full private fixture")
        snapshot(source, DELTA, FULL, b"Incremental private fixture")
        assert invoke("push", source)["transferred"] == 2
        assert invoke("push", source)["skipped"] == 2
        assert invoke("pull", dest)["transferred"] == 2
        assert invoke("pull", dest)["skipped"] == 2
        for path in (source / "snapshots").glob("*/*"):
            assert path.read_bytes() == (dest / path.relative_to(source)).read_bytes()
        assert len(list(server.directory.iterdir())) == 6
        invoke("pull", temp / "bad-key", overrides={"TEST_KEY": secrets.token_hex(32)}, expected_error="authentication failed")
        invoke("pull", temp / "unauthorized", overrides={"TEST_PASSWORD": "wrong"}, expected_error="401")
        invoke("pull", temp / "untrusted", overrides={"TEST_CA": ""}, expected_error="Storage transfer failed")
        receipt = server.directory / (DELTA + ".receipt")
        valid = receipt.read_bytes()
        receipt.write_bytes(valid.replace(b'"payload":"', b'"payload":"x', 1))
        invoke("pull", temp / "bad-receipt", expected_error="authentication failed")
        receipt.write_bytes(valid)
        corrupt = next(server.directory.glob(DELTA + "-*-archive.zip"))
        data = bytearray(corrupt.read_bytes())
        data[0] ^= 1
        corrupt.write_bytes(data)
        partial = temp / "partial"
        invoke("pull", partial, expected_error="integrity verification")
        assert (partial / "snapshots" / FULL).exists()
        assert not (partial / "snapshots" / DELTA).exists()
        assert not list((partial / "snapshots").glob(".*"))
        assert invoke("push", source, ("force",))["transferred"] == 2
        assert invoke("pull", partial)["transferred"] == 1
        if os.environ.get("OCA_BRIDGE_TEST") == "1" and os.environ.get("OCA_BRIDGE_TEST_ROOT"):
            integrated = temp / "installed-wp.php"
            integrated.write_text(r"""<?php
if (PHP_SAPI !== 'cli' || getenv('OCA_BRIDGE_TEST') !== '1') { exit(1); }
define('OCA_BRIDGE_STORAGE', getenv('TEST_LOCAL'));
define('OCA_BRIDGE_REMOTE_URL', getenv('TEST_URL'));
define('OCA_BRIDGE_REMOTE_USER', 'qa');
define('OCA_BRIDGE_REMOTE_PASSWORD', getenv('TEST_PASSWORD'));
define('OCA_BRIDGE_REMOTE_KEY', getenv('TEST_KEY'));
define('OCA_BRIDGE_REMOTE_CA', getenv('TEST_CA'));
$_SERVER['HTTP_HOST'] = 'bridge-test.invalid';
$_SERVER['REQUEST_METHOD'] = 'GET';
require getenv('OCA_BRIDGE_TEST_ROOT') . '/wordpress/wp-load.php';
if (DB_NAME !== 'oca_bridge_test' || $GLOBALS['wpdb']->prefix !== 'bridge_') { exit(2); }
if ($argv[1] === 'create-and-push') {
    $settings = ['sections' => ['config'], 'database' => false];
    $full = OCA\Bridge\backup_create($settings);
    $last = OCA\Bridge\backup_create($settings);
    if ($last['parent'] !== $full['id']) { exit(3); }
    $result = OCA\Bridge\transport_push($last['id']);
} else {
    $result = OCA\Bridge\transport_pull($argv[2]);
    $recovery = OCA\Bridge\backup_recover($argv[2]);
    if (!is_dir($recovery['path'])) { exit(4); }
}
echo json_encode($result, JSON_THROW_ON_ERROR);
""")
            php = os.environ.get("PHP_BINARY", "php")
            sent = subprocess.run([php, str(integrated), "create-and-push"], check=True,
                                  env={**env, "TEST_LOCAL": str(temp / "wp-source")},
                                  capture_output=True, text=True, timeout=90)
            shipment = json.loads(sent.stdout)
            pull = subprocess.run([php, str(integrated), "pull-and-recover", shipment["id"]], check=True,
                                  env={**env, "TEST_LOCAL": str(temp / "wp-destination")},
                                  capture_output=True, text=True, timeout=90)
            assert shipment["transferred"] == 2 and json.loads(pull.stdout)["transferred"] == 2
            print("PASS HTTPS with installed WordPress: native full + delta, mirror to independent vault, verified staging recovery.")
    finally:
        server.shutdown()
        server.server_close()
        thread.join()
    print("PASS HTTPS: full + incremental chain, two-way credentials/TLS enforcement, repeat sync, HMAC, corruption, atomic fetch and repair.")


if __name__ == "__main__":
    with tempfile.TemporaryDirectory(prefix="oca-transport-") as directory:
        exercise(Path(sys.argv[1]).resolve(), Path(directory))
