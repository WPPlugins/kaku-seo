<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** La primera línea del fichero de conexión del ZIP; los datos van debajo. */
define( 'KAKU_CONNECT_FILE_GUARD', '<?php exit; ?>' );

/**
 * Los datos de conexión del ZIP que se descarga desde la cuenta de Kaku
 * (`kaku-connect.php`): el sitio, su código de activación y la dirección de Kaku.
 * Null en la copia del directorio, que no lo trae, o si el fichero no tiene la forma
 * con la que lo genera Kaku.
 *
 * Son datos en JSON y se leen como texto: el plugin no ejecuta nada que no se
 * publique con él. El fichero es un `.php` que empieza con un `exit` porque la
 * carpeta del plugin es pública: pedido por la web, el servidor lo ejecuta y no
 * enseña nada, mientras que un `.json` lo serviría tal cual, y con el uuid y el
 * código cualquiera obtendría la clave de la cuenta.
 *
 * @return array{site_uuid: string, token: string, backend_url: string}|null
 */
function kaku_bundled_connection( ?string $file = null ): ?array {
    $file = $file ?? dirname( __DIR__ ) . '/kaku-connect.php';

    if ( ! is_readable( $file ) ) {
        return null;
    }

    $raw = (string) file_get_contents( $file );

    if ( 0 !== strpos( $raw, KAKU_CONNECT_FILE_GUARD ) ) {
        return null;
    }

    $data = json_decode( substr( $raw, strlen( KAKU_CONNECT_FILE_GUARD ) ), true );

    if ( ! is_array( $data ) ) {
        return null;
    }

    $uuid    = $data['site_uuid'] ?? null;
    $token   = $data['token'] ?? null;
    $backend = $data['backend_url'] ?? null;

    if ( ! is_string( $uuid ) || ! preg_match( '/^[0-9a-f-]{36}$/i', $uuid )
        || ! is_string( $token ) || ! preg_match( '/^[A-Za-z0-9]{20,100}$/', $token )
        || ! is_string( $backend ) || ! preg_match( '#^https?://[A-Za-z0-9.-]+(:[0-9]{1,5})?$#', $backend ) ) {
        return null;
    }

    return [
        'site_uuid'   => $uuid,
        'token'       => $token,
        'backend_url' => $backend,
    ];
}

/** Forma de la credencial de la cuenta que entrega Kaku. */
define( 'KAKU_API_KEY_PATTERN', '/^[A-Za-z0-9]{20,128}$/' );

/**
 * Conecta el sitio con Kaku canjeando el código de activación de un sitio por la
 * credencial de la cuenta. Lo llaman la activación del ZIP, que trae los datos en
 * `kaku-connect.php`, y la vuelta del botón «Connect to Kaku». Con el sitio ya
 * conectado no hace nada; la conexión de un clic, que sí sustituye una conexión
 * existente, canjea el código con `kaku_request_site_credentials`.
 *
 * Devuelve true si el sitio queda conectado. Si no, el motivo queda en la opción
 * `kaku_connect_error`, que enseñan la página «Kaku» y el aviso del escritorio;
 * el plugin sigue activo para que se pueda volver a intentar desde allí.
 */
function kaku_activation_validation( string $site_uuid, string $validation_token ): bool {
    if ( kaku_is_connected() ) {
        return true;
    }

    $credentials = kaku_request_site_credentials( $site_uuid, $validation_token );

    if ( is_wp_error( $credentials ) ) {
        kaku_set_connect_error( $credentials->get_error_message() );
        return false;
    }

    kaku_store_connection( $site_uuid, $credentials );

    return true;
}

/**
 * Pide a Kaku la credencial de la cuenta a cambio del código de activación de un
 * sitio, sin tocar nada de este WordPress: quien llama decide qué hacer con la
 * conexión que hubiera. Un código solo vale una vez, así que la credencial que
 * devuelve hay que guardarla (`kaku_store_connection`).
 *
 * El rechazo lleva como mensaje la frase que se le enseña al administrador.
 *
 * @return array{api_key: string, site_name: string}|WP_Error
 */
function kaku_request_site_credentials( string $site_uuid, string $validation_token ) {
    $response = wp_remote_post( KAKU_BACKEND_URL . '/api/validate-site', [
        'timeout' => 20,
        'headers' => [
            'Accept'                  => 'application/json',
            'X-Kaku-Validation-Token' => $validation_token,
        ],
        'body'    => [
            'uuid'               => $site_uuid,
            'domain'             => get_site_url(),
            'plugin_version'     => KAKU_PLUGIN_VERSION,
            'page_builders'      => implode( ',', kaku_detect_page_builders() ),
            'multilingual'       => implode( ',', kaku_detect_multilingual() ),
            'seo_plugins'        => implode( ',', kaku_detect_seo() ),
            'security'           => implode( ',', kaku_detect_security() ),
            'ecommerce'          => implode( ',', kaku_detect_ecommerce() ),
            'languages'          => kaku_detect_languages(),
            'i18n_media_enabled' => kaku_detect_media_translation(),
            'categories'         => kaku_detect_categories(),
            'tags'               => kaku_detect_tags(),
            'system_info'        => wp_json_encode( kaku_collect_system_info() ),
        ],
    ] );

    if ( is_wp_error( $response ) ) {
        return new WP_Error(
            'kaku_unreachable',
            __( 'This site could not reach Kaku. Check that it can make outgoing connections and try again.', 'kaku-seo' )
        );
    }

    $code    = (int) wp_remote_retrieve_response_code( $response );
    $body    = json_decode( wp_remote_retrieve_body( $response ), true );
    $api_key = is_array( $body ) && isset( $body['api_key'] ) && is_string( $body['api_key'] ) ? $body['api_key'] : '';

    // La credencial viaja después en la cabecera de cada aviso a Kaku: lo que no
    // tiene su forma no se guarda.
    if ( 200 === $code && preg_match( KAKU_API_KEY_PATTERN, $api_key ) ) {
        return [
            'api_key'   => $api_key,
            'site_name' => isset( $body['site_name'] ) && is_string( $body['site_name'] ) ? sanitize_text_field( $body['site_name'] ) : '',
        ];
    }

    return new WP_Error(
        'kaku_rejected',
        kaku_rejection_message( $body )
            ?? __( 'Kaku could not complete the connection right now. Try again in a few minutes.', 'kaku-seo' )
    );
}

/**
 * Guarda la conexión que Kaku acaba de aceptar, sustituyendo la que hubiera.
 *
 * @param array{api_key: string, site_name: string} $credentials
 */
function kaku_store_connection( string $site_uuid, array $credentials ): void {
    update_option( 'kaku_site_uuid', $site_uuid );
    update_option( 'kaku_api_key', $credentials['api_key'] );
    // Cómo se llama el sitio en Kaku, para que la página «Kaku» diga a qué está conectado.
    update_option( 'kaku_site_name', $credentials['site_name'], false );
    delete_option( 'kaku_connect_error' );
    set_transient( 'kaku_connected_notice', 1, 5 * MINUTE_IN_SECONDS );
}

/**
 * La frase con la que Kaku explica un rechazo (código caducado, dominio que no
 * coincide con el de la cuenta…), que es lo que el administrador necesita leer.
 *
 * Kaku la manda en `error`, salvo en sus rechazos genéricos, que llevan ahí un
 * código (`too_many_requests`) y la frase en `message`. Un `message` sin código es
 * el del servidor por su cuenta («Server Error»), en inglés y sin nada que hacer
 * con él: null, y se enseña el aviso propio.
 *
 * @param mixed $body Respuesta de Kaku, ya decodificada.
 */
function kaku_rejection_message( $body ): ?string {
    if ( ! is_array( $body ) ) {
        return null;
    }

    $error   = isset( $body['error'] ) && is_string( $body['error'] ) ? trim( $body['error'] ) : '';
    $message = isset( $body['message'] ) && is_string( $body['message'] ) ? trim( $body['message'] ) : '';
    $is_code = static function ( string $text ): bool {
        return (bool) preg_match( '/^[a-z0-9_]+$/', $text );
    };

    if ( '' !== $error && ! $is_code( $error ) ) {
        return $error;
    }

    if ( '' !== $error && '' !== $message && ! $is_code( $message ) ) {
        return $message;
    }

    return null;
}

/** Guarda el motivo por el que no se pudo conectar, hasta que se conecte. */
function kaku_set_connect_error( string $message ): void {
    update_option( 'kaku_connect_error', sanitize_text_field( $message ), false );
}
