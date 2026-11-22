<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

add_action( 'rest_api_init', function () {
    register_rest_route( 'kaku/v1', '/meta-tags', [
        'methods'             => 'POST',
        'callback'            => 'kaku_handle_write_meta_tags',
        'permission_callback' => 'kaku_rest_permission',
    ] );
} );

function kaku_handle_write_meta_tags( WP_REST_Request $request ) {
    $post_id    = absint( $request->get_param( 'post_id' ) );
    $meta_title = sanitize_text_field( kaku_string_param( $request, 'meta_title' ) );
    $meta_desc  = sanitize_textarea_field( kaku_string_param( $request, 'meta_description' ) );

    // Comparación estricta con '': un chequeo falsy rechazaría el string "0",
    // que es un valor legítimo (aunque improbable) para una meta.
    if ( $post_id <= 0 || $meta_title === '' || $meta_desc === '' ) {
        return new WP_Error( 'invalid_params', 'post_id, meta_title and meta_description are required', [ 'status' => 422 ] );
    }

    $post = get_post( $post_id );

    // Un post en la papelera ya no renderiza meta: escribirla fingiría éxito
    // sobre contenido muerto. Mismo 404 que un post inexistente, y que lo que no
    // es contenido que Kaku lista.
    if ( ! $post || $post->post_status === 'trash' || ! kaku_is_listed_post_type( $post->post_type ) ) {
        return new WP_Error( 'not_found', 'Post not found', [ 'status' => 404 ] );
    }

    $written = kaku_write_seo_meta( $post_id, $meta_title, $meta_desc );

    // Sin un plugin SEO soportado activo nadie renderiza estas claves de post_meta:
    // escribirlas sería un no-op silencioso (filas en la BD que no salen al <head>).
    // Fallamos explícito en vez de fingir éxito.
    if ( ! $written ) {
        return new WP_Error( 'no_seo_plugin', 'No supported SEO plugin is active to store the meta tags.', [ 'status' => 422 ] );
    }

    return rest_ensure_response( [ 'status' => 'ok' ] );
}
