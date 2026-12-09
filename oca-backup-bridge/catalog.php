<?php
/** Background catalogue audit. Only small summaries and a bounded set of examples are retained. */
namespace OCA\Bridge;

defined( 'ABSPATH' ) || exit;

function shop_catalog_rule_labels(): array {
    return array(
        'image'       => shop_label( 'Brak głównego zdjęcia', 'Missing featured image' ),
        'alternative' => shop_label( 'Brak tekstu alternatywnego zdjęcia', 'Featured image without alt text' ),
        'description' => shop_label( 'Brak opisu produktu', 'Missing product description' ),
        'price'       => shop_label( 'Brak ceny', 'Missing price' ),
        'sku'         => shop_label( 'Brak SKU', 'Missing SKU' ),
    );
}

/** Bounded, stable keyset scan. Avoid SQL OFFSET while the active profile changes. */
function shop_catalog_ids( array $context, int $cursor, int $limit ): array {
    if ( ! function_exists( 'wc_get_product_visibility_term_ids' ) || ( $context['engine'] && ! $context['root'] ) ) {
        return array();
    }
    $visibility = wc_get_product_visibility_term_ids();
    $excluded = array( $visibility['exclude-from-catalog'] ?? 0 );
    if ( 'yes' === get_option( 'woocommerce_hide_out_of_stock_items' ) ) {
        $excluded[] = $visibility['outofstock'] ?? 0;
    }
    $tax = array();
    if ( array_filter( $excluded ) ) {
        $tax[] = array( 'taxonomy' => 'product_visibility', 'field' => 'term_taxonomy_id',
            'terms' => array_filter( $excluded ), 'operator' => 'NOT IN' );
    }
    if ( $context['root'] ) {
        $tax[] = array( 'taxonomy' => 'product_cat', 'field' => 'term_id', 'terms' => array( $context['root'] ) );
    }
    global $wpdb;
    $after_id = static function ( $where, $query ) use ( $wpdb, $cursor ) {
        return $query->get( 'oca_bridge_audit' ) ? $where . $wpdb->prepare( " AND {$wpdb->posts}.ID > %d", $cursor ) : $where;
    };
    add_filter( 'posts_where', $after_id, 10, 2 );
    try {
        $q = new \WP_Query( array(
            'post_type' => 'product', 'post_status' => 'publish', 'has_password' => false, 'fields' => 'ids',
            'orderby' => 'ID', 'order' => 'ASC', 'no_found_rows' => true, 'posts_per_page' => $limit,
            'tax_query' => $tax, 'oca_bridge_audit' => true, 'cache_results' => false,
        ) );
        return array_map( 'intval', $q->posts );
    } finally {
        remove_filter( 'posts_where', $after_id, 10 );
    }
}

function shop_catalog_batch( array $context, array $state ): array {
    $limit = 24;
    if ( ! $state || ( $state['complete'] ?? true ) || ( $state['profile'] ?? '' ) !== $context['id'] ||
         ( $state['root'] ?? -1 ) !== $context['root'] ) {
        $state = array(
            'profile' => $context['id'], 'root' => $context['root'], 'cursor' => 0, 'started' => time(),
            'scanned' => 0, 'counts' => array_fill_keys( array_keys( shop_catalog_rule_labels() ), 0 ), 'examples' => array(),
        );
    }
    $ids = shop_catalog_ids( $context, $state['cursor'], $limit + 1 );
    $state['complete'] = count( $ids ) <= $limit;
    $ids = array_slice( $ids, 0, $limit );
    if ( $ids ) {
        _prime_post_caches( $ids, true, true );
    }
    foreach ( $ids as $id ) {
        $state['cursor'] = $id;
        $product = wc_get_product( $id );
        if ( ! $product ) {
            continue;
        }
        $image = $product->get_image_id();
        $description = wp_strip_all_tags( strip_shortcodes( $product->get_short_description() . ' ' . $product->get_description() ) );
        $findings = array_keys( array_filter( array(
            'image' => ! $image,
            'alternative' => $image && '' === trim( (string) get_post_meta( $image, '_wp_attachment_image_alt', true ) ),
            'description' => '' === trim( $description ),
            'price' => '' === $product->get_price(),
            'sku' => '' === trim( $product->get_sku() ),
        ) ) );
        ++$state['scanned'];
        foreach ( $findings as $rule ) {
            ++$state['counts'][ $rule ];
        }
        if ( $findings && count( $state['examples'] ) < 12 ) {
            $state['examples'][ $id ] = $findings;
        }
    }
    return $state;
}

/** Separate from the backup lock. All lock operations use compare-and-swap on a non-autoloaded option. */
function shop_lock( string $key = 'oca_bridge_catalog_lock' ): string {
    global $wpdb;
    $token = time() . '.' . wp_generate_uuid4();
    $ok = $wpdb->query( $wpdb->prepare(
        "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $key, $token
    ) );
    if ( 1 === $ok ) {
        return $token;
    }
    $old = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key ) );
    if ( $old && (int) $old < time() - 15 * MINUTE_IN_SECONDS ) {
        $ok = $wpdb->update( $wpdb->options, array( 'option_value' => $token ), array( 'option_name' => $key, 'option_value' => $old ) );
        return 1 === $ok ? $token : '';
    }
    return '';
}

function shop_run( array $settings = array(), bool $continuation = false ): array {
    $settings = $settings ?: (array) get_option( 'oca_bridge_settings', array() );
    $token = shop_lock();
    if ( '' === $token ) {
        return (array) get_option( 'oca_bridge_shop_report', array() );
    }
    try {
        $previous = (array) get_option( 'oca_bridge_shop_report', array() );
        $context  = shop_context();
        $structure = $previous['structure'] ?? '';
        if ( ! $continuation && ! empty( $settings['structure'] ) ) {
            $structure = shop_structure();
        }
        $catalog  = array();
        $carry = $continuation && ! empty( $previous ) && $previous['profile'] === $context['id'];
        if ( shop_enabled( 'catalog', $settings ) && function_exists( 'wc_get_product' ) ) {
            $catalog = shop_catalog_batch( $context, (array) ( $previous['catalog'] ?? array() ) );
            if ( ! $catalog['complete'] && ! wp_next_scheduled( 'oca_bridge_catalog_batch' ) ) {
                wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'oca_bridge_catalog_batch' );
            }
        }
        $report = array(
            'time' => time(), 'profile' => $context['id'], 'profile_label' => $context['pack']['label'] ?? '',
            'engine' => $context['engine'], 'root' => $context['root'], 'woo' => function_exists( 'wc_get_product' ),
            'structure' => $structure, 'catalog' => $catalog, 'checks' => $carry ? $previous['checks'] : shop_checks( $settings ),
            'runtime' => $carry && isset( $previous['runtime'] ) ? $previous['runtime'] : shop_runtime_status( $settings ),
            'integrations' => $carry ? $previous['integrations'] : shop_current_integrations(),
        );
        update_option( 'oca_bridge_shop_report', $report, false );
        return $report;
    } finally {
        global $wpdb;
        $wpdb->delete( $wpdb->options, array( 'option_name' => 'oca_bridge_catalog_lock', 'option_value' => $token ) );
    }
}

function shop_profile_changed(): void {
    if ( shop_enabled( 'catalog' ) && ! wp_next_scheduled( 'oca_bridge_catalog_batch' ) ) {
        wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'oca_bridge_catalog_batch' );
    }
}

function shop_continue(): void {
    if ( ! shop_enabled( 'catalog' ) ) {
        return;
    }
    $report = (array) get_option( 'oca_bridge_shop_report', array() );
    $profile_changed = function_exists( 'OCA\Universal\profiles' ) &&
        ( $report['profile'] ?? null ) !== (string) get_option( 'oca_universal_active', '' );
    if ( $profile_changed || ( isset( $report['catalog']['complete'] ) && ! $report['catalog']['complete'] ) ) {
        shop_run( array(), ! $profile_changed );
    }
}

function shop_check_labels(): array {
    return array(
        'shop' => shop_label( 'Publiczny katalog sklepu', 'Public shop catalogue' ),
        'cart' => shop_label( 'Publiczna strona koszyka', 'Published cart page' ),
        'checkout' => shop_label( 'Publiczna strona kasy', 'Published checkout page' ),
        'myaccount' => shop_label( 'Publiczna strona konta', 'Published account page' ),
        'shipping' => shop_label( 'Włączona metoda wysyłki (dla dostaw fizycznych)', 'An enabled shipping method (for physical deliveries)' ),
        'gateway' => shop_label( 'Włączona metoda płatności', 'An enabled payment method' ),
        'indexing' => shop_label( 'WordPress zezwala na indeksowanie', 'WordPress allows indexing' ),
        'https' => shop_label( 'Skonfigurowany adres sklepu HTTPS', 'Configured HTTPS storefront URL' ),
        'debug' => shop_label( 'Publiczne wyświetlanie błędów debugowania wyłączone', 'Public debug display disabled' ),
        'editor' => shop_label( 'Edytor plików w panelu zablokowany', 'Dashboard file editor disabled' ),
        'checkout_limit' => shop_label( 'Natywny limit żądań w kasie blokowej WooCommerce', 'WooCommerce block checkout rate limiting enabled' ),
        'updates' => shop_label( 'Aktualny raport bez oczekujących aktualizacji wtyczek', 'Recent update report with no outstanding plugin updates' ),
    );
}

function shop_render(): void {
    if ( ! current_user_can( 'manage_options' ) ) {
        return;
    }
    $report = (array) get_option( 'oca_bridge_shop_report', array() );
    echo '<h2>' . esc_html( shop_label( 'Narzędzia sklepu', 'Store tools' ) ) . '</h2>';
    if ( ! $report ) {
        echo '<p>' . esc_html( shop_label( 'Uruchom audyt, aby zobaczyć wyniki.', 'Run the audit to see results.' ) ) . '</p>';
        return;
    }
    echo '<p>' . esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $report['time'] ) ) . ' · ' .
        esc_html( $report['profile_label'] ?: ( $report['engine'] ? shop_label( 'Brak wybranego profilu', 'No active profile' ) : 'WordPress / WooCommerce' ) ) . '</p>';
    if ( ! $report['woo'] ) {
        echo '<p>' . esc_html( shop_label( 'Włącz WooCommerce, aby sprawdzać produkty i ścieżkę zakupową.', 'Activate WooCommerce to audit products and the shopping journey.' ) ) . '</p>';
    }
    $labels = shop_check_labels();
    if ( $report['checks'] ) {
        echo '<ul>';
        foreach ( $report['checks'] as $name => $ok ) {
            echo '<li><strong>' . esc_html( $ok ? '✓' : shop_label( 'Do sprawdzenia', 'Review' ) ) . '</strong> — ' . esc_html( $labels[ $name ] ?? $name ) . '</li>';
        }
        echo '</ul>';
    }
    $catalog = $report['catalog'];
    if ( $catalog ) {
        $state = $catalog['complete'] ? shop_label( 'Zakończono', 'Complete' ) : shop_label( 'W toku', 'In progress' );
        echo '<h3>' . esc_html( shop_label( 'Audyt katalogu', 'Catalogue audit' ) ) . '</h3><p>' . esc_html( $state . ' · ' .
            shop_label( 'Sprawdzone produkty', 'Products checked' ) . ' ' . $catalog['scanned'] ) . '</p>';
        $rules = shop_catalog_rule_labels();
        echo '<ul>';
        foreach ( $catalog['counts'] as $rule => $count ) {
            echo '<li>' . esc_html( ( $rules[ $rule ] ?? $rule ) . ' · ' . $count ) . '</li>';
        }
        echo '</ul>';
        foreach ( $catalog['examples'] as $id => $flags ) {
            $link = get_edit_post_link( $id, 'raw' );
            if ( $link ) {
                echo '<p><a href="' . esc_url( $link ) . '">' . esc_html( get_the_title( $id ) ) . '</a> — ' .
                    esc_html( implode( ', ', array_map( static fn( $key ) => $rules[ $key ] ?? $key, $flags ) ) ) . '</p>';
            }
        }
    }
    $runtime = (array) ( $report['runtime'] ?? array() );
    if ( isset( $runtime['autoload_bytes'] ) ) {
        echo '<p>' . esc_html( shop_label( 'Rozmiar automatycznie ładowanych opcji', 'Autoloaded option values' ) .
            ' · ' . size_format( $runtime['autoload_bytes'], 1 ) . ' · ' . shop_label( 'Trwała pamięć obiektowa', 'Persistent object cache' ) .
            ' · ' . ( $runtime['object_cache'] ? shop_label( 'włączona', 'on' ) : shop_label( 'wyłączona', 'off' ) ) ) . '</p>';
    }
    if ( ! empty( $runtime['external_seo'] ) ) {
        echo '<p>' . esc_html( shop_label( 'Metadane obsługuje aktywna wtyczka SEO.', 'An active SEO provider manages metadata.' ) ) . '</p>';
    } elseif ( ! empty( $runtime['sitemap_url'] ) ) {
        echo '<p><a href="' . esc_url( $runtime['sitemap_url'] ) . '">' . esc_html( shop_label( 'Otwórz mapę witryny WordPress', 'Open the WordPress sitemap' ) ) . '</a></p>';
    }
    if ( $report['integrations'] ) {
        echo '<p><strong>' . esc_html( shop_label( 'Aktywne integracje', 'Detected plugins' ) ) . '</strong> · ' .
            esc_html( implode( ', ', $report['integrations'] ) ) . '</p>';
    }
    if ( ! empty( $report['structure'] ) && in_array( $report['structure'], array( 'partial', 'busy' ), true ) ) {
        echo '<p>' . esc_html( shop_label( 'Przygotowanie stron wymaga ponowienia.', 'Run page preparation again to complete the drafts.' ) ) . '</p>';
    }
    if ( class_exists( 'WC_Install' ) && current_user_can( 'edit_pages' ) ) {
        $sources = (array) get_option( 'oca_ua_sources', array() );
        foreach ( shop_source_roles() as $role => $title ) {
            $id = (int) ( $sources[ $role ] ?? 0 );
            $link = $id ? get_edit_post_link( $id, 'raw' ) : null;
            if ( $link ) {
                $status = get_post_status_object( get_post_status( $id ) );
                echo '<p><a href="' . esc_url( $link ) . '">' . esc_html( $title ) . '</a> · ' . esc_html( $status ? $status->label : '' ) . '</p>';
            }
        }
        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="oca_bridge_prepare_pages">';
        wp_nonce_field( 'oca_bridge_prepare_pages' );
        echo '<button type="submit" class="button">' . esc_html( shop_label( 'Przygotuj strony sklepu i szkice pomocy', 'Prepare shop pages and help drafts' ) ) . '</button>';
        echo '</form>';
    }
}
