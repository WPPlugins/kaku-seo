<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * POST /kaku/v1/products/{id}/optimize
 *
 * Aplica los cambios SEO al producto WooCommerce indicado. Solo se actualizan
 * los campos presentes en el body — los demás se dejan tal cual.
 *
 * Body (todos opcionales pero al menos uno requerido):
 *   title              (string)  post_title del producto
 *   meta_title         (string)  SEO title (Yoast/Rank Math/AIOSEO/SEOPress)
 *   meta_description   (string)  SEO description
 *   short_description  (string)  post_excerpt (= "Descripción corta" en Woo)
 *   long_description   (string)  post_content (= "Descripción" larga)
 *   faq                (array)   [{question, answer}, ...] guardado en meta _kaku_faq
 */
add_action( 'rest_api_init', function () {
    register_rest_route( 'kaku/v1', '/products/(?P<id>\d+)/optimize', [
        'methods'             => 'POST',
        'callback'            => 'kaku_handle_optimize_product',
        'permission_callback' => 'kaku_rest_permission',
        'args'                => [
            'id' => [
                'validate_callback' => fn( $v ) => is_numeric( $v ),
            ],
        ],
    ] );
} );

function kaku_handle_optimize_product( WP_REST_Request $request ) {
    if ( ! class_exists( 'WooCommerce' ) ) {
        return new WP_Error( 'woocommerce_inactive', 'WooCommerce is not active on this site', [ 'status' => 422 ] );
    }

    $post_id = (int) $request->get_param( 'id' );
    $post    = get_post( $post_id );
    // Un producto en la papelera ya no renderiza ficha: escribirlo fingiría
    // éxito sobre contenido muerto y el dashboard lo cerraría como publicado.
    // Mismo 404 que un producto inexistente, igual que el módulo de meta-tags.
    if ( ! $post || $post->post_type !== 'product' || $post->post_status === 'trash' ) {
        return new WP_Error( 'not_found', 'Product not found', [ 'status' => 404 ] );
    }

    $title             = $request->get_param( 'title' );
    $meta_title        = $request->get_param( 'meta_title' );
    $meta_description  = $request->get_param( 'meta_description' );
    $short_description = $request->get_param( 'short_description' );
    $long_description  = $request->get_param( 'long_description' );
    $faq               = $request->get_param( 'faq' );

    // Estos campos se reemplazan enteros por texto del modelo, así que se
    // sanean sin riesgo de perder marcado del cliente: aquí no se conserva nada
    // de lo que había. El modelo redacta a partir del contenido del propio
    // producto, que cualquiera con permiso de edición controla.
    $update = [ 'ID' => $post_id ];
    if ( is_string( $title ) && $title !== '' ) {
        $update['post_title'] = sanitize_text_field( $title );
    }
    if ( is_string( $short_description ) ) {
        $update['post_excerpt'] = wp_kses_post( $short_description );
    }
    if ( is_string( $long_description ) ) {
        $update['post_content'] = wp_kses_post( $long_description );
    }

    if ( count( $update ) > 1 ) {
        // Guardar vuelve a filtrar la ficha entera, también los campos que esta
        // petición no reemplaza: si el filtro fuera a quitarles algo que ya
        // tenían —un vídeo incrustado en la descripción—, no se guarda nada.
        // Se comprueba sobre lo que va a quedar guardado: lo reemplazado es
        // texto ya saneado y pasa; lo que se conserva es lo que está en riesgo.
        $pending = clone $post;
        foreach ( [ 'post_title', 'post_excerpt', 'post_content' ] as $field ) {
            if ( isset( $update[ $field ] ) ) {
                $pending->{$field} = $update[ $field ];
            }
        }

        if ( ! kaku_post_fields_survive_filter( $pending ) || ! kaku_content_survives_filter( (string) $pending->post_content ) ) {
            return kaku_unfiltered_markup_error();
        }

        // wp_slash: wp_update_post desliza el array antes del UPDATE, así que
        // sin esto la descripción pierde un nivel de barras invertidas.
        $result = wp_update_post( wp_slash( $update ), true );

        if ( is_wp_error( $result ) ) {
            return kaku_write_error( $result );
        }
    }

    if ( is_string( $meta_title ) || is_string( $meta_description ) ) {
        kaku_write_seo_meta(
            $post_id,
            is_string( $meta_title ) ? sanitize_text_field( $meta_title ) : null,
            is_string( $meta_description ) ? sanitize_textarea_field( $meta_description ) : null
        );
    }

    $clean = [];
    if ( is_array( $faq ) ) {
        // Normalizamos: solo aceptamos pares {question, answer} no vacíos.
        foreach ( $faq as $item ) {
            if ( ! is_array( $item ) ) continue;
            $q = isset( $item['question'] ) ? trim( (string) $item['question'] ) : '';
            $a = isset( $item['answer'] ) ? trim( (string) $item['answer'] ) : '';
            if ( $q === '' || $a === '' ) continue;
            // La pregunta viaja al JSON-LD de la ficha y la respuesta al HTML
            // de la pestaña: se guardan ya saneadas, no al pintarlas.
            $clean[] = [ 'question' => sanitize_text_field( $q ), 'answer' => wp_kses_post( $a ) ];
        }
        if ( $clean ) {
            // update_post_meta desliza lo que recibe: sin wp_slash, una barra
            // invertida de una respuesta se perdería al guardar.
            update_post_meta( $post_id, '_kaku_faq', wp_slash( $clean ) );
        } else {
            delete_post_meta( $post_id, '_kaku_faq' );
        }
    }

    // La ficha pasa a enseñar texto de la IA sobre un producto que ya existía:
    // contenido editado (ver ai-content/marking.php). Las metas solas no la
    // marcan, porque no aparecen en la página.
    $wrote_ai_text = isset( $update['post_title'] )
        || ( isset( $update['post_excerpt'] ) && $update['post_excerpt'] !== '' )
        || ( isset( $update['post_content'] ) && $update['post_content'] !== '' )
        || $clean !== [];

    if ( $wrote_ai_text ) {
        kaku_mark_ai_content( $post_id, KAKU_AI_EDITED );
    }

    return rest_ensure_response( [
        'success'  => true,
        'post_id'  => $post_id,
        'post_url' => get_permalink( $post_id ),
    ] );
}
