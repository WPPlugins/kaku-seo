<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * POST /kaku/v1/page-html
 *
 * Sobrescribe el post_content con el HTML refrescado por la IA. Acepta entradas
 * de Gutenberg y del editor clásico, y las de Elementor campo a campo en su
 * layout; las de otros maquetadores guardan el contenido fuera de post_content
 * y se rechazan.
 *
 * Body:
 *   post_id (int)        — ID del post WP
 *   content (str)        — HTML Gutenberg listo para guardar
 *   fields (array?)      — en una entrada de Elementor, el HTML de cada campo
 *                          por su clave (ver kaku_write_elementor_fields)
 *   expected_hash (str?) — hash del contenido sobre el que se basó lo que se va
 *                          a escribir; si el contenido vivo ya no coincide
 *                          (alguien lo editó entre medias) responde 409
 *                          drift_detected en vez de sobrescribir, salvo force.
 *   force (bool?)        — sobrescribe aunque haya drift (confirmado por el usuario)
 */
add_action( 'rest_api_init', function () {
    register_rest_route( 'kaku/v1', '/page-html', [
        'methods'             => 'POST',
        'callback'            => 'kaku_handle_write_page_html',
        'permission_callback' => 'kaku_rest_permission',
    ] );
} );

function kaku_handle_write_page_html( WP_REST_Request $request ) {
    $post_id = absint( $request->get_param( 'post_id' ) );
    $content = $request->get_param( 'content' );
    $fields  = $request->get_param( 'fields' );

    if ( ! $post_id || ( ( ! is_string( $content ) || $content === '' ) && ! is_array( $fields ) ) ) {
        return new WP_Error( 'missing_params', 'post_id and content (or fields) are required', [ 'status' => 422 ] );
    }

    // Content Refresh trabaja solo entradas, y nunca una que esté en la papelera.
    $post = get_post( $post_id );
    if ( ! $post || ! kaku_refresh_post_is_writable( $post ) ) {
        return new WP_Error( 'not_found', 'Post not found', [ 'status' => 404 ] );
    }

    $builder = kaku_detect_post_page_builder( $post );

    // Una entrada de Elementor se escribe campo a campo en su layout: su
    // `post_content` es una copia que la página no pinta.
    if ( $builder === 'elementor' ) {
        return kaku_write_elementor_fields( $post, $request );
    }

    if ( ! is_string( $content ) || $content === '' ) {
        return new WP_Error( 'missing_params', 'post_id and content are required', [ 'status' => 422 ] );
    }

    if ( ! in_array( $builder, [ 'gutenberg', 'classic' ], true ) ) {
        return new WP_Error(
            'unsupported_builder',
            'Page builder no soportado para Content Refresh: ' . $builder,
            [ 'status' => 422 ]
        );
    }

    // Concurrencia optimista: si el contenido vivo cambió respecto al que
    // originó esta escritura, no se pisa a ciegas.
    $expected_hash = $request->get_param( 'expected_hash' );
    $force         = rest_sanitize_boolean( $request->get_param( 'force' ) );

    if ( is_string( $expected_hash ) && $expected_hash !== '' && ! $force ) {
        $current_hash = kaku_post_content_hash( $post->ID );
        if ( $current_hash !== $expected_hash ) {
            // Salvo que la entrada ya tenga lo que llega: es el reintento de una
            // escritura hecha cuya respuesta se perdió, con el texto de antes del
            // saneado de WordPress —kses reescribe sin quitar nada al guardar—,
            // y rechazarlo obligaría a rehacer un trabajo que ya está publicado.
            if ( kaku_markup_survives( $content, (string) $post->post_content ) ) {
                return rest_ensure_response( [
                    'success'      => true,
                    'post_id'      => $post->ID,
                    'post_url'     => get_permalink( $post->ID ),
                    'builder'      => $builder,
                    'content_hash' => $current_hash,
                ] );
            }

            return new WP_Error( 'drift_detected', 'The post was edited in WordPress.', [
                'status'       => 409,
                'current_hash' => $current_hash,
            ] );
        }
    }

    $result = kaku_update_post_content( $post->ID, $content );

    if ( is_wp_error( $result ) ) {
        return kaku_write_error( $result );
    }

    // La IA reescribe parte de un contenido que ya existía: es contenido
    // editado, no generado (ver ai-content/marking.php). Un artículo que nació
    // en Kaku conserva su marca de generado.
    kaku_mark_ai_content( $post->ID, KAKU_AI_EDITED );

    return rest_ensure_response( [
        'success'      => true,
        'post_id'      => $post->ID,
        'post_url'     => get_permalink( $post->ID ),
        'builder'      => $builder,
        'content_hash' => kaku_post_content_hash( $post->ID ),
    ] );
}

/**
 * Escritura de Content Refresh sobre una entrada de Elementor: el HTML nuevo
 * de cada campo de texto, por su clave, y los widgets de los campos que el
 * refresh añade (ver elementor-create.php). Todo o nada — si un campo ya no
 * existe en el layout, lo que llega no cabe en él o un widget nuevo no se
 * puede crear, no se guarda nada.
 */
function kaku_write_elementor_fields( WP_Post $post, WP_REST_Request $request ) {
    $layout = kaku_refresh_elementor_layout( $post->ID );
    if ( $layout === null ) {
        return new WP_Error( 'unsupported_builder', 'This Elementor post has no layout Kaku can write to.', [ 'status' => 422 ] );
    }

    // Los campos llegan en orden de lectura. Los que ya existen se escriben
    // por su clave; los nuevos se crean detrás del campo que los precede.
    $incoming  = [];
    $runs      = [];
    $misplaced = [];
    $new       = 0;
    $previous  = null;

    foreach ( (array) $request->get_param( 'fields' ) as $field ) {
        if ( ! is_array( $field ) || ! isset( $field['key'], $field['html'] ) || ! is_string( $field['key'] ) || ! is_string( $field['html'] ) ) {
            continue;
        }

        if ( ! preg_match( KAKU_REFRESH_NEW_FIELD, $field['key'], $match ) ) {
            $incoming[ $field['key'] ] = $field['html'];
            $previous                  = $field['key'];
            continue;
        }

        $new++;
        if ( $previous === null ) {
            $misplaced[] = $field['key'];
            continue;
        }
        $runs[ $previous ][] = [ 'key' => $field['key'], 'setting' => $match[1], 'html' => $field['html'] ];
    }

    if ( $incoming === [] ) {
        return new WP_Error( 'missing_params', 'post_id and fields are required', [ 'status' => 422 ] );
    }

    // Un campo nuevo va siempre detrás de uno que existe, y un refresh crea
    // unos pocos: otra cosa no es un borrador de Kaku.
    if ( $misplaced !== [] || $new > KAKU_REFRESH_MAX_NEW_FIELDS ) {
        return new WP_Error( 'invalid_field', 'Some new fields cannot be created.', [
            'status' => 422,
            'fields' => $misplaced,
        ] );
    }

    $current_hash  = kaku_refresh_elementor_hash( kaku_refresh_elementor_fields( $layout ) );
    $expected_hash = $request->get_param( 'expected_hash' );
    $force         = rest_sanitize_boolean( $request->get_param( 'force' ) );

    // El layout tal y como está guardado: la escritura trabaja sobre `$layout`.
    $stored  = $layout;
    $outcome = kaku_refresh_elementor_apply( $layout, $incoming );

    // Un campo que ya no está es la misma situación que un texto cambiado: el
    // layout no es el que se analizó.
    if ( $outcome['missing'] !== [] ) {
        return new WP_Error( 'drift_detected', 'The post layout was edited in WordPress.', [
            'status'       => 409,
            'current_hash' => $current_hash,
        ] );
    }

    if ( $outcome['invalid'] !== [] ) {
        return new WP_Error( 'invalid_field', 'Some fields cannot hold the content sent for them.', [
            'status' => 422,
            'fields' => $outcome['invalid'],
        ] );
    }

    // Los campos nuevos se crean sobre una copia: si la escritura no sigue
    // adelante, el layout que se guarde no puede llevarlos.
    $created_layout = $layout;
    $creation       = kaku_refresh_elementor_create( $created_layout, $runs, $post->ID );

    // El campo tras el que iban ya no está, o de los widgets que creó una
    // escritura anterior quedan unos sí y otros no: el layout no es el que se
    // analizó.
    if ( $creation['missing'] !== [] || $creation['conflict'] ) {
        return new WP_Error( 'drift_detected', 'The post layout was edited in WordPress.', [
            'status'       => 409,
            'current_hash' => $current_hash,
        ] );
    }

    if ( $creation['invalid'] !== [] ) {
        return new WP_Error( 'invalid_field', 'Some new fields cannot be created.', [
            'status' => 422,
            'fields' => $creation['invalid'],
        ] );
    }

    // Concurrencia optimista sobre el texto de la entrada: si alguno de sus
    // campos cambió desde el análisis, no se pisa a ciegas. Salvo que la
    // entrada tenga ya exactamente lo que llega —también los widgets que había
    // que crear—: es el reintento de una escritura que se hizo y cuya
    // respuesta se perdió por el camino, y rechazarla obligaría a rehacer un
    // trabajo que ya está publicado.
    $drifted = is_string( $expected_hash ) && $expected_hash !== '' && ! $force && $current_hash !== $expected_hash;
    $written = $outcome['changed'] + $creation['created'];

    if ( $drifted && $written > 0 ) {
        return new WP_Error( 'drift_detected', 'The post was edited in WordPress.', [
            'status'       => 409,
            'current_hash' => $current_hash,
        ] );
    }

    // Sin nada que escribir —el reintento de una escritura que ya se hizo, o un
    // texto igual al que hay— la entrada no se toca: su fecha de modificación,
    // el aviso a las cachés y la marca de contenido de IA siguen como los dejó
    // la escritura que de verdad puso ese texto.
    if ( $written > 0 ) {
        $result = kaku_save_elementor( $post->ID, $created_layout );
        if ( is_wp_error( $result ) ) {
            return kaku_write_error( $result );
        }

        // Guardar no dice si la escritura llegó a la base de datos: se vuelve a
        // leer lo guardado. Si sigue siendo el layout de antes, no llegó, y dar
        // la entrada por publicada dejaría el refresh cerrado sin que la página
        // cambie. Lo que haya guardado manda también sobre la huella que se
        // devuelve: Elementor sanea el layout al guardarlo (ver
        // kaku_save_elementor), como WordPress el `post_content`, y lo que queda
        // tras ese saneado es lo que hay en la entrada.
        $saved = kaku_refresh_elementor_layout( $post->ID );
        if ( $saved === null || $saved === $stored ) {
            return new WP_Error( 'update_failed', 'The post layout could not be saved.', [ 'status' => 500 ] );
        }
        $layout = $saved;

        // Contenido editado por la IA, no generado (ver ai-content/marking.php).
        // Va antes de avisar a WordPress: ese aviso pinta la entrada entera, es
        // lo que puede no llegar a terminar en un sitio lento, y el texto de la
        // IA ya está en la página.
        kaku_mark_ai_content( $post->ID, KAKU_AI_EDITED );

        if ( $creation['created'] > 0 ) {
            kaku_refresh_elementor_forget_styles( $post->ID );
        }

        kaku_refresh_elementor_sync_plain_text( $post->ID );
    }

    return rest_ensure_response( [
        'success'      => true,
        'post_id'      => $post->ID,
        'post_url'     => get_permalink( $post->ID ),
        'builder'      => 'elementor',
        'created'      => $creation['created'],
        'content_hash' => kaku_refresh_elementor_hash( kaku_refresh_elementor_fields( $layout ) ),
    ] );
}
