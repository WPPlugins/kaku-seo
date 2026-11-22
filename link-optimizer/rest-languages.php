<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Todos los idiomas en la REST pública de WordPress, cuando la pide Kaku.
 *
 * El Link Optimizer necesita el HTML de cada entrada y página tal y como se
 * publica, y lo lee de `/wp/v2/posts` y `/wp/v2/pages`, que es la única fuente
 * que lo sirve ya pintado. Los multilingües no responden ahí lo mismo: WPML
 * devuelve solo el idioma por defecto, y Polylang (en su versión gratuita) todos
 * los idiomas mezclados y sin decir el de cada entrada. Con la marca
 * `kaku_all_languages` y la credencial de Kaku, la consulta pasa a incluir todos
 * los idiomas y cada entrada viaja con el suyo en `kaku_lang`, así que Kaku hace
 * la misma petición sea cual sea el multilingüe del sitio.
 *
 * Fuera de las peticiones de Kaku la REST no cambia en nada: ni la consulta, ni
 * los campos de la respuesta, ni su esquema.
 */
foreach ( [ 'post', 'page' ] as $kaku_rest_type ) {
    add_filter( "rest_{$kaku_rest_type}_query", 'kaku_rest_all_languages_query', 10, 2 );
    add_filter( "rest_prepare_{$kaku_rest_type}", 'kaku_rest_add_language', 10, 3 );
}
unset( $kaku_rest_type );

/**
 * Los dos filtros son públicos y cualquier plugin puede aplicarlos por su
 * cuenta, con menos argumentos o con otra cosa en su lugar: sin una petición de
 * la REST de por medio no se toca nada, en vez de tumbar la página con un error
 * de tipos.
 *
 * @param mixed $request
 */
function kaku_rest_wants_all_languages( $request ): bool {
    return $request instanceof WP_REST_Request
        && (bool) $request->get_param( 'kaku_all_languages' )
        && kaku_is_kaku_request( $request );
}

/**
 * @param mixed $args
 * @param mixed $request
 * @return mixed
 */
function kaku_rest_all_languages_query( $args, $request = null ) {
    if ( ! is_array( $args ) || ! kaku_rest_wants_all_languages( $request ) ) {
        return $args;
    }

    return kaku_all_languages_query_args( $args );
}

/**
 * Añade a cada entrada su idioma según el multilingüe del sitio (null sin
 * multilingüe). Va en la respuesta y no como campo registrado para no tocar la
 * REST de nadie más.
 *
 * @param mixed $response
 * @param mixed $post
 * @param mixed $request
 * @return mixed
 */
function kaku_rest_add_language( $response, $post = null, $request = null ) {
    if ( ! $response instanceof WP_REST_Response || ! $post instanceof WP_Post || ! kaku_rest_wants_all_languages( $request ) ) {
        return $response;
    }

    $data              = $response->get_data();
    $data['kaku_lang'] = kaku_get_post_language( $post->ID );
    $response->set_data( $data );

    return $response;
}
