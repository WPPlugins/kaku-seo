<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * GET /kaku/v1/images        — listado paginado de attachments tipo imagen.
 *   ?per_page=100 (1..500, default 100) | ?page=1
 *
 * Devuelve metadatos (alt, title, caption, dimensiones, peso), una URL de
 * previsualización acotada (`preview_url`) y los posts donde cada imagen
 * aparece (used_in), calculado sobre dos fuentes:
 *   - _thumbnail_id meta → cuando la imagen es featured image
 *   - wp-image-{id} dentro de post_content → cuando se inserta via editor
 *
 * La relación imagen → posts no es indexable: vive dentro de post_content y
 * solo se localiza con un LIKE de comodín inicial. Por eso se resuelve **una
 * sola vez por sincronización** — un recorrido de wp_posts que produce el mapa
 * de toda la biblioteca — y se cachea en un transient que los chunks
 * siguientes reutilizan. La primera página de cada sync lo reconstruye, así
 * que un re-análisis nunca sirve datos de la pasada anterior.
 */

/** Transient con el mapa attachment → posts de toda la biblioteca. */
define( 'KAKU_IMAGE_USAGE_TRANSIENT', 'kaku_image_usage_map' );

/** Vida del mapa: suficiente para cubrir un sync completo de un site grande. */
define( 'KAKU_IMAGE_USAGE_TTL', 30 * MINUTE_IN_SECONDS );

/** Posts registrados por imagen. La AI necesita un par de títulos de contexto,
 *  no el inventario completo donde aparece. */
define( 'KAKU_IMAGE_USAGE_PER_IMAGE', 5 );

/** Filas leídas por lote al recorrer wp_posts. El lote acota la memoria porque
 *  cada fila arrastra su post_content entero, y en un sitio maquetado con page
 *  builder eso son cientos de KB por post. */
define( 'KAKU_IMAGE_USAGE_BATCH', 50 );

/** Filas de `_thumbnail_id` leídas por lote. Cada una son tres enteros, así que
 *  el lote es mayor que el del contenido; lo que evita es traerse de una vez la
 *  imagen destacada de todo el sitio, cientos de miles de filas en una tienda grande. */
define( 'KAKU_IMAGE_USAGE_FEATURED_BATCH', 1000 );

/** Tope de posts con imágenes insertadas que se examinan al construir el mapa.
 *  Protege a los sitios desmesurados de un recorrido sin fin; lo que quede
 *  fuera simplemente no aporta contexto de uso. */
define( 'KAKU_IMAGE_USAGE_MAX_POSTS', 20000 );

/** Tamaño de la previsualización que consume el dashboard y la llamada de
 *  visión. Registrado por defecto en WP (768px de ancho); si el attachment no
 *  lo tiene generado, WP cae al original. */
define( 'KAKU_IMAGE_PREVIEW_SIZE', 'medium_large' );

add_action( 'rest_api_init', function () {
    register_rest_route( 'kaku/v1', '/images', [
        'methods'             => 'GET',
        'callback'            => 'kaku_handle_get_images',
        'permission_callback' => 'kaku_rest_permission',
    ] );
} );

function kaku_handle_get_images( WP_REST_Request $request ) {
    $per_page = max( 1, min( 500, (int) $request->get_param( 'per_page' ) ?: 100 ) );
    $page     = max( 1, (int) $request->get_param( 'page' ) ?: 1 );

    $args = [
        'post_type'      => 'attachment',
        'post_status'    => 'inherit',
        'post_mime_type' => 'image',
        'posts_per_page' => $per_page,
        'paged'          => $page,
        'orderby'        => 'date',
        'order'          => 'DESC',
    ];

    $excluded = kaku_excluded_attachment_ids();
    if ( ! empty( $excluded ) ) {
        $args['post__not_in'] = $excluded;
    }

    // Kaku lista solo la "imagen principal" del idioma default: con Polylang
    // traduciendo los medios o WPML con Media Translation, cada imagen real
    // existe como N attachments (uno por idioma) y sin acotar el usuario vería
    // la misma foto repetida.
    if ( function_exists( 'pll_default_language' ) ) {
        $args += kaku_images_language_args(
            pll_default_language(),
            function_exists( 'pll_is_translated_post_type' ) && pll_is_translated_post_type( 'attachment' )
        );
    }

    $query = new WP_Query( $args );

    // Post-filter de seguridad: WPML no expone un arg equivalente a `lang` en
    // WP_Query y depende del language switching del request. En contexto REST
    // sin `?lang=`, WPML usa el default automáticamente, pero por si algún
    // sibling se cuela, descartamos cualquier attachment cuyo idioma esté
    // resuelto y no coincida con el default.
    $posts = kaku_filter_default_language_attachments( $query->posts );

    // El mapa cubre la biblioteca entera, así que se resuelve una vez y todos
    // los chunks del sync lo comparten. La primera página fuerza la
    // reconstrucción para que cada análisis parta de datos frescos.
    $usage = kaku_image_usage_map( $page === 1 );

    // Los posts referenciados por toda la página se cargan de una vez: sin
    // esto, resolver título y permalink dispararía una consulta por entrada.
    kaku_prime_usage_posts( wp_list_pluck( $posts, 'ID' ), $usage );

    $results = [];
    foreach ( $posts as $att ) {
        $url = wp_get_attachment_url( $att->ID );
        if ( ! $url ) continue;

        $meta = wp_get_attachment_metadata( $att->ID );

        $file_path = get_attached_file( $att->ID );
        $size      = ( $file_path && file_exists( $file_path ) ) ? filesize( $file_path ) : null;

        $results[] = [
            'id'          => (int) $att->ID,
            'url'         => $url,
            'preview_url' => wp_get_attachment_image_url( $att->ID, KAKU_IMAGE_PREVIEW_SIZE ) ?: $url,
            'filename'    => $att->post_name ?: basename( $url ),
            'mime'        => get_post_mime_type( $att->ID ) ?: null,
            'width'       => isset( $meta['width'] )  ? (int) $meta['width']  : null,
            'height'      => isset( $meta['height'] ) ? (int) $meta['height'] : null,
            'size_bytes'  => $size,
            'uploaded_at' => $att->post_date_gmt ?: $att->post_date,
            'alt'         => (string) get_post_meta( $att->ID, '_wp_attachment_image_alt', true ),
            'title'       => $att->post_title  ?: null,
            'caption'     => $att->post_excerpt ?: null,
            'used_in'     => kaku_image_used_in( (int) $att->ID, $usage ),
        ];
    }

    return rest_ensure_response( [
        'data'        => $results,
        'page'        => $page,
        'per_page'    => $per_page,
        'total'       => (int) $query->found_posts,
        'total_pages' => (int) $query->max_num_pages,
        // Filas de esta página que la consulta devolvió y la respuesta no lista
        // (hermanas de otro idioma que descarta el post-filtro, adjuntos sin
        // URL). `total` las cuenta igual, así que el backend las suma a lo
        // procesado para saber cuándo ha recorrido la biblioteca entera.
        'skipped'     => count( $query->posts ) - count( $results ),
    ] );
}

/**
 * Argumentos de WP_Query que acotan el listado de Polylang al idioma principal.
 *
 * `lang` vacío apaga el filtro de idioma de Polylang. Pasarle el idioma no
 * sirve: en una petición REST Polylang no lo retira para los tipos que no
 * traduce, y WordPress lo convierte en una tax query sobre la taxonomía
 * `language` que descarta todo attachment sin idioma — con la traducción de
 * medios desactivada son todos, y el listado saldría vacío. Solo cuando
 * Polylang traduce los medios se acota a mano: idioma principal o sin idioma
 * (las imágenes subidas antes de activar la traducción de medios no tienen).
 *
 * @param string|false|null $default_lang
 */
function kaku_images_language_args( $default_lang, bool $media_translated ): array {
    if ( ! $default_lang ) {
        return [];
    }

    $args = [ 'lang' => '' ];

    if ( $media_translated ) {
        $args['tax_query'] = [
            'relation' => 'OR',
            [ 'taxonomy' => 'language', 'field' => 'slug', 'terms' => [ $default_lang ] ],
            [ 'taxonomy' => 'language', 'operator' => 'NOT EXISTS' ],
        ];
    }

    return $args;
}

/**
 * Filtra una lista de attachments dejando solo los que están en idioma
 * default o no tienen idioma asignado. Sirve de red de seguridad sobre el
 * acotado de la consulta (kaku_images_language_args() con Polylang, el
 * language switching de WPML),
 * para que ningún sibling traducido se cuele en el listado de Kaku.
 *
 * Si no hay plugin multi-idioma activo, devuelve la lista tal cual.
 *
 * @param array<int, WP_Post> $posts
 * @return array<int, WP_Post>
 */
function kaku_filter_default_language_attachments( array $posts ): array {
    if ( empty( $posts ) ) return $posts;

    // Polylang
    if ( function_exists( 'pll_get_post_language' ) && function_exists( 'pll_default_language' ) ) {
        $default = pll_default_language();
        if ( ! $default ) return $posts;

        return array_values( array_filter( $posts, function ( $post ) use ( $default ) {
            $lang = pll_get_post_language( $post->ID );
            return ! $lang || $lang === $default;
        } ) );
    }

    // WPML
    if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
        $default = apply_filters( 'wpml_default_language', null );
        if ( ! $default ) return $posts;

        return array_values( array_filter( $posts, function ( $post ) use ( $default ) {
            $details = apply_filters( 'wpml_post_language_details', null, $post->ID );
            $lang    = is_array( $details ) ? ( $details['language_code'] ?? null ) : null;
            return ! $lang || $lang === $default;
        } ) );
    }

    return $posts;
}

/**
 * IDs de attachments a excluir del listado: placeholder de WooCommerce y
 * cualquier otro que añada un tercero vía filtro `kaku_excluded_attachment_ids`.
 * El placeholder de WC no es contenido optimizable, solo añade ruido.
 */
function kaku_excluded_attachment_ids(): array {
    $ids = [];

    // La opción de WC persiste aunque el plugin esté desactivado: si apunta a
    // un attachment válido, ese placeholder sigue siendo ruido.
    $placeholder = (int) get_option( 'woocommerce_placeholder_image' );
    if ( $placeholder > 0 ) $ids[] = $placeholder;

    return array_values( array_unique( array_filter( apply_filters( 'kaku_excluded_attachment_ids', $ids ) ) ) );
}

/**
 * Mapa `attachment_id => [post_id => is_featured]` de toda la biblioteca,
 * recortado a KAKU_IMAGE_USAGE_PER_IMAGE posts por imagen. Los que la usan
 * como featured image van primero: son el mejor contexto para describirla y
 * `used_in[0]` es lo único que llega al prompt.
 *
 * Construirlo cuesta un recorrido de wp_posts, así que se cachea: solo la
 * primera página de cada sincronización paga el coste. Si el mapa no cabe en
 * el backend de caché del sitio (un object cache con límite por entrada
 * descarta la escritura en silencio), cada chunk lo reconstruye: se pierde la
 * caché, no la corrección, y sigue siendo un recorrido por chunk en vez de uno
 * por imagen.
 *
 * @return array<int, array<int, bool>>
 */
function kaku_image_usage_map( bool $rebuild = false ): array {
    if ( ! $rebuild ) {
        $cached = get_transient( KAKU_IMAGE_USAGE_TRANSIENT );
        if ( is_array( $cached ) ) return $cached;
    }

    $map = kaku_build_image_usage_map();

    set_transient( KAKU_IMAGE_USAGE_TRANSIENT, $map, KAKU_IMAGE_USAGE_TTL );

    return $map;
}

/**
 * Recorre la base de datos una sola vez y devuelve, por attachment, los posts
 * publicados donde aparece. La clave interna es el id del post y el valor
 * indica si la imagen es su featured image, de modo que la deduplicación sale
 * gratis y `used_in` no necesita releer `_thumbnail_id` después.
 *
 * El tamaño del lote de featured images solo cambia en los tests, que lo
 * reducen para recorrer varios lotes con pocos posts.
 *
 * @return array<int, array<int, bool>>
 */
function kaku_build_image_usage_map( int $featured_batch = KAKU_IMAGE_USAGE_FEATURED_BATCH ): array {
    global $wpdb;

    $map            = [];
    $featured_batch = max( 1, $featured_batch );

    // ── 1) Featured images ───────────────────────────────────────────────
    // La relación es directa (_thumbnail_id guarda el id del attachment), así
    // que no hace falta traerse ningún contenido. Se recorre por lotes de
    // meta_id descendente (keyset, que el índice de meta_key resuelve sin
    // ordenar la tabla): las asignaciones más recientes primero.
    $cursor = PHP_INT_MAX;

    do {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- recorrido por lotes de toda la postmeta del sitio, que la API de metas no ofrece; el resultado entero se cachea en el transient del mapa.
        $featured = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT pm.meta_id, pm.meta_value AS attachment_id, pm.post_id
             FROM {$wpdb->postmeta} pm
             INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             WHERE pm.meta_key = '_thumbnail_id'
               AND pm.meta_id < %d
               AND p.post_status = 'publish'
               AND p.post_type NOT IN ('attachment', 'revision', 'nav_menu_item')
             ORDER BY pm.meta_id DESC
             LIMIT %d",
            $cursor,
            $featured_batch
        ) );

        foreach ( $featured as $row ) {
            $cursor        = (int) $row->meta_id;
            $attachment_id = (int) $row->attachment_id;
            $post_id       = (int) $row->post_id;
            if ( $attachment_id <= 0 || $post_id <= 0 ) continue;

            if ( ! isset( $map[ $attachment_id ] ) ) $map[ $attachment_id ] = [];
            if ( isset( $map[ $attachment_id ][ $post_id ] ) ) continue;
            if ( count( $map[ $attachment_id ] ) >= KAKU_IMAGE_USAGE_PER_IMAGE ) continue;

            $map[ $attachment_id ][ $post_id ] = true;
        }

        // Lote incompleto = no queda nada más que recorrer.
    } while ( count( $featured ) === $featured_batch );

    // ── 2) Imágenes insertadas en el contenido ───────────────────────────
    // Un solo recorrido de wp_posts por lotes de id ascendente (keyset, no
    // OFFSET: paginar con OFFSET sobre un escaneo es cuadrático). El LIKE es
    // un pre-filtro barato de una sola pasada; los ids exactos los extrae el
    // regex en PHP, así que `wp-image-12` no contamina a `wp-image-123`.
    $last_id  = 0;
    $examined = 0;

    while ( $examined < KAKU_IMAGE_USAGE_MAX_POSTS ) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- recorrido por lotes con un LIKE sobre post_content, que WP_Query no admite; el resultado entero se cachea en el transient del mapa.
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT ID, post_content
             FROM {$wpdb->posts}
             WHERE ID > %d
               AND post_status = 'publish'
               AND post_type IN ('post', 'page', 'product')
               AND post_content LIKE %s
             ORDER BY ID ASC
             LIMIT %d",
            $last_id,
            '%' . $wpdb->esc_like( 'wp-image-' ) . '%',
            KAKU_IMAGE_USAGE_BATCH
        ) );

        if ( empty( $rows ) ) break;

        foreach ( $rows as $row ) {
            $last_id = (int) $row->ID;
            $examined++;

            if ( ! preg_match_all( '/wp-image-(\d+)/', (string) $row->post_content, $matches ) ) {
                continue;
            }

            foreach ( array_unique( $matches[1] ) as $raw_id ) {
                $attachment_id = (int) $raw_id;
                if ( $attachment_id <= 0 ) continue;

                if ( ! isset( $map[ $attachment_id ] ) ) $map[ $attachment_id ] = [];
                if ( isset( $map[ $attachment_id ][ $last_id ] ) ) continue;
                if ( count( $map[ $attachment_id ] ) >= KAKU_IMAGE_USAGE_PER_IMAGE ) continue;

                $map[ $attachment_id ][ $last_id ] = false;
            }
        }

        // Lote incompleto = no queda nada más que recorrer.
        if ( count( $rows ) < KAKU_IMAGE_USAGE_BATCH ) break;
    }

    return $map;
}

/**
 * Carga en la caché de objetos, de una tacada, todos los posts a los que
 * apuntan los attachments de la página en curso.
 *
 * @param array<int, int>              $attachment_ids
 * @param array<int, array<int, bool>> $usage
 */
function kaku_prime_usage_posts( array $attachment_ids, array $usage ): void {
    $post_ids = [];
    foreach ( $attachment_ids as $attachment_id ) {
        foreach ( array_keys( $usage[ (int) $attachment_id ] ?? [] ) as $post_id ) {
            $post_ids[ $post_id ] = true;
        }
    }

    if ( ! empty( $post_ids ) ) {
        _prime_post_caches( array_keys( $post_ids ), false, false );
    }
}

/**
 * Entradas `used_in` de una imagen, resueltas contra el mapa de uso. Los
 * títulos y permalinks salen de la caché de posts, ya cebada en bloque por
 * `kaku_prime_usage_posts`.
 *
 * @param  array<int, array<int, bool>> $usage
 * @return array<int, array<string, mixed>>
 */
function kaku_image_used_in( int $attachment_id, array $usage ): array {
    $entries = $usage[ $attachment_id ] ?? [];
    if ( empty( $entries ) ) return [];

    $results = [];
    foreach ( $entries as $post_id => $is_featured ) {
        $post = get_post( $post_id );
        if ( ! $post ) continue;

        $results[] = [
            'post_id'     => (int) $post_id,
            'post_type'   => $post->post_type,
            'post_title'  => get_the_title( $post ),
            'post_url'    => get_permalink( $post ),
            'is_featured' => (bool) $is_featured,
        ];
    }

    return $results;
}
