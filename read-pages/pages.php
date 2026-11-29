<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * GET /kaku/v1/pages — listado paginado para sincronizar site_pages: entradas,
 * páginas y, con WooCommerce activo, productos.
 *   ?per_page=100   (1..200, default 100)
 *   ?page=1         (default 1)
 *
 * Envelope: { data, page, per_page, total, total_pages }.
 */
add_action( 'rest_api_init', function () {
    register_rest_route( 'kaku/v1', '/pages', [
        'methods'             => 'GET',
        'callback'            => 'kaku_handle_get_pages',
        'permission_callback' => 'kaku_rest_permission',
    ] );
} );

/**
 * GET /kaku/v1/excluded-pages — IDs de las páginas reservadas de este WordPress.
 *
 * El crawler del Link Optimizer no puede usar /kaku/v1/pages (necesita el HTML
 * del contenido, que ese endpoint no sirve) y va directo a la REST de WordPress,
 * que no conoce este filtro. Con esta lista puede excluirlas igualmente, así que
 * carrito, checkout o "mi cuenta" no entran al análisis de enlaces sin depender
 * de adivinar sus slugs — que cambian con el idioma de la tienda.
 */
add_action( 'rest_api_init', function () {
    register_rest_route( 'kaku/v1', '/excluded-pages', [
        'methods'             => 'GET',
        'callback'            => 'kaku_handle_get_excluded_pages',
        'permission_callback' => 'kaku_rest_permission',
    ] );
} );

function kaku_handle_get_excluded_pages( WP_REST_Request $request ) {
    return rest_ensure_response( [ 'ids' => kaku_excluded_page_ids() ] );
}

/**
 * Los tipos de contenido que Kaku lista y trabaja: entradas, páginas y, con
 * WooCommerce activo, productos.
 *
 * @return string[]
 */
function kaku_listed_post_types(): array {
    $types = [ 'post', 'page' ];
    if ( class_exists( 'WooCommerce' ) ) {
        $types[] = 'product';
    }

    return $types;
}

function kaku_is_listed_post_type( string $post_type ): bool {
    return in_array( $post_type, kaku_listed_post_types(), true );
}

function kaku_handle_get_pages( WP_REST_Request $request ) {
    $per_page = max( 1, min( 200, absint( $request->get_param( 'per_page' ) ) ?: 100 ) );
    $page     = max( 1, absint( $request->get_param( 'page' ) ) ?: 1 );

    // Orden por ID: el consumidor pagina por offset chunk a chunk, y el orden
    // debe ser inmutable entre peticiones. Ordenar por fecha de modificación se
    // reordena si alguien edita un post a mitad de recorrido, desplazando la
    // ventana: una página puede saltarse (y el sync la daría por borrada) o
    // duplicarse. Los IDs nunca cambian, así que el recorrido es estable.
    // Todos los idiomas: cada traducción es una fila propia en Kaku, y sin
    // anular el filtro del multilingüe el sync solo vería el idioma por defecto.
    // Con WooCommerce activo los productos también se sincronizan. Lo que no
    // trabaja productos los excluye en su propia consulta.
    $query_args = kaku_all_languages_query_args( [
        'post_type'      => kaku_listed_post_types(),
        'post_status'    => [ 'publish', 'draft' ],
        'posts_per_page' => $per_page,
        'paged'          => $page,
        'orderby'        => 'ID',
        'order'          => 'ASC',
    ] );

    $excluded_ids = kaku_excluded_page_ids();
    if ( ! empty( $excluded_ids ) ) {
        $query_args['post__not_in'] = $excluded_ids;
    }

    $query = new WP_Query( $query_args );

    $results = [];
    foreach ( $query->posts as $post ) {
        $results[] = [
            'id'               => $post->ID,
            'post_type'        => $post->post_type,
            'title'            => $post->post_title,
            'slug'             => $post->post_name,
            'url'              => get_permalink( $post->ID ),
            'last_modified'    => $post->post_modified,
            'status'           => $post->post_status,
            'lang'             => kaku_get_post_language( $post->ID ),
            'page_builder'     => kaku_detect_post_page_builder( $post ),
            'meta_title'       => kaku_get_seo_meta_title( $post->ID ) ?: null,
            'meta_description' => kaku_get_seo_meta_description( $post->ID ) ?: null,
        ];
    }

    return rest_ensure_response( [
        'data'        => $results,
        'page'        => $page,
        'per_page'    => $per_page,
        'total'       => (int) $query->found_posts,
        'total_pages' => (int) $query->max_num_pages,
    ] );
}

/**
 * IDs de páginas reservadas que no deben sincronizarse: WooCommerce auto-genera
 * Shop/Cart/Checkout/My Account/Terms/Refund & Returns y WP registra la página
 * de privacidad — todas son funcionales, no contenido SEO accionable.
 * Filtro `kaku_excluded_page_ids` para que sitios concretos amplíen la lista.
 */
function kaku_excluded_page_ids(): array {
    $ids = [];

    // Las opciones de WC persisten en wp_options aunque el plugin esté
    // desactivado: si la opción tiene un ID válido, esa página sigue siendo
    // ruido y hay que ignorarla.
    $option_keys = [
        'woocommerce_shop_page_id',
        'woocommerce_cart_page_id',
        'woocommerce_checkout_page_id',
        'woocommerce_myaccount_page_id',
        'woocommerce_terms_page_id',
        'woocommerce_refund_returns_page_id',
        'wp_page_for_privacy_policy',
    ];
    foreach ( $option_keys as $opt ) {
        $val = (int) get_option( $opt );
        if ( $val > 0 ) $ids[] = $val;
    }

    $ids = array_filter( array_map( 'intval', (array) apply_filters( 'kaku_excluded_page_ids', $ids ) ) );

    // En un sitio multilingüe cada página reservada tiene su traducción (el
    // carrito en inglés, la privacidad en francés), y es tan poco contenido
    // como el original. Las opciones guardan solo el ID de uno de los idiomas.
    foreach ( $ids as $id ) {
        foreach ( kaku_get_post_translation_ids( $id ) as $sibling_id ) {
            $ids[] = $sibling_id;
        }
    }

    return array_values( array_unique( array_filter( $ids ) ) );
}

/**
 * IDs de las traducciones vinculadas del post, sin el propio post. Vacío si no
 * hay plugin multilingüe o el post no tiene traducciones.
 *
 * @return int[]
 */
function kaku_get_post_translation_ids( $post_id ): array {
    $ids = [];

    if ( function_exists( 'pll_get_post_translations' ) ) {
        $translations = pll_get_post_translations( $post_id );

        foreach ( is_array( $translations ) ? $translations : [] as $tid ) {
            $ids[] = (int) $tid;
        }
    } elseif ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
        $type = get_post_type( $post_id );
        $trid = apply_filters( 'wpml_element_trid', null, $post_id, "post_{$type}" );
        $translations = $trid ? apply_filters( 'wpml_get_element_translations', null, $trid, "post_{$type}" ) : null;

        foreach ( is_array( $translations ) ? $translations : [] as $entry ) {
            $ids[] = is_object( $entry ) ? (int) ( $entry->element_id ?? 0 ) : 0;
        }
    }

    return array_values( array_filter( array_unique( $ids ), static function ( int $id ) use ( $post_id ): bool {
        return $id > 0 && $id !== (int) $post_id;
    } ) );
}

/**
 * Idioma del post según el plugin de traducciones activo. Devuelve null si el
 * site no tiene plugin multilingüe (caso de la mayoría — el frontend lo trata
 * como "idioma único" y no aplica filtros de idioma).
 */
function kaku_get_post_language( $post_id ) {
    if ( function_exists( 'pll_get_post_language' ) ) {
        $code = pll_get_post_language( $post_id, 'slug' );
        return $code ?: null;
    }

    if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
        $details = apply_filters( 'wpml_post_language_details', null, $post_id );
        return is_array( $details ) && ! empty( $details['language_code'] )
            ? (string) $details['language_code']
            : null;
    }

    return null;
}

function kaku_get_seo_meta_title( $post_id ) {
    // Yoast SEO
    if ( defined( 'WPSEO_VERSION' ) ) {
        $val = get_post_meta( $post_id, '_yoast_wpseo_title', true );
        if ( $val ) return $val;
    }

    // Rank Math
    if ( defined( 'RANK_MATH_VERSION' ) ) {
        $val = get_post_meta( $post_id, 'rank_math_title', true );
        if ( $val ) return $val;
    }

    // AIOSEO
    if ( defined( 'AIOSEO_VERSION' ) ) {
        $val = get_post_meta( $post_id, '_aioseo_title', true );
        if ( $val ) return $val;
    }

    // SEOPress
    if ( defined( 'SEOPRESS_VERSION' ) ) {
        $val = get_post_meta( $post_id, '_seopress_titles_title', true );
        if ( $val ) return $val;
    }

    return null;
}

function kaku_get_seo_meta_description( $post_id ) {
    // Yoast SEO
    if ( defined( 'WPSEO_VERSION' ) ) {
        $val = get_post_meta( $post_id, '_yoast_wpseo_metadesc', true );
        if ( $val ) return $val;
    }

    // Rank Math
    if ( defined( 'RANK_MATH_VERSION' ) ) {
        $val = get_post_meta( $post_id, 'rank_math_description', true );
        if ( $val ) return $val;
    }

    // AIOSEO
    if ( defined( 'AIOSEO_VERSION' ) ) {
        $val = get_post_meta( $post_id, '_aioseo_description', true );
        if ( $val ) return $val;
    }

    // SEOPress
    if ( defined( 'SEOPRESS_VERSION' ) ) {
        $val = get_post_meta( $post_id, '_seopress_titles_desc', true );
        if ( $val ) return $val;
    }

    return null;
}
