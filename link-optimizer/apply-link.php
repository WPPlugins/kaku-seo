<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

add_action( 'rest_api_init', function () {
    register_rest_route( 'kaku/v1', '/apply-link', [
        'methods'             => 'POST',
        'callback'            => 'kaku_handle_apply_link',
        'permission_callback' => 'kaku_rest_permission',
    ] );
} );

function kaku_handle_apply_link( WP_REST_Request $request ) {
    // Ver `fix-link`: `sanitize_text_field` se come los octetos codificados de
    // la URL, y la página con un slug acentuado no resolvía a ningún post.
    $source_url       = esc_url_raw( kaku_string_param( $request, 'source_url' ) );
    $target_url       = esc_url_raw( kaku_string_param( $request, 'target_url' ) );
    $snippet          = kaku_string_param( $request, 'snippet' );
    $replacement      = kaku_string_param( $request, 'replacement' ); // HTML with <a> already built
    $suggested_anchor = kaku_string_param( $request, 'suggested_anchor' );

    if ( ! $source_url || ! $target_url ) {
        return new WP_Error( 'missing_params', 'source_url and target_url are required', [ 'status' => 422 ] );
    }

    $post = kaku_link_resolve_source_post( $source_url );

    if ( ! $post ) {
        return new WP_Error( 'not_found', "No post or page found for: {$source_url}", [ 'status' => 404 ] );
    }

    $snippet_decoded = $snippet ? html_entity_decode( $snippet, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : null;

    // ── Elementor path ────────────────────────────────────────────────────────
    // Layout utilizable y Elementor activo: si la meta falta, está corrupta o
    // quedó vacía, o Elementor está desactivado, WordPress renderiza el
    // `post_content` y hay que escribir ahí.
    $elementor_data = kaku_refresh_elementor_layout( $post->ID );

    if ( $elementor_data !== null ) {
        $replaced = false;

        kaku_walk_elementor_html( $elementor_data, function ( &$html ) use (
            $snippet, $snippet_decoded, $replacement, $suggested_anchor, $target_url, &$replaced
        ) {
            if ( $replaced ) return;
            $replaced = kaku_link_apply_to_html( $html, $snippet, $snippet_decoded, $replacement, $suggested_anchor, $target_url );
        } );

        if ( $replaced ) {
            $saved = kaku_link_save_elementor( $post->ID, $elementor_data );
            if ( is_wp_error( $saved ) ) {
                return kaku_write_error( $saved );
            }

            return rest_ensure_response( [ 'success' => true, 'post_id' => $post->ID, 'post_url' => get_permalink( $post->ID ) ] );
        }

        // El contenido de un post de Elementor se renderiza desde su layout, no
        // desde post_content: caer ahí escribiría una copia que la página nunca
        // muestra, y devolver éxito dejaría la sugerencia marcada como aplicada
        // sin que el sitio cambie.
        return new WP_Error( 'keyword_not_found', 'Could not locate the snippet in the Elementor layout.', [ 'status' => 422 ] );
    }

    // ── Standard post_content path (Gutenberg / Classic) ─────────────────────
    // El contenido entra sin decodificar: la decodificación vive dentro del
    // aplicador, que la usa solo para localizar el fragmento. Decodificar aquí
    // además la duplicaba, y un texto doblemente escapado —el `&lt;script&gt;`
    // de un tutorial de código— acababa convertido en markup vivo.
    $content  = $post->post_content;
    $replaced = kaku_link_apply_to_html( $content, $snippet, $snippet_decoded, $replacement, $suggested_anchor, $target_url );

    if ( ! $replaced ) {
        return new WP_Error( 'keyword_not_found', 'Could not find the snippet in post content.', [ 'status' => 422 ] );
    }

    $result = kaku_update_post_content( $post->ID, $content );

    if ( is_wp_error( $result ) ) {
        return kaku_write_error( $result );
    }

    return rest_ensure_response( [ 'success' => true, 'post_id' => $post->ID, 'post_url' => get_permalink( $post->ID ) ] );
}

/**
 * Localiza el fragmento de la sugerencia en una cadena de HTML (por referencia)
 * y empalma en su sitio la frase con el enlace. Devuelve true si la cambió.
 *
 * Todo el trabajo ocurre sobre el contenido original: se sustituye únicamente el
 * fragmento localizado y el resto se conserva byte a byte. Re-serializar el
 * contenido completo tendría dos efectos indeseados y sin vuelta atrás — las
 * entidades que el autor escribió escapadas (ejemplos de código) pasarían a ser
 * markup vivo, y el saneado que eso obligaría a aplicar se llevaría por delante
 * el marcado legítimo del cliente (un `<iframe>` de YouTube no sobrevive a
 * `wp_kses_post`). Si el fragmento no se localiza tal cual, la respuesta es 422.
 */
function kaku_link_apply_to_html( string &$html, ?string $snippet, ?string $snippet_decoded, ?string $replacement, ?string $suggested_anchor, string $target_url ): bool {
    // Matching tolerante (la IA no siempre copia el fragmento byte a byte):
    // ignora mayúsculas, trata apóstrofes/comillas tipográficas y rectas como
    // equivalentes y colapsa cualquier tipo de espacio (nbsp, saltos) entre palabras.
    //
    // La búsqueda va SIEMPRE contra el contenido original: empalmar sobre una
    // copia decodificada obligaría a re-serializar el post entero, y con él las
    // entidades que el autor escribió a propósito. Un fragmento que solo se
    // localiza en la copia decodificada se da por inaplicable (422) — mejor eso
    // que reescribir contenido que la tool no viene a tocar.
    $match_pos = false;
    $match_len = 0;
    foreach ( array_filter( [ $snippet_decoded, $snippet ] ) as $cand ) {
        $pattern = kaku_link_fuzzy_pattern( $cand );
        if ( $pattern !== '' && preg_match( $pattern, $html, $m, PREG_OFFSET_CAPTURE ) ) {
            $match_pos = $m[0][1];
            $match_len = strlen( $m[0][0] );
            break;
        }
    }

    if ( $match_pos !== false ) {
        $snippet_to_find = substr( $html, $match_pos, $match_len ); // texto real del contenido
        $rep = $replacement;
        if ( $rep ) {
            // Alinea la 1ª letra del replacement con la del texto real: si la IA
            // capitalizó un fragmento que no abre frase, no dejamos mayúscula suelta.
            $rep = kaku_link_match_first_char_case( $rep, $snippet_to_find );
        } else {
            $anchor   = $suggested_anchor ? html_entity_decode( $suggested_anchor, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : null;
            $link_tag = '<a href="' . esc_url( $target_url ) . '">';
            if ( $anchor && stripos( $snippet_to_find, $anchor ) !== false ) {
                // Por callback: el `<a>` lleva la URL de destino, y como cadena de
                // reemplazo de PCRE un `$10` de esa URL (`/oferta-$10/`) se leería
                // como una referencia a un grupo y desaparecería del href.
                $rep = preg_replace_callback(
                    '/' . preg_quote( $anchor, '/' ) . '/i',
                    static function ( $m ) use ( $link_tag ) {
                        return $link_tag . $m[0] . '</a>';
                    },
                    $snippet_to_find,
                    1
                );
            } else {
                $display = $anchor ?: wp_parse_url( $target_url, PHP_URL_HOST );
                $rep     = rtrim( $snippet_to_find, '.' ) . ', ' . $link_tag . esc_html( $display ) . '</a>.';
            }
        }

        // El fragmento lo redacta el modelo a partir de contenido no confiable
        // (el HTML del propio sitio), así que se filtra antes de empalmarlo. El
        // resto del contenido no pasa por ningún filtro porque no se toca.
        $rep = wp_kses_post( $rep );

        // substr_replace: empalme literal en su posición, sin que PCRE
        // interprete $/\ del replacement.
        $html = substr_replace( $html, $rep, $match_pos, $match_len );

        return true;
    }

    return false;
}

/**
 * Guarda el layout de Elementor que ha cambiado una tool de enlazado y la
 * entrada como lo haría Elementor: la copia en texto de `post_content` al día,
 * la fecha de modificación y el aviso `save_post`, del que cuelgan las cachés de
 * página del sitio. Sin ese aviso, una caché seguiría sirviendo la página sin el
 * enlace aplicado o con el roto que se acaba de arreglar.
 *
 * @return true|WP_Error
 */
function kaku_link_save_elementor( int $post_id, array $layout ) {
    $saved = kaku_save_elementor( $post_id, $layout );
    if ( is_wp_error( $saved ) ) {
        return $saved;
    }

    kaku_refresh_elementor_sync_plain_text( $post_id );

    return true;
}

/**
 * Ajusta la 1ª letra de $replacement para que coincida en mayúscula/minúscula con
 * la de $actual (el texto real localizado en el contenido), siempre que sea la
 * misma letra base ASCII. Evita capitalizaciones a media frase cuando la IA
 * capitaliza el snippet.
 */
function kaku_link_match_first_char_case( string $replacement, string $actual ): string {
    if ( $replacement === '' || $actual === '' ) {
        return $replacement;
    }

    $r = $replacement[0];
    $a = $actual[0];

    if ( ! ctype_alpha( $r ) || ! ctype_alpha( $a ) || strtolower( $r ) !== strtolower( $a ) || $r === $a ) {
        return $replacement;
    }

    return ( ctype_upper( $a ) ? strtoupper( $r ) : strtolower( $r ) ) . substr( $replacement, 1 );
}
