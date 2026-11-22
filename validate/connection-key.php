<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * POST /kaku/v1/connection-key — Kaku sustituye la clave con la que habla con
 * este sitio. Cada sitio tiene la suya; los que se conectaron con la de la
 * cuenta reciben la propia por aquí, y la anterior deja de valer en cuanto Kaku
 * apunta la nueva.
 */
add_action( 'rest_api_init', function () {
    register_rest_route( 'kaku/v1', '/connection-key', [
        'methods'             => 'POST',
        'callback'            => 'kaku_rest_set_connection_key',
        'permission_callback' => 'kaku_rest_permission',
        'args'                => [
            'api_key' => [
                'type'     => 'string',
                'required' => true,
                'pattern'  => '^[A-Za-z0-9]{20,128}$',
            ],
        ],
    ] );
} );

/** @return array{updated: true} */
function kaku_rest_set_connection_key( WP_REST_Request $request ): array {
    update_option( 'kaku_api_key', (string) $request->get_param( 'api_key' ) );

    return [ 'updated' => true ];
}
