<?php
/** Native WordPress integration checks. Run test.sh against a disposable database. */
use function OCA\Bridge\backup_create;
use function OCA\Bridge\backup_list;
use function OCA\Bridge\backup_recover;
use function OCA\Bridge\backup_verify;
use function OCA\Bridge\shop_run;

if (PHP_SAPI !== 'cli' || getenv('OCA_BRIDGE_TEST') !== '1' || !is_dir(getenv('OCA_BRIDGE_TEST_ROOT') ?: '/missing')) {
    throw new RuntimeException('Run test.sh with OCA_BRIDGE_TEST=1.');
}
$fixture = realpath(getenv('OCA_BRIDGE_TEST_ROOT'));
define('OCA_BRIDGE_STORAGE', $fixture . '/private-storage');
define('OCA_BRIDGE_RESTORE_PORT', (int)(getenv('MYSQL_TCP_PORT') ?: 3306));
define('OCA_BRIDGE_RESTORE_NAME', 'ocastagerestore');
define('OCA_BRIDGE_RESTORE_USER', 'oca_ci_recovery');
define('OCA_BRIDGE_RESTORE_PASSWORD', 'disposable-ci-restore');
$_SERVER['HTTP_HOST'] = 'bridge-test.invalid';
$_SERVER['SERVER_NAME'] = 'bridge-test.invalid';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['SERVER_PORT'] = '80';
require $fixture . '/wordpress/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

function check($condition, string $message): void {
    if (is_wp_error($condition)) {
        throw new RuntimeException($message . ': ' . $condition->get_error_message());
    }
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
function activate_fixture(string $entry): void {
    check(true === activate_plugin($entry) || is_plugin_active($entry), 'Activate ' . $entry);
}
check(DB_NAME === 'oca_bridge_test' && $wpdb->prefix === 'bridge_' && wp_parse_url(home_url(), PHP_URL_HOST) === 'bridge-test.invalid', 'Refusing to run outside the isolated test shop.');

$mode = $argv[1] ?? '';
if ($mode === 'activate') {
    wp_set_current_user(1);
    activate_fixture('woocommerce/woocommerce.php');
    activate_fixture('oca-store-engine/oca-store-engine.php');
    $slugs = glob(WP_PLUGIN_DIR . '/oca-profile-*', GLOB_ONLYDIR);
    check(count($slugs) === 18, 'Install all 18 engine profile archives.');
    foreach ($slugs as $path) {
        $slug = basename($path);
        activate_fixture("$slug/$slug.php");
    }
    return;
}
if ($mode === 'install') {
    wp_set_current_user(1);
    WC_Install::create_pages();
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/misc.php';
    require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
    add_filter('filesystem_method', static fn() => 'direct');
    $installer = new Plugin_Upgrader(new Automatic_Upgrader_Skin());
    $result = $installer->install($argv[2]);
    check(is_wp_error($result) ? $result : $result === true, 'Install the release ZIP with Plugin_Upgrader');
    activate_fixture('oca-backup-bridge/oca-backup-bridge.php');
    echo "PASS: Native installation and activation of release ZIP\n";
    return;
}
if ($mode === 'profiles') {
    $config = OCA\Bridge\settings();
    check($config['frequency'] === 'daily' && $config['database'] && !$config['mirror'], 'Daily local backup enabled on a fresh install');
    check(!$config['drill'] && !wp_next_scheduled(OCA\Bridge\DRILL_HOOK), 'Weekly rehearsal initially disabled');
    check(!in_array('config', $config['sections'], true), 'Sensitive configuration section starts disabled');
    check(wp_get_scheduled_event(OCA\Bridge\BACKUP_HOOK)->schedule === 'daily', 'Activation scheduled backups');
    check(wp_get_scheduled_event(OCA\Bridge\AUDIT_HOOK)->schedule === 'daily', 'Activation scheduled store audits');
    $paused = $config;
    $paused['frequency'] = 'disabled';
    $paused['drill'] = true;
    update_option(OCA\Bridge\SETTINGS, $paused);
    OCA\Bridge\schedule();
    check(wp_get_scheduled_event(OCA\Bridge\DRILL_HOOK)->schedule === 'weekly', 'Weekly rehearsal schedules independently of backups');
    check(!wp_next_scheduled(OCA\Bridge\BACKUP_HOOK), 'Manual-only setting clears the periodic backup');
    update_option(OCA\Bridge\SETTINGS, $config);
    OCA\Bridge\schedule();
    $profiles = OCA\Universal\profiles();
    check(count($profiles) === 18, 'All public engine packages registered');
    $products = [];
    foreach ($profiles as $id => $profile) {
        check(OCA\Universal\activate_profile($id, true, true), 'Import ' . $id);
        $examples = OCA\Universal\example_ids($id);
        check(count($examples) === 4, 'Four example products in ' . $id);
        $products = array_merge($products, $examples);
        $report = shop_run(['catalog' => true, 'seo' => true, 'journey' => true, 'security' => true]);
        check(($report['profile'] ?? null) === $id, 'Report identifies ' . $id);
        check(is_array($report['checks'] ?? null) && ($report['catalog']['scanned'] ?? null) === 4 && $report['catalog']['complete'], 'Readiness and catalog report for ' . $id);
    }
    check(count(array_unique($products)) === 72, '72 distinct products across 18 actual profiles');
    wp_set_current_user(1);
    require_once ABSPATH . 'wp-admin/includes/template.php';
    foreach (['en_US' => 'Back up now', 'pl_PL' => 'Utwórz kopię teraz'] as $locale => $caption) {
        $filter = static fn() => $locale;
        add_filter('determine_locale', $filter);
        ob_start();
        try {
            OCA\Bridge\admin_page();
            $screen = ob_get_contents();
        } finally {
            ob_end_clean();
            remove_filter('determine_locale', $filter);
        }
        check(str_contains($screen, $caption) && str_contains($screen, 'name="frequency"') && str_contains($screen, 'name="drill"'), 'Administrator controls render in ' . $locale);
    }
    wp_set_current_user(0);
    $navigation = do_shortcode('[oca_store_tools]');
    check(str_contains($navigation, esc_url(wc_get_cart_url())) && str_contains($navigation, esc_url(wc_get_checkout_url())), 'Public navigation uses native cart and checkout URLs');
    echo "PASS: All 18 profiles, 72 unique products and public checkout navigation\n";
    return;
}
$probe = $wpdb->prefix . 'bridge_qa_probe';
$binary = '00095C270AFF000D41';
if ($mode === 'stage') {
    $id = trim(file_get_contents($fixture . '/latest-snapshot.txt'));
    $result = json_decode(file_get_contents($fixture . '/cli-restore-report.json'), true, 512, JSON_THROW_ON_ERROR);
    check(($result['database'] ?? '') === OCA_BRIDGE_RESTORE_NAME && ($result['id'] ?? '') === $id && ($result['tables'] ?? 0) > 0 && ($result['rows'] ?? 0) >= 72, 'Database recovery returned matching target, snapshot and import totals');
    $stage = new wpdb(OCA_BRIDGE_RESTORE_USER, OCA_BRIDGE_RESTORE_PASSWORD, OCA_BRIDGE_RESTORE_NAME, DB_HOST);
    $hex = $stage->get_var("SELECT HEX(payload) FROM `$probe` WHERE id=2");
    check($hex === $binary, 'Dedicated recovery user restored binary values in isolated schema');
    $rejected = false;
    try {
        OCA\Bridge\restore_database($id);
    } catch (RuntimeException $error) {
        $rejected = true;
    }
    check($rejected && $stage->get_var("SELECT HEX(payload) FROM `$probe` WHERE id=2") === $binary, 'Database recovery rejects an occupied target and preserves its data');
    echo "PASS: Database recovery API with a restricted account and protected occupied target\n";
    return;
}
if ($mode === 'restored') {
    $restored = new wpdb(DB_USER, DB_PASSWORD, 'oca_bridge_restore', DB_HOST);
    $row = $restored->get_row("SELECT HEX(payload) AS content, amount, optional FROM `$probe` WHERE id=2", ARRAY_A);
    check($row && $row['content'] === $binary && (string)$row['amount'] === '1234.560' && $row['optional'] === null, 'Imported binary, decimal and SQL NULL match source');
    $latest = $restored->get_var("SELECT option_value FROM `{$wpdb->options}` WHERE option_name='oca_bridge_qa_revision'");
    check($latest === 'second', 'Restored SQL reflects the incremental snapshot');
    $catalog = $restored->get_var("SELECT COUNT(*) FROM `{$wpdb->posts}` WHERE post_type='product'");
    check((int)$catalog >= 72, 'Restored store includes all fixture products');
    $foreign = $restored->get_var("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='unrelated_qa_probe'");
    check((int)$foreign === 0, 'Unrelated tables stay out of site recovery');
    echo "PASS: Independent MySQL database restored with expected shop data and binary values\n";
    return;
}
check($mode === 'backups', 'Unknown test mode.');
check(!OCA\Bridge\transport_enabled(), 'Remote transport is off without credentials');
$folder = 'bridge-qa-' . wp_generate_uuid4();
$source = wp_upload_dir()['basedir'] . '/' . $folder;
check(wp_mkdir_p($source), 'Create test uploads directory');
file_put_contents($source . '/modified.txt', 'first');
file_put_contents($source . '/deleted.txt', 'removed in second snapshot');
file_put_contents($source . '/unchanged.txt', 'kept');
$settings = ['sections' => ['uploads', 'config'], 'database' => true, 'retention' => 2, 'full_every' => 7];
check($wpdb->query("CREATE TABLE `$probe` (id int PRIMARY KEY, payload LONGBLOB NOT NULL, amount DECIMAL(10,3) NOT NULL, optional varchar(80) NULL) ENGINE=InnoDB") !== false, 'Create typed dump fixture');
check($wpdb->query('CREATE TABLE unrelated_qa_probe (id int PRIMARY KEY) ENGINE=InnoDB') !== false, 'Create unrelated table');
check($wpdb->query("INSERT INTO `$probe` VALUES (1, X'41', 1.000, NULL)") === 1, 'Seed typed dump fixture');
update_option('oca_bridge_qa_revision', 'first');
$first = backup_create($settings);
check($first['type'] === 'full' && empty($first['parent']), 'First snapshot is a full base');
backup_verify($first['id']);
file_put_contents($source . '/modified.txt', 'other'); // same file size
file_put_contents($source . '/added.txt', 'new');
check(unlink($source . '/deleted.txt'), 'Delete file from source between backups');
update_option('oca_bridge_qa_revision', 'second');
check($wpdb->query("INSERT INTO `$probe` VALUES (2, X'$binary', 1234.560, NULL)") === 1, 'Seed incremental database fixture');
$second = backup_create($settings);
check($second['type'] === 'incremental' && $second['parent'] === $first['id'], 'Delta refers to its full snapshot');
backup_verify($second['id']);
$archive = OCA\Bridge\backup_storage() . '/snapshots/' . $second['id'] . '/archive.zip';
$zip = new ZipArchive();
check($zip->open($archive) === true, 'Read generated delta ZIP');
$key = 'wp-content/uploads/' . $folder . '/';
check($zip->locateName($key . 'modified.txt') !== false && $zip->locateName($key . 'added.txt') !== false && $zip->locateName($key . 'unchanged.txt') === false, 'Delta contains new and modified file bodies only');
$zip->close();
$path = backup_recover($second['id'])['path'];
$files = $path . '/' . $key;
check(!file_exists($files . 'deleted.txt') && file_get_contents($files . 'modified.txt') === 'other' && file_get_contents($files . 'unchanged.txt') === 'kept' && file_get_contents($files . 'added.txt') === 'new', 'Recovery replays modifications, inherited files, additions and deletions');
check(is_file($path . '/database.sql'), 'Recovered directory includes native SQL');
check(hash_file('sha256', $path . '/wp-config.php') === hash_file('sha256', ABSPATH . 'wp-config.php'), 'Explicit configuration opt-in restores the original wp-config.php bytes');
file_put_contents($fixture . '/restore-path.txt', $path . '/database.sql');
check(realpath($source) !== realpath(rtrim($files, '/')), 'Recovery directory is separate from original uploads');
$originalSize = filesize($archive);
file_put_contents($archive, "QA altered archive\n", FILE_APPEND);
$rejected = false;
try {
    backup_verify($second['id']);
} catch (RuntimeException $error) {
    $rejected = true;
} finally {
    $handle = fopen($archive, 'r+');
    ftruncate($handle, $originalSize);
    fclose($handle);
    clearstatcache(true, $archive);
}
check($rejected, 'Reject modified snapshot checksum');
backup_verify($second['id']);
$third = backup_create($settings, true);
check($third['type'] === 'full' && in_array($first['id'], array_column(backup_list(), 'id'), true), 'Two complete cycles retained');
$fourth = backup_create($settings, true);
$kept = array_column(backup_list(), 'id');
check(in_array($third['id'], $kept, true) && in_array($fourth['id'], $kept, true) && !in_array($first['id'], $kept, true) && !in_array($second['id'], $kept, true), 'Retention removes a full cycle and its dependent delta together');
file_put_contents($fixture . '/latest-snapshot.txt', $fourth['id']);
$recoveries = OCA\Bridge\backup_storage() . '/recoveries';
$before = scandir($recoveries);
$config = OCA\Bridge\settings();
$config['drill'] = true;
update_option(OCA\Bridge\SETTINGS, $config);
do_action(OCA\Bridge\DRILL_HOOK);
$run = get_option('oca_bridge_last_drill');
check(($run['ok'] ?? false) && $run['message'] === $fourth['id'] && scandir($recoveries) === $before && is_file($path . '/database.sql'), 'Weekly rehearsal verifies the newest snapshot, removes its scratch copy and preserves independent recoveries');
echo "PASS: Full and incremental backup, checksum, isolated recovery, rehearsal and complete-cycle retention\n";
