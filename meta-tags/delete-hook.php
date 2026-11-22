<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

// El aviso cubre tanto el borrado definitivo como el envío a la papelera: en
// ambos casos la página deja de existir de cara al SEO. El sync solo recorre
// publish/draft, así que sin el aviso de papelera una página trasheada
// sobreviviría en Kaku (operable, gastando cuota) hasta el siguiente análisis
// completo. Si el post trasheado se borra definitivamente después, el segundo
// aviso no encuentra fila que borrar y es inocuo.
add_action( 'before_delete_post', 'kaku_on_post_deleted' );
add_action( 'trashed_post', 'kaku_on_post_deleted' );

/**
 * Los tipos de contenido que `/kaku/v1/pages` lleva a Kaku. Los productos, aunque
 * WooCommerce ya no esté activo: la fila que se sincronizó con él sigue en Kaku.
 */
const KAKU_DELETION_NOTIFIED_TYPES = [ 'post', 'page', 'product' ];

/**
 * Estados de lo que Kaku nunca llegó a leer: los borradores automáticos, que el
 * cron diario de WordPress borra por tandas, y lo que hereda el estado de otra
 * entrada. Las revisiones ya quedan fuera por su tipo.
 */
const KAKU_DELETION_IGNORED_STATUSES = [ 'auto-draft', 'inherit' ];

function kaku_on_post_deleted( $post_id ) {
    $post = get_post( $post_id );

    if ( ! $post
        || ! in_array( $post->post_type, KAKU_DELETION_NOTIFIED_TYPES, true )
        || in_array( $post->post_status, KAKU_DELETION_IGNORED_STATUSES, true ) ) {
        return;
    }

    $api_key   = get_option( 'kaku_api_key' );
    $site_uuid = get_option( 'kaku_site_uuid' );

    if ( ! $api_key || ! $site_uuid ) {
        return;
    }

    // Sin esperar la respuesta, que no se usa: va dentro del borrado, y vaciar
    // la papelera haría esperar a Kaku una vez por entrada.
    wp_remote_post( KAKU_BACKEND_URL . '/api/page-deleted', [
        'timeout'  => 5,
        'blocking' => false,
        'headers'  => [
            'Accept'        => 'application/json',
            'Authorization' => 'Bearer ' . $api_key,
        ],
        'body'     => [
            'uuid'    => $site_uuid,
            'post_id' => $post_id,
        ],
    ] );
}
