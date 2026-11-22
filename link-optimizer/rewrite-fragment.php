<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * La acción `rewrite` de `kaku/v1/fix-link`: sustituye un fragmento del
 * contenido que contiene un enlace roto por otro que ya no lo lleva.
 *
 * Existe porque quitar el `<a>` y dejar su texto no siempre arregla la página:
 * un ancla que solo vivía para ser enlace («haz clic aquí», «más información»)
 * se queda como texto que no significa nada. Reescribir la frase es la única
 * salida que deja la página legible.
 *
 * Es la escritura más delicada que hace Kaku, así que va acotada por tres
 * invariantes que se comprueban aquí y no en quien llama:
 *
 *   1. el fragmento a sustituir tiene que contener el enlace roto, con el mismo
 *      buscador de hrefs que usa el resto de `fix-link`. Así esta ruta solo
 *      puede tocar texto que lleva el roto dentro: no sirve para reescribir
 *      contenido cualquiera;
 *   2. lo que lo sustituye no puede seguir llevando ese enlace, o la página se
 *      marcaría como arreglada con el roto todavía dentro;
 *   3. el fragmento tiene que aparecer una sola vez. Si no aparece, el
 *      contenido cambió desde que Kaku lo leyó (o el enlace vive fuera del
 *      contenido editable); si aparece más de una vez, no hay forma de saber
 *      cuál es la que se analizó;
 *   4. no puede aparecer un enlace que no estuviera ya en el fragmento. Quitar
 *      el roto y conservar los demás enlaces de la frase es el trabajo;
 *      estrenar uno no lo es, y un destino inventado acabaría publicado en la
 *      web del cliente.
 *
 * Cualquiera que falle deja la página sin tocar y responde su motivo: quien
 * llama lo reporta para que lo mire una persona.
 */

/** Fragmentos por petición. Cada uno es un `wp_update_post` con sus hooks. */
const KAKU_REWRITE_MAX_FRAGMENTS = 25;

/** Tope de bytes de cada fragmento: una frase con su párrafo, no una página. */
const KAKU_REWRITE_MAX_BYTES = 8192;

/**
 * Resuelve el lote de reescrituras. Cada fragmento lleva su propia página y su
 * propio texto —cada frase es distinta—, así que el lote es una lista de
 * objetos y no una acción común sobre varias páginas.
 *
 * @param  array<int, string>  $variants
 * @return WP_REST_Response|WP_Error
 */
function kaku_fix_link_rewrite_batch( WP_REST_Request $request, array $variants ) {
    $rewrites = $request->get_param( 'rewrites' );

    if ( ! is_array( $rewrites ) || empty( $rewrites ) ) {
        return new WP_Error( 'missing_params', 'rewrites is required for the rewrite action', [ 'status' => 422 ] );
    }

    if ( count( $rewrites ) > KAKU_REWRITE_MAX_FRAGMENTS ) {
        return new WP_Error( 'too_many_sources', 'Too many rewrites in one request', [ 'status' => 422 ] );
    }

    $results = [];

    foreach ( $rewrites as $rewrite ) {
        $results[] = kaku_rewrite_fragment_in_page( $rewrite, $variants );
    }

    return rest_ensure_response( [ 'results' => $results ] );
}

/**
 * Aplica una reescritura en su página. Como el resto de `fix-link`, responde
 * por página sin abortar el lote.
 *
 * @param  mixed  $rewrite
 * @param  array<int, string>  $variants
 * @return array{source_url: string, status: string, post_url?: string}
 */
function kaku_rewrite_fragment_in_page( $rewrite, array $variants ): array {
    if ( ! is_array( $rewrite ) ) {
        return [ 'source_url' => '', 'status' => 'invalid_fragment' ];
    }

    $source_url = isset( $rewrite['source_url'] ) && is_string( $rewrite['source_url'] )
        ? esc_url_raw( $rewrite['source_url'] )
        : '';
    $find    = isset( $rewrite['find'] ) && is_string( $rewrite['find'] ) ? $rewrite['find'] : '';
    $replace = isset( $rewrite['replace'] ) && is_string( $rewrite['replace'] ) ? $rewrite['replace'] : '';

    $fail = static function ( string $status ) use ( $source_url ) {
        return [ 'source_url' => $source_url, 'status' => $status ];
    };

    if ( '' === $source_url || '' === $find || '' === $replace ) {
        return $fail( 'invalid_fragment' );
    }

    if ( strlen( $find ) > KAKU_REWRITE_MAX_BYTES || strlen( $replace ) > KAKU_REWRITE_MAX_BYTES ) {
        return $fail( 'invalid_fragment' );
    }

    // Invariantes 1, 2 y 4: se comprueban antes de resolver la página, porque no
    // dependen de ella y un fallo aquí es de quien llama, no del sitio.
    //
    // Las tres se resuelven buscando enlaces, y **un buscador que no puede
    // contestar no es un «no»**: leído como tal, dejaría pasar la reescritura que
    // sí lleva el roto. Sin respuesta no se escribe.
    $findHasLink = kaku_rewrite_mentions_link( $find, $variants );

    if ( null === $findHasLink ) {
        return $fail( 'fragment_unreadable' );
    }

    if ( ! $findHasLink ) {
        return $fail( 'fragment_without_link' );
    }

    $replaceHasLink = kaku_rewrite_mentions_link( $replace, $variants );

    if ( null === $replaceHasLink ) {
        return $fail( 'fragment_unreadable' );
    }

    if ( $replaceHasLink ) {
        return $fail( 'link_not_removed' );
    }

    if ( ! kaku_rewrite_keeps_links( $find, $replace ) ) {
        return $fail( 'link_added' );
    }

    $post = kaku_link_resolve_source_post( $source_url );

    if ( ! $post ) {
        return $fail( 'post_not_found' );
    }

    // ── Elementor ─────────────────────────────────────────────────────────────
    // Con layout utilizable, la página se pinta desde él y escribir en
    // `post_content` no cambiaría nada visible (ver `fix-link`).
    $layout = kaku_refresh_elementor_layout( $post->ID );

    if ( null !== $layout ) {
        $hits = 0;

        kaku_walk_elementor_html( $layout, function ( &$html ) use ( $find, &$hits ) {
            $hits += substr_count( $html, $find );
        } );

        $verdict = kaku_rewrite_occurrence_verdict( $hits );

        if ( null !== $verdict ) {
            return $fail( $verdict );
        }

        kaku_walk_elementor_html( $layout, function ( &$html ) use ( $find, $replace ) {
            if ( substr_count( $html, $find ) === 1 ) {
                $html = str_replace( $find, $replace, $html );
            }
        } );

        $saved = kaku_link_save_elementor( $post->ID, $layout );

        if ( is_wp_error( $saved ) ) {
            return $fail( kaku_fix_link_failure( $saved ) );
        }

        return [ 'source_url' => $source_url, 'status' => 'fixed', 'post_url' => get_permalink( $post->ID ) ];
    }

    // ── Gutenberg / clásico ───────────────────────────────────────────────────
    $verdict = kaku_rewrite_occurrence_verdict( substr_count( $post->post_content, $find ) );

    if ( null !== $verdict ) {
        return $fail( $verdict );
    }

    $result = kaku_update_post_content( $post->ID, str_replace( $find, $replace, $post->post_content ) );

    if ( is_wp_error( $result ) ) {
        return $fail( kaku_fix_link_failure( $result ) );
    }

    return [ 'source_url' => $source_url, 'status' => 'fixed', 'post_url' => get_permalink( $post->ID ) ];
}

/**
 * El motivo por el que un recuento de apariciones no sirve, o null si sirve
 * (invariante 3). Separado para que las dos vías —layout y `post_content`—
 * no puedan divergir en la regla.
 */
function kaku_rewrite_occurrence_verdict( int $hits ): ?string {
    if ( 0 === $hits ) {
        return 'link_not_found';
    }

    return $hits > 1 ? 'fragment_ambiguous' : null;
}

/**
 * ¿La reescritura se limita a los enlaces que ya había? (invariante 4). Cada
 * destino de `replace` tiene que estar ya en `find`: la frase puede perder
 * enlaces —el roto es justo lo que se quita— y conservar los que tenía, pero no
 * estrenar ninguno.
 *
 * Los destinos se comparan decodificados, porque el editor y kses escriben el
 * mismo href de más de una forma (`&` como `&amp;`), y sin barra final, que no
 * cambia a dónde lleva. **No se iguala mayúsculas y minúsculas**: en casi
 * cualquier servidor `/Guia/` y `/guia/` son dos páginas distintas, así que un
 * destino que no se reproduce igual es un destino nuevo.
 */
function kaku_rewrite_keeps_links( string $find, string $replace ): bool {
    $hrefs = static function ( string $html ): ?array {
        if ( false === preg_match_all( '/<a\b[^>]*?(?<![-\w])href\s*=\s*(["\'])(.*?)\1/is', $html, $matches ) ) {
            return null;
        }

        return array_map( static function ( $href ) {
            return rtrim( html_entity_decode( trim( $href ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ), '/' );
        }, $matches[2] );
    };

    $before = $hrefs( $find );
    $after  = $hrefs( $replace );

    // Un buscador que no puede contestar tampoco es un «no lleva enlaces
    // nuevos»: sin respuesta no se escribe.
    if ( null === $before || null === $after ) {
        return false;
    }

    foreach ( $after as $href ) {
        if ( ! in_array( $href, $before, true ) ) {
            return false;
        }
    }

    return true;
}

/**
 * ¿Este HTML lleva dentro un enlace al destino roto? Se pregunta con el mismo
 * buscador que aplica los arreglos (`kaku_fix_link_apply_to_html` con todas sus
 * variantes de href y sus formas escapadas), para que lo que aquí se da por un
 * enlace al roto sea exactamente lo que allí se sustituye.
 *
 * Devuelve null si el buscador no pudo contestar. Al agotarse el límite de
 * retroceso de PCRE devuelve cero coincidencias, y darlo por «no lleva el
 * enlace» es justo lo que no se puede hacer sobre el texto nuevo.
 *
 * @param  array<int, string>  $variants
 */
function kaku_rewrite_mentions_link( string $html, array $variants ): ?bool {
    $count = 0;

    kaku_fix_link_apply_to_html( $html, $variants, 'unlink', null, $count );

    if ( PREG_NO_ERROR !== preg_last_error() ) {
        return null;
    }

    return $count > 0;
}
