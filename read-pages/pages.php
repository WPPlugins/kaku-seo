<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * GET /kaku/v1/pages — listado paginado para sincronizar site_pages.
 *   ?per_page=100   (1..200, default 100)
 *   ?page=1         (default 1)
 *   ?post_type=post (opcional: 'post', 'page' o 'product' —este último solo con
 *                    WooCommerce activo—; default todos los disponibles)
 *   ?since=YYYY-MM-DD HH:MM:SS (opcional, filtra por post_modified > since)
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
    $per_page    = max( 1, min( 200, absint( $request->get_param( 'per_page' ) ) ?: 100 ) );
    $page        = max( 1, absint( $request->get_param( 'page' ) ) ?: 1 );
    $post_type   = sanitize_key( kaku_string_param( $request, 'post_type' ) );
    $since       = sanitize_text_field( kaku_string_param( $request, 'since' ) );

    // Con WooCommerce activo los productos también se sincronizan. Las tools que
    // no los trabajan los excluyen en su propia consulta.
    $allowed_types = kaku_listed_post_types();

    $post_types = $post_type !== '' && in_array( $post_type, $allowed_types, true )
        ? [ $post_type ]
        : $allowed_types;

    // Orden por ID: el consumidor pagina por offset chunk a chunk, y el orden
    // debe ser inmutable entre peticiones. Ordenar por fecha de modificación se
    // reordena si alguien edita un post a mitad de recorrido, desplazando la
    // ventana: una página puede saltarse (y el sync la daría por borrada) o
    // duplicarse. Los IDs nunca cambian, así que el recorrido es estable.
    // Todos los idiomas: cada traducción es una fila propia en Kaku, y sin
    // anular el filtro del multilingüe el sync solo vería el idioma por defecto.
    $query_args = kaku_all_languages_query_args( [
        'post_type'      => $post_types,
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

    if ( $since !== '' ) {
        $query_args['date_query'] = [
            [ 'column' => 'post_modified', 'after' => $since, 'inclusive' => false ],
        ];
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
            'translations'     => kaku_get_post_translations( $post->ID ),
            'categories'       => kaku_get_post_categories( $post->ID ),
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
        foreach ( kaku_get_post_translations( $id ) as $sibling ) {
            $ids[] = (int) $sibling['wp_post_id'];
        }
    }

    return array_values( array_unique( array_filter( $ids ) ) );
}

/**
 * Map de siblings traducidos del post: { lang_code: { wp_post_id, url, title } }.
 * Excluye el propio post. Devuelve [] si no hay plugin multilingüe o el post no
 * tiene traducciones vinculadas. La clave es el código de idioma del sibling
 * (no el del post actual) para que el frontend pueda renderizar un badge por
 * idioma sin más lookup.
 */
function kaku_get_post_translations( $post_id ) {
    $result = [];

    if ( function_exists( 'pll_get_post_translations' ) ) {
        $translations = pll_get_post_translations( $post_id );
        $current      = function_exists( 'pll_get_post_language' )
            ? pll_get_post_language( $post_id, 'slug' )
            : null;

        if ( is_array( $translations ) ) {
            foreach ( $translations as $lang => $tid ) {
                if ( ! $tid || (int) $tid === (int) $post_id ) continue;
                if ( $current && $lang === $current )         continue;
                $result[ $lang ] = [
                    'wp_post_id' => (int) $tid,
                    'url'        => get_permalink( $tid ),
                    'title'      => get_the_title( $tid ),
                ];
            }
        }

        return $result;
    }

    if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
        $type = get_post_type( $post_id );
        $trid = apply_filters( 'wpml_element_trid', null, $post_id, "post_{$type}" );
        if ( ! $trid ) return $result;

        $translations = apply_filters( 'wpml_get_element_translations', null, $trid, "post_{$type}" );
        if ( ! is_array( $translations ) ) return $result;

        $current_lang = null;
        $details      = apply_filters( 'wpml_post_language_details', null, $post_id );
        if ( is_array( $details ) && ! empty( $details['language_code'] ) ) {
            $current_lang = (string) $details['language_code'];
        }

        foreach ( $translations as $lang => $entry ) {
            $tid = is_object( $entry ) ? ( $entry->element_id ?? null ) : null;
            if ( ! $tid || (int) $tid === (int) $post_id )       continue;
            if ( $current_lang && $lang === $current_lang )      continue;
            $result[ $lang ] = [
                'wp_post_id' => (int) $tid,
                'url'        => get_permalink( $tid ),
                'title'      => isset( $entry->post_title ) ? (string) $entry->post_title : get_the_title( $tid ),
            ];
        }

        return $result;
    }

    return $result;
}

/**
 * Nombres de las categorías del post (taxonomía `category`). Solo aplica a
 * 'post'; el resto de tipos devuelve []. Lo consume Link Optimizer para
 * filtrar el selector de páginas por categoría sin pegarle de nuevo al WP.
 */
function kaku_get_post_categories( $post_id ): array {
    $terms = get_the_terms( $post_id, 'category' );
    if ( ! is_array( $terms ) ) return [];

    $names = [];
    foreach ( $terms as $term ) {
        if ( isset( $term->name ) && $term->name !== '' ) {
            $names[] = (string) $term->name;
        }
    }
    return $names;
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
