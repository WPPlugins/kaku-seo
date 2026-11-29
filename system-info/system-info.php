<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Recolección de información del entorno del WP del cliente: versiones del
 * plugin, de PHP y de WordPress, límites de memoria y ejecución, y
 * disponibilidad de extensiones necesarias. Lo consume el panel de Kaku para
 * mostrar un "System health" con avisos cuando el host no cumple los mínimos.
 *
 * Los valores se serializan tal cual los reporta PHP (memory_limit en formato
 * shorthand, "256M") porque el backend hace la conversión a bytes y compara
 * contra su propia tabla de mínimos.
 */
function kaku_collect_system_info() {
    global $wp_version;

    $upload_max = (string) ini_get( 'upload_max_filesize' );
    $post_max   = (string) ini_get( 'post_max_size' );
    $mem_limit  = (string) ini_get( 'memory_limit' );

    return [
        'plugin_version'      => KAKU_PLUGIN_VERSION,
        'php_version'         => PHP_VERSION,
        'wp_version'          => isset( $wp_version ) ? (string) $wp_version : '',
        'memory_limit'        => $mem_limit,
        'max_execution_time'  => (int) ini_get( 'max_execution_time' ),
        'post_max_size'       => $post_max,
        'upload_max_filesize' => $upload_max,
        'extensions'          => [
            'curl' => function_exists( 'curl_init' ),
        ],
    ];
}

/**
 * GET /kaku/v1/system-info — el backend lo invoca on-demand desde el panel
 * para refrescar el snapshot guardado en site_configurations.
 */
add_action( 'rest_api_init', function () {
    register_rest_route( 'kaku/v1', '/system-info', [
        'methods'             => 'GET',
        'callback'            => 'kaku_handle_get_system_info',
        'permission_callback' => 'kaku_rest_permission',
    ] );
} );

function kaku_handle_get_system_info( WP_REST_Request $request ) {
    return rest_ensure_response( kaku_collect_system_info() );
}
