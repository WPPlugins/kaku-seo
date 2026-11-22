<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

add_action( 'rest_api_init', function () {
    register_rest_route( 'kaku/v1', '/apply-anchor', [
        'methods'             => 'POST',
        'callback'            => 'kaku_handle_apply_anchor',
        'permission_callback' => 'kaku_rest_permission',
    ] );
} );

function kaku_handle_apply_anchor( WP_REST_Request $request ) {
    // Ver `fix-link`: `sanitize_text_field` se come los octetos codificados de
    // la URL, y la página con un slug acentuado no resolvía a ningún post.
    $source_url       = esc_url_raw( kaku_string_param( $request, 'source_url' ) );
    $target_url       = esc_url_raw( kaku_string_param( $request, 'target_url' ) );
    $current_anchor   = kaku_string_param( $request, 'current_anchor' );
    $suggested_anchor = kaku_string_param( $request, 'suggested_anchor' );
    $snippet          = kaku_string_param( $request, 'snippet' );
    $replacement      = kaku_string_param( $request, 'replacement' );

    if ( ! $source_url || ! $target_url || ! $suggested_anchor ) {
        return new WP_Error( 'missing_params', 'source_url, target_url and suggested_anchor are required', [ 'status' => 422 ] );
    }

    $post = kaku_link_resolve_source_post( $source_url );

    if ( ! $post ) {
        return new WP_Error( 'not_found', "No post or page found for: {$source_url}", [ 'status' => 404 ] );
    }

    // El snippet se DECODIFICA porque solo sirve para localizar; el replacement
    // NO, porque se escribe: decodificarlo convertiría en markup vivo el texto
    // que el autor escapó a propósito (un `&lt;code&gt;` de un tutorial) y kses se
    // llevaría por delante lo que no admite, perdiendo texto visible. Es el
    // mismo criterio que apply-link.php documenta para su propio replacement.
    $snippet_decoded     = $snippet ? html_entity_decode( $snippet, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : null;
    $replacement_decoded = $replacement ?: null;
    $anchor_decoded      = html_entity_decode( $suggested_anchor, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
    $current_decoded     = $current_anchor ? html_entity_decode( $current_anchor, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : null;

    // Contrato del fragmento reescrito: debe traer el <a> real hacia el mismo
    // destino y ningún marcador `{{}}` sin resolver. Escribirlo sin comprobarlo
    // dejaría llaves literales en el contenido publicado o —peor— borraría el
    // enlace que se venía a mejorar, y ambos casos se reportarían como éxito.
    //
    // Incumplirlo NO aborta: se descarta el fragmento y el apply cae a las
    // estrategias que solo intercambian el TEXTO del enlace existente, sin
    // tocar su href — estrictamente más seguras y suficientes para el caso.
    // El backend ya valida el contrato al generar; esto cubre las filas
    // antiguas y cualquier llamada que no venga de él.
    if ( $replacement_decoded !== null && ! kaku_anchor_replacement_is_valid( $replacement_decoded, $target_url ) ) {
        $replacement_decoded = null;
        $snippet             = null;
        $snippet_decoded     = null;
    }

    // ── Elementor path ────────────────────────────────────────────────────────
    // Layout de Elementor utilizable y Elementor activo: si la meta falta, está
    // corrupta o quedó vacía, o Elementor está desactivado, WordPress renderiza
    // el `post_content` y hay que escribir ahí.
    $elementor_data = kaku_refresh_elementor_layout( $post->ID );

    if ( $elementor_data !== null ) {
        $replaced = false;

        // Cuántas veces aparece el destino en el layout ENTERO: la estrategia
        // del intercambio ciego solo vale con un único enlace, y contarlo
        // campo a campo daría "uno solo" en cada widget de un layout que
        // tiene varios — reescribiendo el que el usuario no revisó.
        $occurrences = 0;
        $counter     = kaku_anchor_link_pattern( $target_url );
        kaku_walk_elementor_html( $elementor_data, function ( &$html ) use ( $counter, &$occurrences ) {
            $occurrences += preg_match_all( $counter, $html );
        } );

        kaku_walk_elementor_html( $elementor_data, function ( &$html ) use (
            $snippet, $snippet_decoded, $replacement_decoded, $anchor_decoded, $current_decoded, $target_url, $occurrences, &$replaced
        ) {
            if ( $replaced ) return;
            $replaced = kaku_anchor_apply_to_html( $html, $snippet, $snippet_decoded, $replacement_decoded, $anchor_decoded, $current_decoded, $target_url, $occurrences );
        } );

        if ( $replaced ) {
            $saved = kaku_link_save_elementor( $post->ID, $elementor_data );
            if ( is_wp_error( $saved ) ) {
                return kaku_write_error( $saved );
            }

            return rest_ensure_response( [ 'success' => true, 'post_id' => $post->ID, 'post_url' => get_permalink( $post->ID ) ] );
        }

        // El enlace no está en el layout de Elementor (o vive en un campo que el
        // recorrido no alcanza, como los repeaters de tabs o accordion). Caer al
        // post_content escribiría una copia que Elementor no renderiza y
        // devolvería éxito: el usuario vería la sugerencia aplicada sin ningún
        // cambio en su página.
        return new WP_Error( 'anchor_not_found', 'Could not locate the link in the Elementor layout.', [ 'status' => 422 ] );
    }

    // ── Standard post_content path (Gutenberg / Classic) ─────────────────────
    // Sin decodificar: el aplicador decodifica solo para localizar (ver apply-link.php).
    $content  = $post->post_content;
    $replaced = kaku_anchor_apply_to_html( $content, $snippet, $snippet_decoded, $replacement_decoded, $anchor_decoded, $current_decoded, $target_url );

    if ( ! $replaced ) {
        return new WP_Error( 'anchor_not_found', 'Could not locate the link in post content.', [ 'status' => 422 ] );
    }

    $result = kaku_update_post_content( $post->ID, $content );

    if ( is_wp_error( $result ) ) {
        return kaku_write_error( $result );
    }

    return rest_ensure_response( [ 'success' => true, 'post_id' => $post->ID, 'post_url' => get_permalink( $post->ID ) ] );
}

/**
 * Patrón que localiza cualquier enlace hacia $target_url. El href admite las
 * formas escapadas del ampersand: el editor de WordPress guarda las URLs con
 * query string como `?a=1&amp;b=2`, mientras el destino llega ya decodificado.
 */
function kaku_anchor_link_pattern( string $target_url ): string {
    // `<a\b` y no `<a`: sin la frontera, `<area href="…">` de un mapa de imagen
    // (o un custom element `<a-card href>`) casa como si fuera un enlace, y el
    // intercambio ciego reconstruye `<a…>ancla</a>` arrasando todo el contenido
    // que hubiera hasta el siguiente `</a>` real.
    return '/<a\b((?:[^>]*?[\s"\'])?' . kaku_anchor_href_attr( $target_url ) . '[^>]*)>.*?<\/a>/is';
}

/**
 * Fragmento `href="…"` del patrón. El lookbehind impide que `\b` case entre el
 * guion y la h de `data-href`: sin él, el arreglo reescribía el atributo de
 * datos de un lightbox y dejaba el href real intacto, reportando éxito.
 */
function kaku_anchor_href_attr( string $target_url ): string {
    return '(?<![-\w])href\s*=\s*["\']' . kaku_anchor_href_fragment( $target_url ) . '["\']';
}

/**
 * Fragmento de patrón que casa el href, tolerando las formas escapadas del
 * ampersand con las que el editor de WordPress guarda las URLs con query
 * string (`?a=1&amp;b=2`) frente al destino, que llega decodificado.
 */
function kaku_anchor_href_fragment( string $target_url ): string {
    return str_replace( '&', '(?:&(?:amp;|#0?38;)?)', preg_quote( $target_url, '/' ) );
}

/**
 * ¿El fragmento reescrito cumple el contrato de entrega? Debe tejer un `<a>`
 * hacia el mismo destino —si no, aplicarlo borraría el enlace— y no conservar
 * ningún marcador `{{}}`, que se escribiría como texto literal.
 */
function kaku_anchor_replacement_is_valid( string $replacement, string $target_url ): bool {
    if ( str_contains( $replacement, '{{' ) ) {
        return false;
    }

    // Un solo `<a>` y ninguna otra etiqueta: el fragmento lo redacta un modelo
    // a partir del contenido del propio sitio, y un enlace o una imagen de más
    // serían markup sin revisar escribiéndose en la página publicada. Se busca
    // el inicio de etiqueta (`<` pegado a letra o barra) y no `<…>`, para no
    // rechazar prosa con comparaciones del tipo «si a < b y b > c».
    if ( preg_match_all( '/<a\b[^>]*>/i', $replacement ) !== 1
        || preg_match_all( '#</a\s*>#i', $replacement ) !== 1 ) {
        return false;
    }

    $rest = preg_replace( '#<a\b[^>]*>|</a\s*>#i', '', $replacement, 2 );

    if ( preg_match( '#<[a-z/]#i', (string) $rest ) ) {
        return false;
    }

    return (bool) preg_match( kaku_anchor_link_pattern( $target_url ), $replacement );
}

/**
 * Applies the 3-strategy anchor replacement on a single HTML string (passed by reference).
 * Returns true if the content was modified.
 *
 * $link_occurrences fija cuántos enlaces hacia el destino existen en el ámbito
 * completo (el layout entero en Elementor); con null se cuentan sobre $html,
 * que es lo correcto cuando $html ya ES el contenido completo.
 */
function kaku_anchor_apply_to_html( string &$html, ?string $snippet, ?string $snippet_decoded, ?string $replacement_decoded, string $anchor_decoded, ?string $current_decoded, string $target_url, ?int $link_occurrences = null ): bool {
    $replaced = false;

    // Strategy 1: snippet + AI-generated replacement (context-aware rewrite).
    // Solo sobre el contenido original: ver la nota de apply-link.php sobre por
    // qué no se re-serializa el contenido completo.
    //
    // La localización usa el mismo matcher tolerante que apply-link: el snippet
    // llega decodificado y el contenido guarda entidades (`&amp;`, `&nbsp;`),
    // así que una comparación literal fallaría en frases perfectamente válidas
    // y el apply caería al intercambio ciego de la estrategia 3.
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

    if ( $match_pos !== false && $replacement_decoded ) {
        $found = substr( $html, $match_pos, $match_len ); // texto real del contenido

        // El fragmento lo redacta el modelo sobre contenido no confiable.
        $rep = wp_kses_post( $replacement_decoded );

        // El matcher es case-insensitive, así que el fragmento localizado puede
        // diferir del que escribió el modelo en la primera letra: sin alinearla,
        // reescribir el anchor minusculiza el arranque de una frase publicada.
        $rep = kaku_link_match_first_char_case( $rep, $found );

        // substr_replace, no preg_replace: la cadena de reemplazo de PCRE
        // interpreta `$1`/`\1`, y un precio como "$1,000" se escribiría ",000".
        $html = substr_replace( $html, $rep, $match_pos, $match_len );

        return true;
    }

    // Strategy 2: el enlace exacto, identificado por su destino y su anchor
    // actual. Strategy 3: cualquier enlace hacia ese destino, pero SOLO si hay
    // uno — con dos o más es imposible saber cuál revisó el usuario, y
    // reescribir el que no era edita contenido que nadie miró y además se
    // reporta como éxito.
    // Misma tolerancia al ampersand escapado que el patrón general: sin ella la
    // estrategia PRECISA (href + anchor actual) nunca casaría en un destino con
    // query string, y el apply caería al intercambio ciego o al 422.
    $href      = kaku_anchor_href_attr( $target_url );
    $any_link  = kaku_anchor_link_pattern( $target_url );
    $fallbacks = [];

    if ( $current_decoded ) {
        $fallbacks[] = '/<a\b((?:[^>]*?[\s"\'])?' . $href . '[^>]*)>' . preg_quote( $current_decoded, '/' ) . '<\/a>/i';
    }

    // Con el ámbito completo ya contado (Elementor) se usa ese número; si no,
    // $html es el contenido entero y contarlo aquí es equivalente.
    $occurrences = $link_occurrences ?? preg_match_all( $any_link, $html );

    if ( $occurrences === 1 ) {
        $fallbacks[] = $any_link;
    }

    foreach ( $fallbacks as $pattern ) {
        $swapped = kaku_anchor_swap_text( $pattern, $html, $anchor_decoded, $replaced );
        if ( $replaced ) {
            $html = $swapped;
            break;
        }
    }

    return $replaced;
}

/**
 * Sustituye el texto del primer enlace que case con $pattern, conservando sus
 * atributos. Va por callback porque el anchor propuesto lo escribe el modelo:
 * como cadena de reemplazo de PCRE, un `$1` suelto volcaría los atributos
 * capturados dentro del texto visible del enlace.
 */
function kaku_anchor_swap_text( string $pattern, string $content, string $anchor, bool &$replaced ): string {
    $result = preg_replace_callback(
        $pattern,
        function ( $m ) use ( $anchor, &$replaced ) {
            if ( $replaced ) {
                return $m[0];
            }
            $replaced = true;

            return '<a' . $m[1] . '>' . esc_html( $anchor ) . '</a>';
        },
        $content,
        1
    );

    // Un fallo de PCRE devuelve null con $replaced ya marcado por el callback:
    // sin deshacerlo, el endpoint reportaba éxito sobre un contenido intacto.
    if ( ! is_string( $result ) ) {
        $replaced = false;

        return $content;
    }

    return $result;
}
