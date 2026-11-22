<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Endpoint REST para mover un post a la papelera de WordPress desde Kaku.
 * Laravel lo llama cuando el usuario borra un post (individual o en bloque)
 * con la opción "borrar también de WordPress" activada.
 *
 * Se usa una ruta propia bajo kaku/v1/* en vez de la API core /wp/v2/posts/{id}
 * porque la API core no acepta el Bearer api_key del plugin (espera Application
 * Passwords / cookie auth), y un fallo silencioso dejaría el post en WP.
 */
add_action( 'rest_api_init', function () {
    register_rest_route( 'kaku/v1', '/delete-post/(?P<id>\d+)', [
        'methods'             => 'DELETE',
        'callback'            => 'kaku_trash_post',
        'permission_callback' => 'kaku_rest_permission',
        'args'                => [
            'id' => [
                'validate_callback' => fn( $value ) => is_numeric( $value ) && (int) $value > 0,
            ],
        ],
    ] );
} );

function kaku_trash_post( WP_REST_Request $request ) {
    $post_id = absint( $request->get_param( 'id' ) );
    $post    = get_post( $post_id );

    // Kaku solo envía a la papelera los artículos que publicó él: los que llevan
    // la marca de contenido generado (ver ai-content/marking.php) o, mientras el
    // marcado retroactivo no los alcanza, el rastro que dejaban las versiones
    // anteriores al crearlos (ver ai-content/backfill.php). El resto del
    // contenido del sitio no lo borra nunca.
    $kind = $post ? ( kaku_ai_content_kind( $post_id ) ?? kaku_ai_marking_backfill_kind( $post_id ) ) : null;
    if ( ! $post || ! in_array( $post->post_type, [ 'post', 'page' ], true ) || KAKU_AI_GENERATED !== $kind ) {
        return new WP_Error( 'not_found', 'Post not found', [ 'status' => 404 ] );
    }

    // Reintento idempotente: con el post ya en la papelera el trabajo está
    // hecho — wp_trash_post devolvería false y un reintento (respuesta perdida
    // del primer intento) fallaría para siempre.
    if ( 'trash' === get_post_status( $post ) ) {
        return rest_ensure_response( [
            'post_id' => $post_id,
            'status'  => 'trash',
        ] );
    }

    $result = wp_trash_post( $post_id );

    if ( ! $result ) {
        return new WP_Error( 'trash_failed', 'Could not move the post to trash', [ 'status' => 500 ] );
    }

    return rest_ensure_response( [
        'post_id' => $post_id,
        'status'  => 'trash',
    ] );
}
