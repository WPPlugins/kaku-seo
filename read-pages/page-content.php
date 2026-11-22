<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

add_action( 'rest_api_init', function () {
    register_rest_route( 'kaku/v1', '/page/(?P<id>\d+)', [
        'methods'             => 'GET',
        'callback'            => 'kaku_handle_get_page_content',
        'permission_callback' => 'kaku_rest_permission',
        'args'                => [
            'id' => [
                'validate_callback' => fn( $v ) => is_numeric( $v ),
            ],
        ],
    ] );
} );

function kaku_handle_get_page_content( WP_REST_Request $request ) {
    $post_id = absint( $request->get_param( 'id' ) );
    $post    = get_post( $post_id );

    if ( ! $post || ! kaku_is_listed_post_type( $post->post_type )
         || ! in_array( $post->post_status, [ 'publish', 'draft' ], true ) ) {
        return new WP_Error( 'not_found', 'Post not found', [ 'status' => 404 ] );
    }

    // Renderiza el contenido con los filtros de WP (HTML final del builder). El
    // outline de encabezados se extrae ANTES de aplanar: al quitar las etiquetas,
    // los h2/h3 se funden con la prosa y el consumidor perdería la estructura.
    $html     = kaku_render_post_content( $post );
    $headings = kaku_extract_headings( $html );

    $content = wp_strip_all_tags( $html, true );
    $content = preg_replace( '/\s+/', ' ', $content );
    $content = trim( $content );

    // Tope de caracteres: contexto suficiente para la IA sin inflar tokens. El
    // outline ya aporta la estructura completa de la página, sea cual sea su longitud.
    if ( mb_strlen( $content ) > 10000 ) {
        $content = mb_substr( $content, 0, 10000 ) . '…';
    }

    return rest_ensure_response( [
        'id'       => $post->ID,
        'title'    => $post->post_title,
        'url'      => get_permalink( $post->ID ),
        'headings' => $headings,
        'content'  => $content,
    ] );
}

/**
 * El contenido de la entrada tal y como lo pinta WordPress. Los bloques dinámicos
 * y los maquetadores que se enganchan a `the_content` leen la entrada en curso
 * (el `$post` global, `get_the_ID()`), y una petición REST no tiene ninguna: sin
 * fijarla, pintarían vacío o con los datos de otra. La de antes se repone al
 * terminar.
 */
function kaku_render_post_content( WP_Post $post ): string {
    $previous = $GLOBALS['post'] ?? null;

    $GLOBALS['post'] = $post;
    setup_postdata( $post );

    try {
        return (string) apply_filters( 'the_content', $post->post_content );
    } finally {
        $GLOBALS['post'] = $previous;
        if ( $previous instanceof WP_Post ) {
            setup_postdata( $previous );
        }
    }
}

/**
 * Extrae los encabezados h1-h3 del HTML renderizado, en orden de aparición,
 * como ["h2: Texto", "h3: Otro", …]. Es el esqueleto de la página: da al
 * generador de metas la amplitud completa del contenido aunque el cuerpo
 * vaya capado. El h1 del theme (el título) no vive en post_content, así que
 * normalmente solo aparecen h2/h3; si el builder mete un h1, se incluye.
 */
function kaku_extract_headings( string $html ): array {
    if ( ! preg_match_all( '/<h([1-3])[^>]*>(.*?)<\/h\1\s*>/is', $html, $matches, PREG_SET_ORDER ) ) {
        return [];
    }

    $headings = [];
    foreach ( $matches as $m ) {
        $text = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $m[2] ) ) );
        if ( $text === '' ) {
            continue;
        }
        $headings[] = 'h' . $m[1] . ': ' . $text;
    }

    // Tope defensivo: una página patológica con cientos de encabezados no debe
    // inflar el payload ni el prompt.
    return array_slice( $headings, 0, 40 );
}
