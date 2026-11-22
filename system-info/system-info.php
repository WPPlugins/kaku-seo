<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Recolección de información del entorno del WP del cliente:
 * versiones de PHP/WP/MySQL, límites de memoria y ejecución, y disponibilidad
 * de extensiones necesarias. Lo consume el panel de Kaku para mostrar un
 * "System health" con avisos cuando el host no cumple los mínimos.
 *
 * Los valores se serializan tal cual los reporta PHP (memory_limit en formato
 * shorthand, "256M") porque el backend hace la conversión a bytes y compara
 * contra su propia tabla de mínimos.
 */
function kaku_collect_system_info() {
    global $wp_version, $wpdb;

    $mysql_version = '';
    if ( isset( $wpdb ) ) {
        $mysql_version = method_exists( $wpdb, 'db_version' ) ? (string) $wpdb->db_version() : '';
        if ( $mysql_version === '' ) {
            $raw = $wpdb->get_var( 'SELECT VERSION()' );
            $mysql_version = is_string( $raw ) ? $raw : '';
        }
    }

    $upload_max = (string) ini_get( 'upload_max_filesize' );
    $post_max   = (string) ini_get( 'post_max_size' );
    $mem_limit  = (string) ini_get( 'memory_limit' );

    return [
        'plugin_version'      => KAKU_PLUGIN_VERSION,
        'php_version'         => PHP_VERSION,
        'wp_version'          => isset( $wp_version ) ? (string) $wp_version : '',
        'mysql_version'       => $mysql_version,
        'server_software'     => isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['SERVER_SOFTWARE'] ) ) : '',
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
