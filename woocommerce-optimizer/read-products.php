<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * GET /kaku/v1/products            — listado paginado para el dashboard.
 *   ?per_page=100 (1..500, default 100) | ?page=1 | ?search=foo
 * GET /kaku/v1/products/{id}        — detalle completo (alimenta el prompt IA).
 *
 * Ambos requieren WooCommerce activo; si no, 422 con código woocommerce_inactive.
 */
add_action( 'rest_api_init', function () {
    register_rest_route( 'kaku/v1', '/products', [
        'methods'             => 'GET',
        'callback'            => 'kaku_handle_get_products',
        'permission_callback' => 'kaku_rest_permission',
    ] );

    register_rest_route( 'kaku/v1', '/products/(?P<id>\d+)', [
        'methods'             => 'GET',
        'callback'            => 'kaku_handle_get_product_detail',
        'permission_callback' => 'kaku_rest_permission',
        'args'                => [
            'id' => [
                'validate_callback' => fn( $v ) => is_numeric( $v ),
            ],
        ],
    ] );
} );

function kaku_woocommerce_active(): bool {
    return class_exists( 'WooCommerce' );
}

function kaku_handle_get_products( WP_REST_Request $request ) {
    if ( ! kaku_woocommerce_active() ) {
        return new WP_Error( 'woocommerce_inactive', 'WooCommerce is not active on this site', [ 'status' => 422 ] );
    }

    $per_page = max( 1, min( 500, (int) $request->get_param( 'per_page' ) ?: 100 ) );
    $page     = max( 1, (int) $request->get_param( 'page' ) ?: 1 );
    $search   = sanitize_text_field( kaku_string_param( $request, 'search' ) );

    // Orden por ID: el consumidor pagina por offset chunk a chunk, y el orden
    // debe ser inmutable entre peticiones. Ordenar por fecha de modificación se
    // reordena si alguien edita un producto (o su stock) a mitad de recorrido,
    // desplazando la ventana: una página puede saltarse —y el sync daría por
    // borrado lo que contenía— o duplicarse. Los IDs nunca cambian, así que el
    // recorrido es estable.
    //
    // En una tienda multilingüe cada traducción es una ficha propia, y WPML y
    // Polylang acotan la consulta al idioma actual: sin anularlo, solo llegarían
    // a Kaku las del idioma principal.
    $args = kaku_all_languages_query_args( [
        'post_type'      => 'product',
        'post_status'    => [ 'publish', 'draft' ],
        'posts_per_page' => $per_page,
        'paged'          => $page,
        'orderby'        => 'ID',
        'order'          => 'ASC',
    ] );

    if ( $search !== '' ) {
        $args['s'] = $search;
    }

    $query = new WP_Query( $args );

    $results = [];
    foreach ( $query->posts as $post ) {
        $product = wc_get_product( $post->ID );
        if ( ! $product ) continue;

        // Resumen ligero: el listado alimenta una tabla de filas, no el prompt.
        $results[] = kaku_summarize_product( $product, $post, false );
    }

    return rest_ensure_response( [
        'data'            => $results,
        'page'            => $page,
        'per_page'        => $per_page,
        'total'           => (int) $query->found_posts,
        'total_pages'     => (int) $query->max_num_pages,
        // Filas de esta página que la consulta devolvió y la respuesta no lista
        // (productos que WooCommerce no carga). `total` las cuenta igual, así
        // que el backend las suma a lo procesado para saber cuándo ha recorrido
        // el catálogo entero.
        'skipped'         => count( $query->posts ) - count( $results ),
        // Moneda del store — la enviamos en cada respuesta para que Laravel
        // pueda actualizar el config si el usuario la cambia en WooCommerce.
        'currency'        => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : null,
        'currency_symbol' => function_exists( 'get_woocommerce_currency_symbol' )
            ? html_entity_decode( get_woocommerce_currency_symbol() )
            : null,
    ] );
}

function kaku_handle_get_product_detail( WP_REST_Request $request ) {
    if ( ! kaku_woocommerce_active() ) {
        return new WP_Error( 'woocommerce_inactive', 'WooCommerce is not active on this site', [ 'status' => 422 ] );
    }

    $post_id = (int) $request->get_param( 'id' );
    $product = wc_get_product( $post_id );
    $post    = get_post( $post_id );

    // `wc_get_product`/`get_post` no filtran por estado: el detalle solo se
    // sirve en los que lee el listado (publicado y borrador). Un producto que
    // pasó después a la papelera, a privado, a pendiente de revisión o a
    // programado sigue en la copia del último sync, y servirlo mandaría a la IA
    // una ficha que el sync nunca le enseña —y cobraría la unidad de cuota—.
    // Mismo 404 que un producto inexistente, igual que el módulo de meta-tags.
    if ( ! $product || ! $post || ! in_array( $post->post_status, [ 'publish', 'draft' ], true ) ) {
        return new WP_Error( 'not_found', 'Product not found', [ 'status' => 404 ] );
    }

    return rest_ensure_response( array_merge(
        kaku_summarize_product( $product, $post ),
        [
            'short_description' => $product->get_short_description(),
            'long_description'  => $post ? $post->post_content : $product->get_description(),
            'meta_title'        => kaku_get_seo_meta_title( $post_id ),
            'meta_description'  => kaku_get_seo_meta_description( $post_id ),
            'faq'               => get_post_meta( $post_id, '_kaku_faq', true ) ?: [],
            'builder'           => function_exists( 'kaku_detect_post_page_builder' ) && $post
                ? kaku_detect_post_page_builder( $post )
                : 'classic',
            'currency'          => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : null,
            'currency_symbol'   => function_exists( 'get_woocommerce_currency_symbol' )
                ? html_entity_decode( get_woocommerce_currency_symbol() )
                : null,
        ]
    ) );
}

/**
 * Genera el payload base de un producto, compartido entre lista y detalle.
 * En la lista se sirve tal cual; en el detalle se enriquece con descripciones
 * y metas.
 *
 * `$full` distingue las dos cargas de trabajo. Resolver la galería entera
 * (una consulta de attachment y otra de alt por imagen) y los atributos de
 * taxonomía (otra por atributo) cuesta, producto a producto, más que todo lo
 * demás junto: en un catálogo grande son decenas de miles de consultas por
 * sincronización contra la tienda del cliente, y el chunk se acerca al timeout
 * de la petición. La lista solo necesita la imagen destacada y su recuento —el
 * recuento sale de los ids, sin resolverlos—, así que el resto se reserva al
 * detalle, que es quien alimenta el prompt.
 */
function kaku_summarize_product( WC_Product $product, ?WP_Post $post, bool $full = true ): array {
    $image_ids = array_filter( array_merge(
        [ $product->get_image_id() ],
        $product->get_gallery_image_ids() ?: []
    ) );

    $images = [];
    foreach ( $image_ids as $img_id ) {
        $url = wp_get_attachment_url( $img_id );
        if ( ! $url ) continue;
        $image = [
            'id'  => (int) $img_id,
            'url' => $url,
        ];
        if ( $full ) {
            $image['alt'] = (string) get_post_meta( $img_id, '_wp_attachment_image_alt', true );
        }
        $images[] = $image;

        // La destacada es el primer id: en modo ligero no hay más que resolver.
        if ( ! $full ) break;
    }

    $categories = wp_get_post_terms( $product->get_id(), 'product_cat', [ 'fields' => 'names' ] );
    if ( is_wp_error( $categories ) ) {
        $categories = [];
    }

    $summary = [
        'id'             => $product->get_id(),
        'sku'            => $product->get_sku() ?: null,
        'title'          => $product->get_name(),
        'slug'           => $post ? $post->post_name : '',
        'url'            => get_permalink( $product->get_id() ),
        'last_modified'  => $post ? $post->post_modified : null,
        'status'         => $post ? $post->post_status : 'publish',
        // Idioma de la ficha (Polylang/WPML): cada traducción es un producto
        // propio, y Kaku la etiqueta y filtra por idioma. Null sin multilingüe.
        'lang'           => kaku_get_post_language( $product->get_id() ),
        'price'          => $product->get_price() !== '' ? (string) $product->get_price() : null,
        'stock_status'   => $product->get_stock_status() ?: null,
        'product_type'   => $product->get_type(),
        'categories'     => array_values( (array) $categories ),
        'images'         => $images,
        'images_count'   => count( $image_ids ),
    ];

    if ( ! $full ) {
        return $summary;
    }

    $attributes = [];
    foreach ( $product->get_attributes() as $name => $attr ) {
        $label = is_object( $attr ) && method_exists( $attr, 'get_name' ) ? wc_attribute_label( $attr->get_name() ) : (string) $name;
        if ( is_object( $attr ) && method_exists( $attr, 'is_taxonomy' ) && $attr->is_taxonomy() ) {
            $terms  = wc_get_product_terms( $product->get_id(), $attr->get_name(), [ 'fields' => 'names' ] );
            $values = is_array( $terms ) ? $terms : [];
        } else {
            $values = is_object( $attr ) && method_exists( $attr, 'get_options' ) ? (array) $attr->get_options() : [];
        }
        $attributes[ $label ] = $values;
    }

    $summary['attributes'] = $attributes;

    return $summary;
}
