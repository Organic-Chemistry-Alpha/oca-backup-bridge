<?php
/**
 * Plugin Name: OCA Backup Bridge & Store Tools
 * Description: Scheduled backups, verified staging recovery and industry-aware WooCommerce store tools.
 * Version: 1.0.0
 * Requires at least: 6.9
 * Requires PHP: 8.3
 * Author: Organic Chemistry Alpha
 * License: GPL-2.0-or-later
 * Text Domain: oca-backup-bridge
 */
namespace OCA\Bridge;

defined('ABSPATH') || exit;

if (is_multisite()) {
    add_action('network_admin_notices', static function () {
        echo '<div class="notice notice-warning"><p>' . esc_html(str_starts_with(determine_locale(), 'pl')
            ? 'OCA Backup Bridge wymaga pojedynczej instalacji WordPress. Moduły są nieaktywne w sieci multisite.'
            : 'OCA Backup Bridge requires a single-site WordPress installation. Modules are inactive on multisite.') . '</p></div>';
    });
    return;
}

const BACKUP_HOOK = 'oca_bridge_scheduled_snapshot';
const DRILL_HOOK = 'oca_bridge_scheduled_rehearsal';
const AUDIT_HOOK = 'oca_bridge_scheduled_store_review';
const SETTINGS = 'oca_bridge_settings';

require_once __DIR__ . '/backup.php';
require_once __DIR__ . '/restore-db.php';
require_once __DIR__ . '/shop.php';
require_once __DIR__ . '/transport.php';
require_once __DIR__ . '/admin.php';

function say(string $pl, string $en): string {
    return str_starts_with(determine_locale(), 'pl') ? $pl : $en;
}

function default_settings(): array {
    return [
        'frequency' => 'daily', 'full_every' => 7, 'retention' => 3,
        'sections' => ['uploads','plugins','themes','content'], 'database' => true,
        'mirror' => false, 'drill' => false, 'email' => '',
        'structure' => false, 'seo' => true, 'catalog' => true, 'journey' => true, 'security' => true,
    ];
}

function settings(): array {
    return wp_parse_args((array) get_option(SETTINGS, []), default_settings());
}

function frequencies(): array {
    return [
        'disabled' => say('Tylko ręcznie', 'Manual only'),
        'hourly' => say('Co godzinę', 'Hourly'), 'twicedaily' => say('Co 12 godzin', 'Every 12 hours'),
        'daily' => say('Codziennie', 'Daily'), 'weekly' => say('Co tydzień', 'Weekly'),
    ];
}

function schedule(): void {
    $s = settings();
    $audit = $s['structure'] || $s['catalog'] || $s['seo'] || $s['security'] || $s['journey'];
    foreach ([BACKUP_HOOK => $s['frequency'], AUDIT_HOOK => $audit ? 'daily' : 'disabled', DRILL_HOOK => $s['drill'] ? 'weekly' : 'disabled'] as $hook => $frequency) {
        $current = wp_get_scheduled_event($hook);
        if ($current && $current->schedule !== $frequency) {
            $cleared = wp_clear_scheduled_hook($hook, [], true);
            if (is_wp_error($cleared)) {
                throw new \RuntimeException($cleared->get_error_message());
            }
            $current = false;
        }
        if (!$current && $frequency !== 'disabled' && isset(wp_get_schedules()[$frequency])) {
            $result = wp_schedule_event(time() + [BACKUP_HOOK=>600, AUDIT_HOOK=>120, DRILL_HOOK=>DAY_IN_SECONDS][$hook], $frequency, $hook, [], true);
            if (is_wp_error($result)) {
                throw new \RuntimeException($result->get_error_message());
            }
        }
    }
    if (!$s['catalog'] && !$s['seo']) {
        wp_clear_scheduled_hook('oca_bridge_catalog_batch');
    }
}

function initialize(): void {
    if (get_option(SETTINGS, null) === null) {
        $s = default_settings();
        $old = get_option('oca_bridge_config', null);
        if (is_array($old)) {
            $old_frequency = (string) ($old['frequency'] ?? 'disabled');
            $s['frequency'] = isset(frequencies()[$old_frequency]) ? $old_frequency : 'disabled';
            $s['email'] = sanitize_email($old['email'] ?? '');
            $s['retention'] = max(1, min(30, (int) ceil(absint($old['retention'] ?? 14) / $s['full_every'])));
        }
        add_option(SETTINGS, $s, '', false);
    }
    wp_clear_scheduled_hook('oca_bridge_backup_event');
    schedule();
    update_option('oca_bridge_schema_version', '1.0.0', false);
}

function deactivate(): void {
    foreach ([BACKUP_HOOK, AUDIT_HOOK, DRILL_HOOK, 'oca_bridge_backup_event', 'oca_bridge_catalog_batch'] as $hook) {
        wp_clear_scheduled_hook($hook);
    }
}
register_activation_hook(__FILE__, __NAMESPACE__ . '\\initialize');
register_deactivation_hook(__FILE__, __NAMESPACE__ . '\\deactivate');
add_action('plugins_loaded', static function () {
    if (get_option('oca_bridge_schema_version') !== '1.0.0') {
        initialize();
    }
});
shop_register();

function record_job(string $job, bool $ok, string $message): void {
    update_option('oca_bridge_last_' . $job, ['time'=>time(), 'ok'=>$ok, 'message'=>sanitize_text_field($message)], false);
}

/** Local success survives a remote outage and the same snapshot can be mirrored again. */
function create_and_mirror(bool $full = false): array {
    $s = settings();
    $snapshot = backup_create($s, $full);
    record_job('backup', true, $snapshot['id']);
    if ($s['mirror']) {
        try {
            transport_push($snapshot['id']);
            record_job('mirror', true, $snapshot['id']);
        } catch (\Throwable $error) {
            record_job('mirror', false, $snapshot['id'] . ' · ' . $error->getMessage());
            $snapshot['mirror_error'] = $error->getMessage();
        }
    }
    return $snapshot;
}

function run_scheduled(): void {
    $s = settings();
    if ($s['frequency'] === 'disabled') {
        return;
    }
    try {
        $result = create_and_mirror();
        $status = isset($result['mirror_error']) ? 'Mirror failed; local snapshot available.' : 'Backup completed.';
        $message = $status . ' ' . $result['id'];
    } catch (\Throwable $error) {
        record_job('backup', false, $error->getMessage());
        $message = 'Backup failed. Open Tools → OCA Backup Bridge for details.';
    }
    if ($s['email'] && is_email($s['email'])) {
        wp_mail($s['email'], 'OCA Backup Bridge · ' . wp_parse_url(home_url(), PHP_URL_HOST), $message);
    }
}
add_action(BACKUP_HOOK, __NAMESPACE__ . '\\run_scheduled');
add_action(AUDIT_HOOK, static function () {
    try {
        shop_run(settings());
        record_job('audit', true, say('Raport gotowy', 'Report ready'));
    } catch (\Throwable $error) {
        record_job('audit', false, $error->getMessage());
    }
});

function run_rehearsal(): void {
    if (!settings()['drill']) {
        return;
    }
    try {
        $points = backup_list();
        if (!$points) {
            throw new \RuntimeException(say('Brak kopii do próby odtworzenia.', 'No snapshot available for a recovery rehearsal.'));
        }
        $point = $points[0]['id'];
        $recovered = backup_recover($point);
        // Only discard the new scratch directory returned by this invocation.
        $path = realpath($recovered['path']);
        $base = realpath(backup_storage() . '/recoveries');
        if (!$path || !$base || dirname($path) !== $base || !str_starts_with(basename($path), $point . '-')) {
            throw new \RuntimeException('Unexpected rehearsal directory. Inspect private storage.');
        }
        backup_delete_tree($path);
        record_job('drill', true, $point);
    } catch (\Throwable $error) {
        record_job('drill', false, $error->getMessage());
        if (is_email(settings()['email'])) {
            wp_mail(settings()['email'], 'OCA Backup Bridge', 'Recovery rehearsal failed. Review the report in Tools → OCA Backup Bridge.');
        }
    }
}
add_action(DRILL_HOOK, __NAMESPACE__ . '\\run_rehearsal');

if (defined('WP_CLI') && WP_CLI) {
    $commands = [
        'create' => static fn($args, $opts) => create_and_mirror(isset($opts['full'])),
        'list' => static fn() => backup_list(),
        'verify' => static fn($args) => backup_verify((string) ($args[0] ?? '')),
        'recover' => static fn($args) => backup_recover((string) ($args[0] ?? '')),
        'audit' => static fn() => shop_run(settings()),
    ];
    foreach ($commands as $name => $call) {
        \WP_CLI::add_command('oca-bridge ' . $name, static function ($args, $opts) use ($call) {
            try {
                \WP_CLI::line(wp_json_encode($call($args, $opts), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            } catch (\Throwable $error) {
                \WP_CLI::error($error->getMessage());
            }
        });
    }
}
