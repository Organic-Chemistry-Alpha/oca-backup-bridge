<?php
namespace OCA\Bridge;

defined('ABSPATH') || exit;

function sections(): array {
    return [
        'uploads' => say('Biblioteka mediów', 'Media uploads'),
        'plugins' => say('Wtyczki', 'Plugins'), 'themes' => say('Motywy', 'Themes'),
        'content' => say('Pozostała zawartość wp-content', 'Other wp-content files'),
        'config' => say('wp-config.php (zawiera dane dostępowe)', 'wp-config.php (contains credentials)'),
    ];
}

function modules(): array {
    return [
        'structure' => say('Automatycznie przygotuj brakujące strony sklepu i szkice pomocy', 'Automatically prepare missing store pages and draft help pages'),
        'seo' => say('Metadane SEO produktów', 'Product SEO metadata'),
        'catalog' => say('Kontrola katalogu w tle', 'Background catalogue checks'),
        'journey' => say('Nawigacja kupującego', 'Shopping navigation'),
        'security' => say('Kontrole bezpieczeństwa i ochrona stron prywatnych', 'Security checks and private page controls'),
    ];
}

function settings_from_form(array $input): array {
    $s = default_settings();
    $freq = sanitize_key($input['frequency'] ?? '');
    if (!isset(frequencies()[$freq])) {
        throw new \RuntimeException(say('Wybierz prawidłowy harmonogram.', 'Choose a valid schedule.'));
    }
    $s['frequency'] = $freq;
    $s['full_every'] = max(1, min(30, absint($input['full_every'] ?? 7)));
    $s['retention'] = max(1, min(30, absint($input['retention'] ?? 3)));
    $s['sections'] = array_values(array_intersect(array_keys(sections()), (array) ($input['sections'] ?? [])));
    foreach (array_merge(['database', 'mirror', 'drill'], array_keys(modules())) as $key) {
        $s[$key] = isset($input[$key]);
    }
    if (!$s['database'] && !$s['sections']) {
        throw new \RuntimeException(say('Wybierz przynajmniej jedno źródło kopii.', 'Select at least one backup source.'));
    }
    $email = trim((string) ($input['email'] ?? ''));
    if ($email !== '' && !is_email($email)) {
        throw new \RuntimeException(say('Sprawdź adres e-mail.', 'Check the email address.'));
    }
    $s['email'] = sanitize_email($email);
    if ($s['mirror'] && !transport_enabled()) {
        throw new \RuntimeException(say('Najpierw skonfiguruj prywatny magazyn zdalny zgodnie z TRANSPORT.md.', 'Configure private remote storage as described in TRANSPORT.md first.'));
    }
    return $s;
}

function admin_guard(): void {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html(say('Wymagane są uprawnienia administratora.', 'Administrator access is required.')), '', ['response'=>403]);
    }
}

function button_form(string $op, string $label, string $id = '', bool $primary = false): void {
    echo '<form method="post" style="display:inline-block;margin:2px" action="' . esc_url(admin_url('admin-post.php')) . '">';
    echo '<input type="hidden" name="action" value="oca_bridge_action"><input type="hidden" name="op" value="' . esc_attr($op) . '">';
    echo '<input type="hidden" name="id" value="' . esc_attr($id) . '">';
    wp_nonce_field('oca_bridge_action_' . $op . '_' . $id, '_wpnonce', false);
    echo '<button class="button' . ($primary ? ' button-primary' : '') . '">' . esc_html($label) . '</button></form>';
}

function send_artifact(string $id, string $file): void {
    if (!in_array($file, ['archive.zip', 'manifest.json'], true) || !backup_id_valid($id)) {
        throw new \RuntimeException('Invalid snapshot.');
    }
    backup_lock(static function () use ($id, $file) {
        $dir = backup_storage() . '/snapshots/' . $id;
        backup_validate_archive($id, $dir);
        $path = $dir . '/' . $file;
        $stream = fopen($path, 'rb');
        if (!$stream) {
            throw new \RuntimeException('File unavailable.');
        }
        nocache_headers();
        header('X-Content-Type-Options: nosniff');
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $id . '-' . $file . '"');
        header('Content-Length: ' . filesize($path));
        try {
            fpassthru($stream);
        } finally {
            fclose($stream);
        }
    });
    exit;
}

function admin_action(): void {
    admin_guard();
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        wp_die('POST required.', '', ['response'=>405]);
    }
    $input = wp_unslash($_POST);
    $op = sanitize_key($input['op'] ?? '');
    $id = sanitize_text_field($input['id'] ?? '');
    check_admin_referer('oca_bridge_action_' . $op . '_' . $id);
    $ok = true;
    try {
        switch ($op) {
            case 'save':
                $new = settings_from_form($input);
                update_option(SETTINGS, $new, false);
                schedule();
                $msg = say('Zapisano ustawienia.', 'Settings saved.');
                break;
            case 'create':
            case 'full':
                try {
                    $result = create_and_mirror($op === 'full');
                } catch (\Throwable $error) {
                    record_job('backup', false, $error->getMessage());
                    throw $error;
                }
                $msg = say('Utworzono kopię', 'Created snapshot') . ' ' . $result['id'];
                if (isset($result['mirror_error'])) {
                    $ok = false;
                    $msg .= ' · ' . say('Błąd wysyłki', 'Mirror failed') . ' · ' . $result['mirror_error'];
                }
                break;
            case 'audit':
                shop_run(settings());
                record_job('audit', true, say('Raport gotowy', 'Report ready'));
                $msg = say('Zaktualizowano raport sklepu.', 'Store report updated.');
                break;
            case 'verify':
                backup_verify($id);
                $msg = say('Sprawdzono integralność', 'Integrity verified') . ' · ' . $id;
                break;
            case 'recover':
                $staged = backup_recover($id);
                $msg = say('Odtworzono w prywatnym katalogu', 'Recovered into the private directory') . ' · ' . $staged['path'];
                record_job('recovery', true, $msg);
                break;
            case 'push':
                transport_push($id);
                record_job('mirror', true, $id);
                $msg = say('Kopia dostępna w magazynie zdalnym.', 'Snapshot available in remote storage.');
                break;
            case 'zip':
            case 'manifest':
                send_artifact($id, $op === 'zip' ? 'archive.zip' : 'manifest.json');
                return;
            default:
                throw new \RuntimeException(say('Nieznana operacja.', 'Unknown operation.'));
        }
    } catch (\Throwable $error) {
        $ok = false;
        $msg = $error->getMessage();
    }
    set_transient('oca_bridge_notice_' . get_current_user_id(), [$ok, $msg], 120);
    wp_safe_redirect(admin_url('tools.php?page=oca-backup-bridge'));
    exit;
}
add_action('admin_post_oca_bridge_action', __NAMESPACE__ . '\\admin_action');

function admin_page(): void {
    admin_guard();
    $s = settings();
    $notice_key = 'oca_bridge_notice_' . get_current_user_id();
    $notice = get_transient($notice_key);
    delete_transient($notice_key);
    echo '<div class="wrap"><h1>OCA Backup Bridge</h1>';
    if (is_array($notice)) {
        echo '<div class="notice notice-' . ($notice[0] ? 'success' : 'error') . '"><p>' . esc_html($notice[1]) . '</p></div>';
    }
    echo '<p>' . esc_html(say('Kopie zapasowe, odzyskiwanie i narzędzia aktywnego sklepu.', 'Backups, recovery and tools for the active shop.')) . '</p>';
    button_form('create', say('Utwórz kopię teraz', 'Back up now'), '', true);
    button_form('full', say('Nowa pełna kopia', 'Start a full backup'));
    button_form('audit', say('Sprawdź sklep', 'Check the store'));
    $next = wp_next_scheduled(BACKUP_HOOK);
    echo '<p><strong>' . esc_html(say('Następna kopia', 'Next backup')) . '</strong> · ';
    echo esc_html($next ? wp_date('Y-m-d H:i T', $next) : say('Tylko ręcznie', 'Manual only')) . '</p>';
    $labels = [
        'backup'=>say('Ostatnia kopia', 'Last backup'), 'mirror'=>say('Wysyłka', 'Remote mirror'),
        'recovery'=>say('Odzyskiwanie', 'Recovery'), 'drill'=>say('Próba tygodniowa', 'Weekly rehearsal'), 'audit'=>say('Kontrola sklepu', 'Store check')
    ];
    foreach ($labels as $key => $label) {
        $job = get_option('oca_bridge_last_' . $key);
        if (is_array($job)) {
            echo '<p><strong>' . esc_html($label) . '</strong> · ' . esc_html(wp_date('Y-m-d H:i', $job['time'])) . ' · ';
            echo esc_html(($job['ok'] ? '' : say('Błąd · ', 'Error · ')) . $job['message']) . '</p>';
        }
    }
    echo '<h2>' . esc_html(say('Konfiguracja', 'Configuration')) . '</h2><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
    echo '<input type="hidden" name="action" value="oca_bridge_action"><input type="hidden" name="op" value="save">';
    wp_nonce_field('oca_bridge_action_save_', '_wpnonce', false);
    echo '<p><label>' . esc_html(say('Harmonogram kopii', 'Backup schedule')) . ' <select name="frequency">';
    foreach (frequencies() as $key => $label) {
        echo '<option value="' . esc_attr($key) . '" ' . selected($s['frequency'], $key, false) . '>' . esc_html($label) . '</option>';
    }
    echo '</select></label></p>';
    $fields = ['full_every'=>say('Pełna kopia co tyle przebiegów', 'Runs per full cycle'), 'retention'=>say('Liczba przechowywanych pełnych cykli', 'Full cycles to retain')];
    foreach ($fields as $key => $label) {
        echo '<p><label>' . esc_html($label) . ' <input type="number" min="1" max="30" name="' . esc_attr($key) . '" value="' . esc_attr($s[$key]) . '"></label></p>';
    }
    echo '<fieldset><legend><strong>' . esc_html(say('Zakres kopii', 'Backup scope')) . '</strong></legend>';
    foreach (sections() as $key => $label) {
        echo '<p><label><input type="checkbox" name="sections[]" value="' . esc_attr($key) . '" ' . checked(in_array($key, $s['sections'], true), true, false) . '> ' . esc_html($label) . '</label></p>';
    }
    echo '<p><label><input type="checkbox" name="database" ' . checked($s['database'], true, false) . '> ' . esc_html(say('Pełny zrzut SQL tabel witryny', 'Full SQL export of site tables')) . '</label></p></fieldset>';
    echo '<fieldset><legend><strong>' . esc_html(say('Moduły', 'Modules')) . '</strong></legend>';
    foreach (modules() as $key => $label) {
        echo '<p><label><input type="checkbox" name="' . esc_attr($key) . '" ' . checked($s[$key], true, false) . '> ' . esc_html($label) . '</label></p>';
    }
    echo '</fieldset><p><label><input type="checkbox" name="mirror" ' . checked($s['mirror'], true, false) . '> ' . esc_html(say('Wysyłaj nowe kopie na skonfigurowany prywatny serwer', 'Mirror new snapshots to the configured private remote server')) . '</label></p>';
    echo '<p><label><input type="checkbox" name="drill" ' . checked($s['drill'], true, false) . '> ' . esc_html(say('Co tydzień odtwórz ostatni punkt prywatnie, sprawdź pliki i usuń roboczy wynik próby', 'Weekly, rehearse recovery of the latest point in private storage and discard the rehearsal files')) . '</label></p>';
    echo '<p><label>' . esc_html(say('Powiadomienia z harmonogramu (opcjonalny e-mail)', 'Scheduled notifications (optional email)')) . ' <input type="email" name="email" value="' . esc_attr($s['email']) . '"></label></p>';
    submit_button(say('Zapisz konfigurację', 'Save settings'));
    echo '</form><h2>' . esc_html(say('Punkty odzyskiwania', 'Recovery points')) . '</h2>';
    echo '<p>' . esc_html(say('Odzyskiwanie składa łańcuch w nowym prywatnym katalogu. Zawartość można sprawdzić przed przeniesieniem na staging. Do przeniesienia przyrostu pobierz ZIP i manifest każdej kopii od pełnej do wybranego punktu.', 'Recovery assembles the chain in a new private directory. Review it before deploying to staging. To transfer an incremental point, download the ZIP and manifest of every snapshot from the full backup to that point.')) . '</p>';
    try {
        $rows = backup_list();
        if (!$rows) {
            echo '<p>' . esc_html(say('Pierwsza kopia pojawi się po zakończeniu zadania.', 'The first recovery point appears after a completed backup.')) . '</p>';
        } else {
            echo '<table class="widefat striped"><thead><tr><th>ID</th><th>' . esc_html(say('Rodzaj', 'Type')) . '</th><th>' . esc_html(say('Operacje', 'Actions')) . '</th></tr></thead><tbody>';
            foreach (array_slice($rows, 0, 100) as $row) {
                $id = $row['id'];
                echo '<tr><td><code>' . esc_html($id) . '</code></td><td>' . esc_html($row['type']) . '</td><td>';
                button_form('verify', say('Sprawdź', 'Verify'), $id);
                button_form('recover', say('Odtwórz prywatnie', 'Recover privately'), $id);
                button_form('zip', 'ZIP', $id);
                button_form('manifest', 'Manifest', $id);
                if (transport_enabled()) {
                    button_form('push', say('Wyślij', 'Mirror'), $id);
                }
                echo '</td></tr>';
            }
            echo '</tbody></table>';
        }
    } catch (\Throwable $error) {
        echo '<p>' . esc_html($error->getMessage()) . '</p>';
    }
    shop_render();
    echo '</div>';
}
add_action('admin_menu', static function () {
    add_management_page('OCA Backup Bridge', 'OCA Backup Bridge', 'manage_options', 'oca-backup-bridge', __NAMESPACE__ . '\\admin_page');
});
