<?php
/** Store operations, customer navigation and local protection. */
namespace OCA\Bridge;

defined( 'ABSPATH' ) || exit;
require_once __DIR__ . '/catalog.php';

function shop_label( string $pl, string $en ): string {
    return str_starts_with( determine_locale(), 'pl' ) ? $pl : $en;
}

function shop_enabled( string $flag, ?array $settings = null ): bool {
    $settings ??= (array) get_option( 'oca_bridge_settings', array() );
    return ! array_key_exists( $flag, $settings ) || (bool) $settings[ $flag ];
}

/** The engine registers profiles through filters; custom profiles need no mapping here. */
function shop_context(): array {
    $engine = function_exists( 'OCA\Universal\profiles' );
    $id     = $engine ? (string) get_option( 'oca_universal_active', '' ) : '';
    $pack   = $engine ? ( \OCA\Universal\profiles()[ $id ] ?? array() ) : array();
    $root   = $pack && function_exists( 'OCA\Universal\category_id' ) ? \OCA\Universal\category_id( $id, -1 ) : 0;
    return array( 'engine' => $engine, 'id' => $id, 'pack' => $pack, 'root' => $root );
}

function shop_public_page( int $id ): string {
    $page = $id > 0 ? get_post( $id ) : null;
    return $page && 'page' === $page->post_type && 'publish' === $page->post_status && '' === $page->post_password
        ? (string) get_permalink( $page ) : '';
}

function shop_links(): array {
    if ( ! function_exists( 'wc_get_page_id' ) ) {
        return array();
    }
    $links = array();
    foreach ( array( 'shop', 'cart', 'checkout', 'myaccount' ) as $role ) {
        $links[ $role ] = shop_public_page( (int) wc_get_page_id( $role ) );
    }
    if ( function_exists( 'OCA\Universal\profiles' ) && get_option( 'oca_universal_active' ) ) {
        $catalog = shop_public_page( (int) get_option( 'oca_universal_page' ) );
        if ( $catalog ) {
            $links['shop'] = $catalog;
        }
    }
    $sources = (array) get_option( 'oca_ua_sources', array() );
    foreach ( array( 'shipping', 'returns', 'contact', 'faq' ) as $role ) {
        $links[ $role ] = shop_public_page( (int) ( $sources[ $role ] ?? 0 ) );
    }
    return array_filter( $links );
}

function shop_navigation(): string {
    if ( ! shop_enabled( 'journey' ) ) {
        return '';
    }
    $links = shop_links();
    $names = array(
        'shop' => shop_label( 'Katalog', 'Catalogue' ), 'cart' => shop_label( 'Koszyk', 'Cart' ),
        'checkout' => shop_label( 'Kasa', 'Checkout' ), 'myaccount' => shop_label( 'Moje konto', 'My account' ),
        'shipping' => shop_label( 'Dostawa', 'Shipping' ), 'returns' => shop_label( 'Zwroty', 'Returns' ),
        'contact' => shop_label( 'Kontakt', 'Contact' ), 'faq' => 'FAQ',
    );
    $items = array();
    foreach ( $links as $role => $url ) {
        $items[] = '<a href="' . esc_url( $url ) . '">' . esc_html( $names[ $role ] ) . '</a>';
    }
    return $items ? '<nav data-oca-bridge-navigation aria-label="' . esc_attr( shop_label( 'Zakupy i pomoc', 'Shopping and support' ) ) . '">' .
        implode( ' <span aria-hidden="true">·</span> ', $items ) . '</nav>' : '';
}

function shop_append_catalog_navigation( string $html ): string {
    if ( ! is_singular( 'page' ) || ! in_the_loop() || ! is_main_query() || ! shop_enabled( 'journey' ) ||
        (int) get_option( 'oca_universal_page' ) !== get_queried_object_id() || str_contains( $html, 'data-oca-bridge-navigation' ) ) {
        return $html;
    }
    return $html . shop_navigation();
}

function shop_sensitive_route(): bool {
    return function_exists( 'is_cart' ) && ( is_cart() || is_checkout() || is_account_page() );
}

function shop_protect_headers(): void {
    if ( ! headers_sent() && shop_enabled( 'security' ) && shop_sensitive_route() ) {
        nocache_headers();
        send_nosniff_header();
    }
}

function shop_robots( array $robots ): array {
    if ( shop_enabled( 'security' ) && shop_sensitive_route() ) {
        unset( $robots['index'] );
        $robots['noindex'] = true;
    }
    return $robots;
}

function shop_pingback_methods( array $methods ): array {
    if ( shop_enabled( 'security' ) ) {
        unset( $methods['pingback.ping'], $methods['pingback.extensions.getPingbacks'] );
    }
    return $methods;
}

/** Preserve installation and updates while blocking the two dashboard source editors. */
function shop_editor_caps( array $caps, string $requested ): array {
    if ( in_array( $requested, array( 'edit_plugins', 'edit_themes', 'edit_files' ), true ) && shop_enabled( 'security' ) ) {
        return array( 'do_not_allow' );
    }
    return $caps;
}

function shop_runtime_status( array $settings ): array {
    $status = array();
    if ( shop_enabled( 'catalog', $settings ) ) {
        global $wpdb;
        $flags = wp_autoload_values_to_autoload();
        if ( $flags ) {
            $slots = implode( ', ', array_fill( 0, count( $flags ), '%s' ) );
            $status['autoload_bytes'] = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COALESCE(SUM(LENGTH(option_value)),0) FROM {$wpdb->options} WHERE autoload IN ($slots)", $flags
            ) );
        }
        $status['object_cache'] = wp_using_ext_object_cache();
    }
    if ( shop_enabled( 'seo', $settings ) ) {
        $status['external_seo'] = shop_external_seo();
        $sitemaps = wp_sitemaps_get_server();
        if ( ! $status['external_seo'] && $sitemaps && $sitemaps->sitemaps_enabled() ) {
            $status['sitemap_url'] = (string) get_sitemap_url( 'index' );
        }
    }
    return $status;
}

function shop_plugin_slugs(): array {
    $plugins = (array) get_option( 'active_plugins', array() );
    if ( is_multisite() ) {
        $plugins = array_merge( $plugins, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
    }
    return array_map( static fn( $path ) => strtok( (string) $path, '/' ), $plugins );
}

function shop_external_seo(): bool {
    $installed = shop_plugin_slugs();
    $owned = (bool) array_intersect( $installed, array( 'wordpress-seo', 'wordpress-seo-premium', 'seo-by-rank-math', 'seo-by-rank-math-pro',
        'all-in-one-seo-pack', 'all-in-one-seo-pack-pro', 'wp-seopress', 'wp-seopress-pro', 'autodescription', 'slim-seo', 'wpseo' ) );
    foreach ( $installed as $slug ) {
        if ( str_starts_with( $slug, 'oca-seo' ) ) {
            $owned = true;
        }
    }
    if ( is_callable( array( 'Jetpack', 'is_module_active' ) ) && \Jetpack::is_module_active( 'seo-tools' ) ) {
        $owned = true;
    }
    return (bool) apply_filters( 'oca_bridge_external_seo', $owned );
}

function shop_description(): string {
    if ( ! is_singular() || ! shop_enabled( 'seo' ) || shop_external_seo() ) {
        return '';
    }
    $post = get_queried_object();
    if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status || '' !== $post->post_password ) {
        return '';
    }
    $copy = '';
    if ( 'product' === $post->post_type && function_exists( 'wc_get_product' ) ) {
        $product = wc_get_product( $post->ID );
        if ( $product && 'hidden' !== $product->get_catalog_visibility() ) {
            $copy = $product->get_short_description() ?: $product->get_description();
        }
    } elseif ( 'page' === $post->post_type && $post->ID === (int) get_option( 'oca_universal_page' ) ) {
        $copy = shop_context()['pack']['description'] ?? '';
    }
    $copy = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( strip_shortcodes( $copy ), true ) ) ?? '' );
    return wp_html_excerpt( html_entity_decode( $copy, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), 155, '…' );
}

function shop_head(): void {
    $description = shop_description();
    if ( '' !== $description ) {
        echo '<meta name="description" content="' . esc_attr( $description ) . '">' . "\n";
    }
}

function shop_check_shipping(): bool {
    if ( ! function_exists( 'wc_shipping_enabled' ) || ! wc_shipping_enabled() ) {
        return false;
    }
    global $wpdb;
    // One indexed existence query covers explicit zones and zone 0 without loading shipping method objects.
    return (bool) $wpdb->get_var( "SELECT 1 FROM {$wpdb->prefix}woocommerce_shipping_zone_methods WHERE is_enabled = 1 LIMIT 1" );
}

function shop_checks( array $settings ): array {
    $checks = array();
    if ( shop_enabled( 'journey', $settings ) && function_exists( 'WC' ) ) {
        $links = shop_links();
        foreach ( array( 'shop', 'cart', 'checkout', 'myaccount' ) as $role ) {
            $checks[ $role ] = ! empty( $links[ $role ] );
        }
        $checks['shipping'] = shop_check_shipping();
        $checks['gateway']  = false;
        foreach ( WC()->payment_gateways()->payment_gateways() as $gateway ) {
            if ( 'yes' === $gateway->enabled ) {
                $checks['gateway'] = true;
                break;
            }
        }
    }
    if ( shop_enabled( 'seo', $settings ) ) {
        $checks['indexing'] = '1' === (string) get_option( 'blog_public' );
    }
    if ( shop_enabled( 'security', $settings ) ) {
        $checks['https']     = 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME );
        $checks['debug']     = ! WP_DEBUG || ! WP_DEBUG_DISPLAY;
        $checks['editor']    = in_array( 'do_not_allow', map_meta_cap( 'edit_plugins', 0 ), true );
        if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
            $checks['checkout_limit'] = \Automattic\WooCommerce\Utilities\FeaturesUtil::feature_is_enabled( 'rate_limit_checkout' );
        }
        $updates = get_site_transient( 'update_plugins' );
        if ( is_object( $updates ) && isset( $updates->last_checked ) ) {
            $checks['updates'] = empty( $updates->response ) && ( time() - $updates->last_checked < 2 * DAY_IN_SECONDS );
        }
    }
    return $checks;
}

function shop_current_integrations(): array {
    $plugins = shop_plugin_slugs();
    $list = array(
        'Site Kit' => 'google-site-kit', 'MailPoet' => 'mailpoet', 'Complianz' => 'complianz-gdpr',
        'Jetpack' => 'jetpack', 'OCA Shopping Assistant' => 'oca-universal-shopping-assistant', 'Akismet' => 'akismet',
        'OCA Universal Store Engine' => 'oca-store-engine',
    );
    return array_keys( array_filter( $list, static fn( $slug ) => in_array( $slug, $plugins, true ) ) );
}

function shop_register(): void {
    add_shortcode( 'oca_store_tools', __NAMESPACE__ . '\shop_navigation' );
    add_action( 'woocommerce_after_single_product', static function () {
        echo shop_navigation(); // Escaped when assembled.
    } );
    add_filter( 'the_content', __NAMESPACE__ . '\shop_append_catalog_navigation', 25 );
    add_action( 'wp_head', __NAMESPACE__ . '\shop_head', 7 );
    add_filter( 'wp_robots', __NAMESPACE__ . '\shop_robots' );
    add_filter( 'map_meta_cap', __NAMESPACE__ . '\shop_editor_caps', 10, 2 );
    add_filter( 'xmlrpc_methods', __NAMESPACE__ . '\shop_pingback_methods' );
    add_action( 'template_redirect', __NAMESPACE__ . '\shop_protect_headers' );
    add_action( 'oca_bridge_catalog_batch', __NAMESPACE__ . '\shop_continue' );
    add_action( 'add_option_oca_universal_active', __NAMESPACE__ . '\shop_profile_changed' );
    add_action( 'update_option_oca_universal_active', __NAMESPACE__ . '\shop_profile_changed' );
    add_action( 'admin_post_oca_bridge_prepare_pages', __NAMESPACE__ . '\shop_prepare_pages' );
}

function shop_existing_page( int $id ): bool {
    $post = $id > 0 ? get_post( $id ) : null;
    return $post && 'page' === $post->post_type && 'trash' !== $post->post_status;
}

/** Use the current WooCommerce templates and preserve every existing live or draft assignment. */
function shop_seed_core_pages(): void {
    $missing = array();
    foreach ( array( 'shop', 'cart', 'checkout', 'myaccount' ) as $role ) {
        if ( ! shop_existing_page( (int) get_option( 'woocommerce_' . $role . '_page_id' ) ) ) {
            $missing[ $role ] = true;
        }
    }
    if ( ! $missing ) {
        return;
    }
    $definitions = array();
    $restrict = static function ( $pages ) use ( $missing, &$definitions ) {
        $pages = array_intersect_key( $pages, $missing );
        foreach ( $pages as $page ) {
            $definitions[ $page['name'] ] = $page;
        }
        return $pages;
    };
    $candidate = static function ( $found, $slug ) use ( &$definitions ) {
        if ( $found || ! isset( $definitions[ $slug ] ) ) {
            return $found;
        }
        $old = get_page_by_path( $slug, OBJECT, 'page' );
        if ( $old && shop_existing_page( $old->ID ) ) {
            return $old->ID;
        }
        // WooCommerce can resurrect discarded matching content. Create a fresh native page instead.
        $page = $definitions[ $slug ];
        $data = array(
            'post_type' => 'page', 'post_status' => 'publish', 'post_name' => $slug,
            'post_title' => $page['title'], 'post_content' => $page['content'], 'comment_status' => 'closed',
        );
        $id = wp_insert_post( $data, true );
        if ( is_wp_error( $id ) || ! $id ) {
            throw new \RuntimeException( shop_label( 'Nie udało się utworzyć strony WooCommerce.', 'Could not create a WooCommerce page.' ) );
        }
        do_action( 'woocommerce_page_created', $id, $data );
        return $id;
    };
    add_filter( 'woocommerce_create_pages', $restrict, PHP_INT_MAX );
    add_filter( 'woocommerce_create_page_id', $candidate, PHP_INT_MAX, 2 );
    try {
        \WC_Install::create_pages();
    } finally {
        remove_filter( 'woocommerce_create_pages', $restrict, PHP_INT_MAX );
        remove_filter( 'woocommerce_create_page_id', $candidate, PHP_INT_MAX );
    }
}

function shop_source_roles(): array {
    return array(
        'shipping' => shop_label( 'Dostawa i odbiór', 'Shipping and collection' ),
        'returns' => shop_label( 'Zwroty i reklamacje', 'Returns and complaints' ),
        'contact' => shop_label( 'Kontakt ze sklepem', 'Contact the store' ),
        'faq' => shop_label( 'Pytania klientów', 'Customer questions' ),
    );
}

/** Only an explicitly assigned or newly drafted source is eligible for the customer's help navigation. */
function shop_seed_sources(): string {
    $ids = (array) get_option( 'oca_ua_sources', array() );
    if ( ! shop_existing_page( (int) ( $ids['returns'] ?? 0 ) ) ) {
        $returns = (int) get_option( 'woocommerce_refund_returns_page_id' );
        if ( shop_existing_page( $returns ) ) {
            $ids['returns'] = $returns;
            update_option( 'oca_ua_sources', $ids, false );
        }
    }
    if ( function_exists( 'OCA\UniversalAssistant\studio_seed_pages' ) ) {
        return \OCA\UniversalAssistant\studio_seed_pages();
    }
    $notes = array(
        'shipping' => shop_label( 'Uzupełnij obszary, przewoźników, terminy i ceny skonfigurowane w WooCommerce.', 'Describe the destinations, carriers, lead times and fees configured in WooCommerce.' ),
        'returns' => shop_label( 'Wpisz zatwierdzone warunki zwrotów i sposób zgłaszania reklamacji.', 'Enter your approved returns policy and explain how a customer can make a complaint.' ),
        'contact' => shop_label( 'Dodaj publiczne dane kontaktowe i godziny obsługi sklepu.', 'Add the public contact details and service hours of your store.' ),
        'faq' => shop_label( 'Uzupełnij odpowiedzi o produktach, wariantach, dostawie i płatnościach.', 'Add answers about your products, variations, shipping and payment options.' ),
    );
    foreach ( shop_source_roles() as $role => $title ) {
        if ( shop_existing_page( (int) ( $ids[ $role ] ?? 0 ) ) ) {
            continue;
        }
        $existing = get_posts( array(
            'post_type' => 'page', 'post_status' => array( 'publish', 'draft', 'pending', 'private', 'future' ),
            'numberposts' => 1, 'fields' => 'ids', 'meta_key' => '_oca_ua_seed_role', 'meta_value' => $role,
        ) );
        $id = $existing ? (int) $existing[0] : wp_insert_post( array(
            'post_type' => 'page', 'post_status' => 'draft', 'post_title' => $title,
            'post_content' => '<!-- wp:paragraph --><p>' . esc_html( $notes[ $role ] ) . '</p><!-- /wp:paragraph -->',
            'meta_input' => array( '_oca_ua_seed_role' => $role ),
        ), true );
        if ( is_wp_error( $id ) || ! $id ) {
            return 'partial';
        }
        $ids[ $role ] = $id;
        update_option( 'oca_ua_sources', $ids, false );
    }
    return 'drafts';
}

function shop_structure(): string {
    if ( ! class_exists( 'WC_Install' ) ) {
        return 'no-woo';
    }
    $lock = 'oca_bridge_structure_lock';
    $token = shop_lock( $lock );
    if ( '' === $token ) {
        return 'busy';
    }
    try {
        shop_seed_core_pages();
        return shop_seed_sources();
    } finally {
        global $wpdb;
        $wpdb->delete( $wpdb->options, array( 'option_name' => $lock, 'option_value' => $token ) );
    }
}

function shop_prepare_pages(): void {
    if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! current_user_can( 'manage_options' ) || ! current_user_can( 'edit_pages' ) ) {
        wp_die( esc_html( shop_label( 'Brak uprawnień.', 'Permission denied.' ) ), '', array( 'response' => 403 ) );
    }
    check_admin_referer( 'oca_bridge_prepare_pages' );
    if ( class_exists( 'WC_Install' ) ) {
        shop_structure();
    }
    wp_safe_redirect( wp_get_referer() ?: admin_url( 'tools.php' ) );
    exit;
}
