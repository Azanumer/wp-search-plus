<?php
/**
 * Plugin Name:       WP Search Plus
 * Plugin URI:        https://github.com/Azanumer/wp-search-plus
 * Description:       Better native WordPress search — searches post meta and taxonomy terms too, weights title matches above content matches, and can exclude password-protected posts. No extra tables, no re-indexing.
 * Version:           1.0.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Azanumer
 * Author URI:        https://github.com/Azanumer
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wp-search-plus
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'WSP_VERSION', '1.0.0' );
define( 'WSP_OPTION', 'wsp_settings' );

/**
 * Default settings.
 *
 * @return array
 */
function wsp_default_settings() {
    return array(
        'post_types'        => array( 'post', 'page' ),
        'search_meta'       => 1,
        'search_terms'      => 0,
        'exclude_protected' => 1,
        'title_boost'       => 1,
    );
}

/**
 * Get the merged settings array.
 *
 * @return array
 */
function wsp_get_settings() {
    $settings = get_option( WSP_OPTION, array() );
    if ( ! is_array( $settings ) ) {
        $settings = array();
    }

    return array_merge( wsp_default_settings(), $settings );
}

/**
 * Is this a front-end search query we should enhance?
 *
 * @param WP_Query $query Query object.
 * @return bool
 */
function wsp_is_enhanced_search( $query ) {
    if ( is_admin() ) {
        return false;
    }
    if ( ! $query->is_search() ) {
        return false;
    }
    if ( ! $query->is_main_query() ) {
        return false;
    }

    return ( '' !== trim( (string) $query->get( 's' ) ) );
}

/**
 * Search terms for the query, split the way WordPress does.
 *
 * @param WP_Query $query Query object.
 * @return string[]
 */
function wsp_search_terms( $query ) {
    $terms = $query->get( 'search_terms' );
    if ( is_array( $terms ) && ! empty( $terms ) ) {
        return array_values( array_filter( array_map( 'trim', $terms ) ) );
    }

    // Fallback if parse_search has not populated search_terms yet.
    $raw = trim( (string) $query->get( 's' ) );
    if ( '' === $raw ) {
        return array();
    }

    return preg_split( '/\s+/', $raw );
}

/**
 * Build the LIKE fragments for one term across the searched fields.
 *
 * Returns array( 'where' => string with %s placeholders, 'values' => string[] ).
 *
 * @param string $term Search term.
 * @return array
 */
function wsp_term_fragments( $term ) {
    global $wpdb;

    $like   = '%' . $wpdb->esc_like( $term ) . '%';
    $fields = array(
        "{$wpdb->posts}.post_title LIKE %s",
        "{$wpdb->posts}.post_excerpt LIKE %s",
        "{$wpdb->posts}.post_content LIKE %s",
    );
    $values = array( $like, $like, $like );

    $settings = wsp_get_settings();

    if ( ! empty( $settings['search_meta'] ) ) {
        $fields[] = "{$wpdb->postmeta}.meta_value LIKE %s";
        $values[] = $like;
    }

    if ( ! empty( $settings['search_terms'] ) ) {
        $fields[] = "{$wpdb->terms}.name LIKE %s";
        $values[] = $like;
    }

    return array(
        'where'  => '(' . implode( ' OR ', $fields ) . ')',
        'values' => $values,
    );
}

/**
 * Replace the default search SQL with the enhanced version.
 *
 * Each search term must match somewhere (AND across terms), and any field
 * may satisfy a term (OR across fields) — the same semantics as core search.
 *
 * @param string   $search Current search SQL.
 * @param WP_Query $query  Query object.
 * @return string
 */
function wsp_filter_posts_search( $search, $query ) {
    global $wpdb;

    if ( ! wsp_is_enhanced_search( $query ) ) {
        return $search;
    }

    $terms = wsp_search_terms( $query );
    if ( empty( $terms ) ) {
        return $search;
    }

    $parts  = array();
    $values = array();

    foreach ( $terms as $term ) {
        $frag     = wsp_term_fragments( $term );
        $parts[]  = $frag['where'];
        $values   = array_merge( $values, $frag['values'] );
    }

    $sql = ' AND (' . implode( ' AND ', $parts ) . ')';

    $settings = wsp_get_settings();
    if ( ! empty( $settings['exclude_protected'] ) ) {
        $sql .= " AND {$wpdb->posts}.post_password = ''";
    }

    return $wpdb->prepare( $sql, $values );
}

/**
 * Add the joins the enhanced search needs (postmeta / taxonomy terms).
 *
 * @param string   $join  Current JOIN SQL.
 * @param WP_Query $query Query object.
 * @return string
 */
function wsp_filter_posts_join( $join, $query ) {
    global $wpdb;

    if ( ! wsp_is_enhanced_search( $query ) ) {
        return $join;
    }

    $settings = wsp_get_settings();

    if ( ! empty( $settings['search_meta'] ) ) {
        $join .= " LEFT JOIN {$wpdb->postmeta} ON ({$wpdb->posts}.ID = {$wpdb->postmeta}.post_id)";
    }

    if ( ! empty( $settings['search_terms'] ) ) {
        $join .= " LEFT JOIN {$wpdb->term_relationships} ON ({$wpdb->posts}.ID = {$wpdb->term_relationships}.object_id)";
        $join .= " LEFT JOIN {$wpdb->term_taxonomy} ON ({$wpdb->term_relationships}.term_taxonomy_id = {$wpdb->term_taxonomy}.term_taxonomy_id)";
        $join .= " LEFT JOIN {$wpdb->terms} ON ({$wpdb->term_taxonomy}.term_id = {$wpdb->terms}.term_id)";
    }

    return $join;
}

/**
 * Add a relevance score column: title 3, excerpt 2, content 1 per term.
 *
 * @param string   $fields Current SELECT fields.
 * @param WP_Query $query  Query object.
 * @return string
 */
function wsp_filter_posts_fields( $fields, $query ) {
    global $wpdb;

    if ( ! wsp_is_enhanced_search( $query ) ) {
        return $fields;
    }

    $settings = wsp_get_settings();
    if ( empty( $settings['title_boost'] ) ) {
        return $fields;
    }

    $terms = wsp_search_terms( $query );
    if ( empty( $terms ) ) {
        return $fields;
    }

    $cases  = array();
    $values = array();

    foreach ( $terms as $term ) {
        $like     = '%' . $wpdb->esc_like( $term ) . '%';
        $cases[]  = "(CASE WHEN {$wpdb->posts}.post_title LIKE %s THEN 3 WHEN {$wpdb->posts}.post_excerpt LIKE %s THEN 2 WHEN {$wpdb->posts}.post_content LIKE %s THEN 1 ELSE 0 END)";
        $values[] = $like;
        $values[] = $like;
        $values[] = $like;
    }

    $score = $wpdb->prepare( '(' . implode( ' + ', $cases ) . ') AS wsp_score', $values );

    return $fields . ', ' . $score;
}

/**
 * Order by the relevance score first, then newest first.
 *
 * @param string   $orderby Current ORDER BY SQL.
 * @param WP_Query $query   Query object.
 * @return string
 */
function wsp_filter_posts_orderby( $orderby, $query ) {
    global $wpdb;

    if ( ! wsp_is_enhanced_search( $query ) ) {
        return $orderby;
    }

    $settings = wsp_get_settings();
    if ( empty( $settings['title_boost'] ) ) {
        return $orderby;
    }

    if ( empty( wsp_search_terms( $query ) ) ) {
        return $orderby;
    }

    return "wsp_score DESC, {$wpdb->posts}.post_date DESC";
}

/**
 * DISTINCT is required once postmeta / term joins can duplicate rows.
 *
 * @param string   $distinct Current DISTINCT SQL.
 * @param WP_Query $query    Query object.
 * @return string
 */
function wsp_filter_posts_distinct( $distinct, $query ) {
    if ( ! wsp_is_enhanced_search( $query ) ) {
        return $distinct;
    }

    $settings = wsp_get_settings();
    if ( ! empty( $settings['search_meta'] ) || ! empty( $settings['search_terms'] ) ) {
        return 'DISTINCT';
    }

    return $distinct;
}

/**
 * Limit front-end search to the post types chosen in settings.
 *
 * @param WP_Query $query Query object.
 * @return void
 */
function wsp_filter_pre_get_posts( $query ) {
    if ( is_admin() || ! $query->is_main_query() || ! $query->is_search() ) {
        return;
    }

    $settings   = wsp_get_settings();
    $post_types = array_filter( (array) $settings['post_types'] );
    if ( ! empty( $post_types ) ) {
        $query->set( 'post_type', $post_types );
    }
}

add_filter( 'posts_search', 'wsp_filter_posts_search', 10, 2 );
add_filter( 'posts_join', 'wsp_filter_posts_join', 10, 2 );
add_filter( 'posts_fields', 'wsp_filter_posts_fields', 10, 2 );
add_filter( 'posts_orderby', 'wsp_filter_posts_orderby', 10, 2 );
add_filter( 'posts_distinct', 'wsp_filter_posts_distinct', 10, 2 );
add_action( 'pre_get_posts', 'wsp_filter_pre_get_posts' );

/**
 * Settings page under Settings → Search Plus.
 *
 * @return void
 */
function wsp_settings_page() {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'wp-search-plus' ) );
    }

    if ( isset( $_POST['wsp_save'] ) ) {
        check_admin_referer( 'wsp_save_settings' );

        $post_types = array();
        if ( isset( $_POST['wsp_post_types'] ) && is_array( $_POST['wsp_post_types'] ) ) {
            $allowed = array_keys( get_post_types( array( 'public' => true ), 'names' ) );
            foreach ( $_POST['wsp_post_types'] as $type ) {
                $type = sanitize_key( wp_unslash( $type ) );
                if ( in_array( $type, $allowed, true ) ) {
                    $post_types[] = $type;
                }
            }
        }

        $settings = array(
            'post_types'        => $post_types,
            'search_meta'       => isset( $_POST['wsp_search_meta'] ) ? 1 : 0,
            'search_terms'      => isset( $_POST['wsp_search_terms'] ) ? 1 : 0,
            'exclude_protected' => isset( $_POST['wsp_exclude_protected'] ) ? 1 : 0,
            'title_boost'       => isset( $_POST['wsp_title_boost'] ) ? 1 : 0,
        );

        update_option( WSP_OPTION, $settings );

        echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'wp-search-plus' ) . '</p></div>';
    }

    $settings   = wsp_get_settings();
    $post_types = get_post_types( array( 'public' => true ), 'objects' );

    ?>
    <div class="wrap">
        <h1><?php esc_html_e( 'Search Plus', 'wp-search-plus' ); ?></h1>
        <p><?php esc_html_e( 'These settings apply to the main front-end search only. Admin search and custom WP_Query searches are untouched.', 'wp-search-plus' ); ?></p>
        <form method="post" action="">
            <?php wp_nonce_field( 'wsp_save_settings' ); ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php esc_html_e( 'Search these post types', 'wp-search-plus' ); ?></th>
                    <td>
                        <?php foreach ( $post_types as $type ) : ?>
                            <label>
                                <input type="checkbox" name="wsp_post_types[]" value="<?php echo esc_attr( $type->name ); ?>" <?php checked( in_array( $type->name, (array) $settings['post_types'], true ) ); ?> />
                                <?php echo esc_html( $type->labels->singular_name ); ?>
                            </label><br />
                        <?php endforeach; ?>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Search custom fields', 'wp-search-plus' ); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="wsp_search_meta" value="1" <?php checked( $settings['search_meta'], 1 ); ?> />
                            <?php esc_html_e( 'Match the search term against post meta values (e.g. price, SKU, custom fields).', 'wp-search-plus' ); ?>
                        </label>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Search taxonomy terms', 'wp-search-plus' ); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="wsp_search_terms" value="1" <?php checked( $settings['search_terms'], 1 ); ?> />
                            <?php esc_html_e( 'Match the search term against category / tag names.', 'wp-search-plus' ); ?>
                        </label>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Exclude password-protected posts', 'wp-search-plus' ); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="wsp_exclude_protected" value="1" <?php checked( $settings['exclude_protected'], 1 ); ?> />
                            <?php esc_html_e( 'Keep password-protected posts out of search results.', 'wp-search-plus' ); ?>
                        </label>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Title-weighted relevance', 'wp-search-plus' ); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="wsp_title_boost" value="1" <?php checked( $settings['title_boost'], 1 ); ?> />
                            <?php esc_html_e( 'Rank title matches first, then excerpts, then content. Off = newest first, like core search.', 'wp-search-plus' ); ?>
                        </label>
                    </td>
                </tr>
            </table>
            <?php submit_button( __( 'Save Settings', 'wp-search-plus' ), 'primary', 'wsp_save' ); ?>
        </form>
    </div>
    <?php
}

/**
 * Register the settings page.
 *
 * @return void
 */
function wsp_register_settings_page() {
    add_options_page(
        __( 'Search Plus', 'wp-search-plus' ),
        __( 'Search Plus', 'wp-search-plus' ),
        'manage_options',
        'wp-search-plus',
        'wsp_settings_page'
    );
}
add_action( 'admin_menu', 'wsp_register_settings_page' );
