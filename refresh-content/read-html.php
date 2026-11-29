<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * GET /kaku/v1/page-html/{id} — post_content crudo + page builder detectado.
 * Lo usan Content Refresh y el arreglo de enlaces rotos, que necesitan el HTML
 * con bloques Gutenberg, no la versión strippada que sirve
 * read-pages/page-content.php a Meta Optimizer.
 */
add_action( 'rest_api_init', function () {
    register_rest_route( 'kaku/v1', '/page-html/(?P<id>\d+)', [
        'methods'             => 'GET',
        'callback'            => 'kaku_handle_get_page_html',
        'permission_callback' => 'kaku_rest_permission',
        'args'                => [
            'id' => [
                'validate_callback' => fn( $v ) => is_numeric( $v ),
            ],
        ],
    ] );
} );

/**
 * ¿Puede Content Refresh escribir esta entrada? Trabaja solo entradas, en los
 * estados que lee el análisis del sitio.
 */
function kaku_refresh_post_is_writable( WP_Post $post ): bool {
    return 'post' === $post->post_type && in_array( $post->post_status, [ 'publish', 'draft' ], true );
}

/**
 * ¿Puede Kaku leer el contenido crudo de esta entrada? Las entradas, que trabaja
 * Content Refresh, y también las páginas, donde el agente arregla los enlaces
 * rotos que contienen: el arreglo escribe en las dos (kaku_link_post_is_writable),
 * y sin leer el párrafo no puede decidir qué hacer con el enlace. Escribir por
 * esta ruta sigue siendo solo de entradas.
 */
function kaku_page_html_is_readable( WP_Post $post ): bool {
    return in_array( $post->post_type, [ 'post', 'page' ], true )
        && in_array( $post->post_status, [ 'publish', 'draft' ], true );
}

function kaku_handle_get_page_html( WP_REST_Request $request ) {
    $post_id = absint( $request->get_param( 'id' ) );
    $post    = get_post( $post_id );

    if ( ! $post || ! kaku_page_html_is_readable( $post ) ) {
        return new WP_Error( 'not_found', 'Post not found', [ 'status' => 404 ] );
    }

    $builder  = kaku_detect_post_page_builder( $post );
    $response = [
        'id'           => $post->ID,
        'title'        => $post->post_title,
        'url'          => get_permalink( $post->ID ),
        'content'      => $post->post_content, // RAW: sin apply_filters, sin strip_tags
        'page_builder' => $builder,
        'status'       => $post->post_status,
        'modified'     => $post->post_modified,
    ];

    // En una entrada de Elementor el texto no está en `content` sino en los
    // widgets de su layout: viajan aparte, cada uno con su clave. Sin ninguno
    // —o con Elementor desactivado— la lista va vacía y Kaku no la trabaja.
    if ( $builder === 'elementor' ) {
        $layout             = kaku_refresh_elementor_layout( $post->ID );
        $response['fields'] = $layout === null ? [] : kaku_refresh_elementor_fields( $layout );

        // Texto guardado en una forma que este plugin no conoce: no se sirve
        // como campo, y Kaku lo anota para saber que Elementor ha vuelto a
        // cambiarla.
        $unreadable = $layout === null ? [] : kaku_refresh_elementor_unreadable( $layout );
        if ( $unreadable !== [] ) {
            $response['unreadable'] = $unreadable;
        }

        // Los rótulos de pestañas y acordeones: contexto para leer los campos
        // que titulan, no campos. No se escriben ni cuentan para la deriva.
        $labels = $layout === null ? [] : kaku_refresh_elementor_labels( $layout );
        if ( $labels !== [] ) {
            $response['labels'] = $labels;
        }
    }

    return rest_ensure_response( $response );
}

/**
 * Detecta el page builder de un post individual. Distinto del global
 * kaku_detect_page_builders() — aquí miramos el post concreto, no el site.
 *
 *  elementor → meta _elementor_edit_mode = builder
 *  divi      → meta _et_pb_use_builder    = on | shortcodes [et_pb_section
 *  wpbakery  → meta _wpb_vc_js_status     = true | shortcodes [vc_ en contenido
 *  otro      → el rastro de cualquier otro maquetador (ver kaku_detect_other_page_builder)
 *  gutenberg → bloques explícitos (<!-- wp: -->) en post_content
 *  classic   → ninguno de los anteriores (HTML clásico)
 *
 * El resultado cabe en 20 caracteres, que es lo que guarda Kaku.
 */
function kaku_detect_post_page_builder( WP_Post $post ): string {
    return (string) apply_filters( 'kaku_post_page_builder', kaku_detect_known_page_builder( $post ), $post );
}

function kaku_detect_known_page_builder( WP_Post $post ): string {
    $content = (string) $post->post_content;

    if ( kaku_is_elementor_post( $post->ID ) ) {
        return 'elementor';
    }

    if ( get_post_meta( $post->ID, '_et_pb_use_builder', true ) === 'on' || str_contains( $content, '[et_pb_section' ) ) {
        return 'divi';
    }

    if ( get_post_meta( $post->ID, '_wpb_vc_js_status', true ) === 'true' || str_contains( $content, '[vc_' ) ) {
        return 'wpbakery';
    }

    $other = kaku_detect_other_page_builder( $post );
    if ( $other !== null ) {
        return $other;
    }

    if ( function_exists( 'has_blocks' ) && has_blocks( $content ) ) {
        return 'gutenberg';
    }

    return 'classic';
}

/**
 * El resto de maquetadores, reconocidos por el rastro que dejan en la entrada:
 * una postmeta propia o sus shortcodes en el contenido.
 *
 * Content Refresh no trabaja sobre ninguno, pero tiene que saber que están. Sin
 * reconocerlos la entrada pasaría por clásica o por Gutenberg: en los que pintan
 * la página desde su postmeta, lo publicado iría a un `post_content` que nadie
 * ve; en los que guardan su layout como shortcodes, tratarlo como texto corrido
 * rompería el diseño. Los que construyen con bloques (Kadence, Spectra,
 * GenerateBlocks…) no entran aquí: su contenido es Gutenberg de verdad.
 *
 * Un maquetador que no figure se declara desde el sitio con el filtro
 * `kaku_post_page_builder`.
 */
function kaku_detect_other_page_builder( WP_Post $post ): ?string {
    $content = (string) $post->post_content;
    $meta    = function ( string $key ) use ( $post ) {
        return get_post_meta( $post->ID, $key, true );
    };
    $filled  = function ( string ...$keys ) use ( $meta ): bool {
        foreach ( $keys as $key ) {
            $value = $meta( $key );
            if ( ! empty( $value ) && $value !== '[]' && $value !== '{}' ) {
                return true;
            }
        }

        return false;
    };

    if ( $filled( '_fl_builder_enabled' ) ) {
        return 'beaver-builder';
    }

    if ( $meta( 'fusion_builder_status' ) === 'active' || str_contains( $content, '[fusion_builder_container' ) ) {
        return 'avada';
    }

    if ( $meta( '_aviaLayoutBuilder_active' ) === 'active' || str_contains( $content, '[av_section' ) || str_contains( $content, '[av_textblock' ) ) {
        return 'enfold';
    }

    if ( $meta( '_bricks_editor_mode' ) === 'bricks' ) {
        return 'bricks';
    }

    if ( $filled( 'ct_builder_shortcodes', 'ct_builder_json', '_ct_builder_shortcodes', '_ct_builder_json' ) ) {
        return 'oxygen';
    }

    if ( $filled( '_breakdance_data', 'breakdance_data' ) ) {
        return 'breakdance';
    }

    if ( $filled( 'panels_data' ) ) {
        return 'siteorigin';
    }

    if ( $filled( 'tcb_editor_enabled' ) ) {
        return 'thrive';
    }

    // Themify convive con el editor: su layout se pinta además del contenido
    // de la entrada, y uno sin ningún módulo —filas vacías— no pinta nada. Solo
    // cuenta el que lleva algo dentro.
    $themify = $meta( '_themify_builder_settings_json' );
    $themify = is_array( $themify ) ? (string) wp_json_encode( $themify ) : (string) $themify;
    if ( str_contains( $themify, '"mod_name"' ) ) {
        return 'themify';
    }

    if ( $filled( 'vcv-pageContent' ) ) {
        return 'visual-composer';
    }

    if ( $filled( 'dslc_code' ) ) {
        return 'live-composer';
    }

    if ( str_contains( $content, '[cs_content' ) || str_contains( $content, '[cs_section' ) ) {
        return 'cornerstone';
    }

    return null;
}
