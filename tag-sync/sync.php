<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Devuelve todos los tags del site (taxonomía "post_tag") como un array
 * de objetos con: id, name, slug, lang.
 */
function kaku_detect_tags() {
    $out = [];
    foreach ( kaku_terms_in_all_languages( 'post_tag' ) as $t ) {
        $out[] = [
            'id'   => (int) $t->term_id,
            'name' => $t->name,
            'slug' => $t->slug,
            'lang' => kaku_get_term_language( $t ),
        ];
    }

    return $out;
}

/**
 * Manda a Kaku la lista completa de tags. Con `$wait` espera la respuesta y
 * devuelve si Kaku la aceptó; sin él la manda sin esperar y devuelve false.
 */
function kaku_send_tags( array $tags, bool $wait ): bool {
    $response = wp_remote_post( KAKU_BACKEND_URL . '/api/sync-tags', [
        'timeout'  => $wait ? 5 : 10,
        'blocking' => $wait,
        'headers'  => [
            'Accept'        => 'application/json',
            'Authorization' => 'Bearer ' . get_option( 'kaku_api_key' ),
        ],
        'body'     => [
            'uuid' => get_option( 'kaku_site_uuid' ),
            'tags' => $tags,
        ],
    ] );

    if ( ! $wait || is_wp_error( $response ) ) {
        return false;
    }

    $code = (int) wp_remote_retrieve_response_code( $response );

    return $code >= 200 && $code < 300;
}

/**
 * Avisa a Kaku al crear, editar o borrar un tag. Sin esperar la respuesta: va
 * dentro del guardado del término. No da el envío por confirmado; eso lo hace la
 * comprobación del escritorio (`kaku_maybe_sync_tags`), que lo repite si no llegó.
 */
function kaku_sync_tags() {
    if ( ! kaku_is_connected() ) {
        return;
    }

    kaku_send_tags( kaku_detect_tags(), false );
}

// Los hooks de la taxonomía ya son solo de tags, y la función no necesita ningún
// argumento: manda la lista entera, que al borrar ya no lleva el término.
add_action( 'created_post_tag', 'kaku_sync_tags', 10, 0 );
add_action( 'edited_post_tag',  'kaku_sync_tags', 10, 0 );
add_action( 'delete_post_tag',  'kaku_sync_tags', 10, 0 );

/** Lo último que Kaku confirmó haber recibido de los tags. */
define( 'KAKU_TAGS_HASH', 'kaku_tags_hash' );

/** Marca de espera entre dos comprobaciones de los tags desde el escritorio. */
define( 'KAKU_TAGS_CHECK', 'kaku_tags_checked' );

/**
 * Sync defensivo desde el escritorio, como el de las categorías
 * (`kaku_maybe_sync_categories`): solo un 2xx da los tags por entregados.
 */
function kaku_maybe_sync_tags() {
    if ( ! kaku_is_connected() || ! kaku_sync_check_due( KAKU_TAGS_CHECK ) ) {
        return;
    }

    $tags = kaku_detect_tags();
    $hash = md5( wp_json_encode( $tags ) );

    if ( get_option( KAKU_TAGS_HASH ) === $hash ) {
        return;
    }

    if ( kaku_send_tags( $tags, true ) ) {
        update_option( KAKU_TAGS_HASH, $hash );
    }
}
add_action( 'admin_init', 'kaku_maybe_sync_tags' );

/**
 * Asigna tags a un post recién creado. Si no se pasan ids, no hace nada.
 */
function kaku_assign_post_tags( $post_id, $tag_ids ) {
    if ( ! is_array( $tag_ids ) || empty( $tag_ids ) ) {
        return;
    }

    $clean = [];
    foreach ( $tag_ids as $id ) {
        $id = (int) $id;
        if ( $id > 0 && term_exists( $id, 'post_tag' ) ) {
            $clean[] = $id;
        }
    }

    if ( ! empty( $clean ) ) {
        wp_set_post_tags( $post_id, $clean, false );
    }
}
