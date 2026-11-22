<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Conexión de un clic desde Kaku.
 *
 * Un administrador de este WordPress aprueba en su pantalla de contraseñas de
 * aplicación que Kaku se conecte. Con esa aprobación, Kaku instala y activa el
 * plugin y llama aquí con el código de activación de su sitio, que se canjea como en
 * la activación de siempre (`kaku_request_site_credentials`). Después, Kaku borra la
 * contraseña de la aprobación.
 *
 * La ruta no usa la credencial de Kaku, que todavía no existe: la llama un usuario
 * de este WordPress que puede gestionar sus ajustes. Es el mismo permiso que el
 * botón «Connect to Kaku» de la página «Kaku».
 */

add_action( 'rest_api_init', function () {
    register_rest_route( 'kaku/v1', '/pair', [
        'methods'             => 'POST',
        'callback'            => 'kaku_rest_pair',
        'permission_callback' => 'kaku_pair_permission',
        'args'                => [
            'uuid'  => [
                'type'     => 'string',
                'required' => true,
                'pattern'  => '^[0-9a-fA-F-]{36}$',
            ],
            'token' => [
                'type'     => 'string',
                'required' => true,
                'pattern'  => '^[A-Za-z0-9]{20,100}$',
            ],
        ],
    ] );
} );

function kaku_pair_permission(): bool {
    return current_user_can( 'manage_options' );
}

/**
 * Conecta el sitio con el código que manda Kaku. Si ya estaba conectado, la conexión
 * anterior solo se sustituye cuando Kaku acepta el código: Kaku repite la llamada
 * cuando no le llega la respuesta, y en el segundo intento el código ya está
 * canjeado, así que un rechazo deja la conexión como estaba. Si estaba conectado a
 * otro sitio de Kaku, se le avisa de que se desconecta, como cuando el administrador
 * pulsa Disconnect y vuelve a conectar.
 *
 * @return array{connected: true, site_name: string}|WP_Error
 */
function kaku_rest_pair( WP_REST_Request $request ) {
    $uuid  = (string) $request->get_param( 'uuid' );
    $token = (string) $request->get_param( 'token' );

    $credentials = kaku_request_site_credentials( $uuid, $token );

    if ( is_wp_error( $credentials ) ) {
        // Con el sitio conectado el motivo no se guarda: es el de un código que no
        // llegó a hacer falta, no el de la conexión, que sigue en pie.
        if ( ! kaku_is_connected() ) {
            kaku_set_connect_error( $credentials->get_error_message() );
        }

        return new WP_Error( 'connect_failed', $credentials->get_error_message(), [ 'status' => 422 ] );
    }

    // El aviso va con las credenciales del sitio anterior, antes de sustituirlas.
    if ( kaku_is_connected() && get_option( 'kaku_site_uuid' ) !== $uuid ) {
        kaku_notify_disconnect();
    }

    kaku_store_connection( $uuid, $credentials );

    return [
        'connected' => true,
        'site_name' => $credentials['site_name'],
    ];
}
