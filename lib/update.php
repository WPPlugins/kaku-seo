<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Actualizaciones del plugin. Las sirve el directorio de wordpress.org y las
 * aplica WordPress, como las de cualquier otro plugin; aquí solo queda lo que Kaku
 * necesita saber de ellas: qué versión queda instalada, porque de ella depende que
 * Kaku deje usar las herramientas.
 */

/**
 * Tras una actualización del plugin —desde la pantalla de plugins o automática—
 * lee la versión del fichero recién instalado y se la comunica a Kaku. La
 * constante KAKU_PLUGIN_VERSION en memoria sigue siendo la anterior durante esta
 * misma petición.
 */
function kaku_after_plugin_upgrade( $upgrader, $hook_extra ) {
    if ( ! is_array( $hook_extra ) ) {
        return;
    }

    if ( ( $hook_extra['action'] ?? '' ) !== 'update' || ( $hook_extra['type'] ?? '' ) !== 'plugin' ) {
        return;
    }

    // Una sola actualización trae 'plugin' (string); una en lote, 'plugins' (array).
    $updated_plugins = $hook_extra['plugins'] ?? ( isset( $hook_extra['plugin'] ) ? [ $hook_extra['plugin'] ] : [] );

    if ( ! in_array( plugin_basename( KAKU_PLUGIN_FILE ), (array) $updated_plugins, true ) ) {
        return;
    }

    $new_version = kaku_installed_version();
    $api_key     = get_option( 'kaku_api_key' );
    $site_uuid   = get_option( 'kaku_site_uuid' );

    if ( ! $new_version || ! $api_key || ! $site_uuid ) {
        return;
    }

    // Sin esperar la respuesta: no se usa, y la actualización no tiene por qué
    // quedarse parada si Kaku tarda en contestar.
    wp_remote_post( KAKU_BACKEND_URL . '/api/reconnect-site', [
        'timeout'  => 10,
        'blocking' => false,
        'headers'  => [
            'Accept'        => 'application/json',
            'Authorization' => 'Bearer ' . $api_key,
        ],
        'body'     => [
            'uuid'           => $site_uuid,
            'plugin_version' => $new_version,
            'silent'         => 1,
        ],
    ] );
}
add_action( 'upgrader_process_complete', 'kaku_after_plugin_upgrade', 10, 2 );

/** La versión del plugin que hay en disco, que tras actualizar ya no es la cargada. */
function kaku_installed_version(): ?string {
    if ( ! function_exists( 'get_plugin_data' ) ) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }

    wp_clean_plugins_cache( false );
    $plugin_data = get_plugin_data( KAKU_PLUGIN_FILE, false, false );
    $version     = $plugin_data['Version'] ?? '';

    return is_string( $version ) && '' !== $version ? $version : null;
}
