<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Devuelve todas las categorías del site (taxonomía "category") como un array
 * de objetos con: id, name, slug, parent, lang.
 */
function kaku_detect_categories() {
    $terms = kaku_terms_in_all_languages( 'category' );

    // Excluimos la categoría por defecto de WP ("Uncategorized" o equivalente).
    $default_id = (int) get_option( 'default_category' );

    $out = [];
    foreach ( $terms as $t ) {
        if ( (int) $t->term_id === $default_id ) {
            continue;
        }
        $out[] = [
            'id'     => (int) $t->term_id,
            'name'   => $t->name,
            'slug'   => $t->slug,
            'parent' => (int) $t->parent,
            'lang'   => kaku_get_term_language( $t ),
        ];
    }

    return $out;
}

/**
 * Todos los términos de una taxonomía, en todos los idiomas del sitio. Los dos
 * multilingües acotan `get_terms` al idioma con el que se trabaja en el escritorio:
 * Polylang lo deja de hacer con `lang` vacío, y WPML solo con su idioma pasado a
 * «todos» mientras dura la consulta.
 *
 * @return WP_Term[]
 */
function kaku_terms_in_all_languages( string $taxonomy ): array {
    $wpml_language = null;

    if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
        $wpml_language = apply_filters( 'wpml_current_language', null );
        do_action( 'wpml_switch_language', 'all' );
    }

    $terms = get_terms( [
        'taxonomy'   => $taxonomy,
        'hide_empty' => false,
        'lang'       => '',
    ] );

    if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
        do_action( 'wpml_switch_language', $wpml_language );
    }

    if ( is_wp_error( $terms ) || ! is_array( $terms ) ) {
        return [];
    }

    return $terms;
}

/**
 * Devuelve el idioma de un término según el plugin multilingüe activo, o null.
 * WPML identifica los términos por su `term_taxonomy_id`, no por su id.
 */
function kaku_get_term_language( WP_Term $term ) {
    // Polylang
    if ( function_exists( 'pll_get_term_language' ) ) {
        $lang = pll_get_term_language( (int) $term->term_id, 'slug' );
        return $lang ?: null;
    }

    // WPML
    if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
        $info = apply_filters( 'wpml_element_language_code', null, [
            'element_id'   => (int) $term->term_taxonomy_id,
            'element_type' => $term->taxonomy,
        ] );
        return is_string( $info ) && $info !== '' ? $info : null;
    }

    return null;
}

/**
 * Asigna categorías a un post recién creado. Filtra ids no válidos y ya existentes
 * en la taxonomía "category". Si no se pasan ids, no toca nada (WP usará la default).
 *
 * @param int        $post_id
 * @param array|null $category_ids
 */
function kaku_assign_post_categories( $post_id, $category_ids ) {
    if ( ! is_array( $category_ids ) || empty( $category_ids ) ) {
        return;
    }

    $clean = [];
    foreach ( $category_ids as $id ) {
        $id = (int) $id;
        if ( $id > 0 && term_exists( $id, 'category' ) ) {
            $clean[] = $id;
        }
    }

    if ( ! empty( $clean ) ) {
        wp_set_post_categories( $post_id, $clean, false );
    }
}

/**
 * Manda a Kaku la lista completa de categorías. Con `$wait` espera la respuesta y
 * devuelve si Kaku la aceptó; sin él la manda sin esperar y devuelve false.
 */
function kaku_send_categories( array $categories, bool $wait ): bool {
    $response = wp_remote_post( KAKU_BACKEND_URL . '/api/sync-categories', [
        'timeout'  => $wait ? 5 : 10,
        'blocking' => $wait,
        'headers'  => [
            'Accept'        => 'application/json',
            'Authorization' => 'Bearer ' . get_option( 'kaku_api_key' ),
        ],
        'body'     => [
            'uuid'       => get_option( 'kaku_site_uuid' ),
            'categories' => $categories,
        ],
    ] );

    if ( ! $wait || is_wp_error( $response ) ) {
        return false;
    }

    $code = (int) wp_remote_retrieve_response_code( $response );

    return $code >= 200 && $code < 300;
}

/**
 * Avisa a Kaku al crear, editar o borrar una categoría. Sin esperar la respuesta:
 * va dentro del guardado del término. No da el envío por confirmado; eso lo hace
 * la comprobación del escritorio (`kaku_maybe_sync_categories`), que lo repite si
 * no llegó.
 */
function kaku_sync_categories() {
    if ( ! kaku_is_connected() ) {
        return;
    }

    kaku_send_categories( kaku_detect_categories(), false );
}

// Los hooks de la taxonomía ya son solo de categorías, y la función no necesita
// ningún argumento: manda la lista entera, que al borrar ya no lleva el término.
add_action( 'created_category', 'kaku_sync_categories', 10, 0 );
add_action( 'edited_category',  'kaku_sync_categories', 10, 0 );
add_action( 'delete_category',  'kaku_sync_categories', 10, 0 );

/** Lo último que Kaku confirmó haber recibido de las categorías. */
define( 'KAKU_CATEGORIES_HASH', 'kaku_categories_hash' );

/** Marca de espera entre dos comprobaciones de las categorías desde el escritorio. */
define( 'KAKU_CATEGORIES_CHECK', 'kaku_categories_checked' );

/**
 * Sync defensivo desde el escritorio: si las categorías no son las que Kaku confirmó
 * por última vez, se las manda esperando la respuesta, y solo un 2xx las da por
 * entregadas. Cubre los cambios hechos por WP-CLI o por plugins que no disparan los
 * hooks, y los avisos de los hooks que no llegaron. Se comprueba como mucho una vez
 * cada `KAKU_SYNC_CHECK_INTERVAL`, también cuando Kaku no responde.
 */
function kaku_maybe_sync_categories() {
    if ( ! kaku_is_connected() || ! kaku_sync_check_due( KAKU_CATEGORIES_CHECK ) ) {
        return;
    }

    $categories = kaku_detect_categories();
    $hash       = md5( wp_json_encode( $categories ) );

    if ( get_option( KAKU_CATEGORIES_HASH ) === $hash ) {
        return;
    }

    if ( kaku_send_categories( $categories, true ) ) {
        update_option( KAKU_CATEGORIES_HASH, $hash );
    }
}
add_action( 'admin_init', 'kaku_maybe_sync_categories' );
