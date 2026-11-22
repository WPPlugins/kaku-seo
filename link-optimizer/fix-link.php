<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

add_action( 'rest_api_init', function () {
    register_rest_route( 'kaku/v1', '/fix-link', [
        'methods'             => 'POST',
        'callback'            => 'kaku_handle_fix_link',
        'permission_callback' => 'kaku_rest_permission',
    ] );
} );

/** Tope de páginas por petición: el backend trocea lotes mayores. */
const KAKU_FIX_LINK_MAX_SOURCES = 50;

/**
 * Arregla un enlace roto en las páginas del sitio que lo contienen. Un mismo
 * destino roto suele repetirse en varias páginas, así que la petición acepta el
 * lote completo (`source_urls`) y responde página a página: una sola llamada
 * HTTP en lugar de una por página, y el resultado parcial queda explícito.
 *
 * `replace` y `unlink` tocan solo el `<a>` y valen para todas las páginas del
 * lote por igual. `rewrite` sustituye el fragmento que lo contiene, y cada
 * página lleva el suyo, así que va por `rewrites` con su propia forma
 * (`rewrite-fragment.php`).
 */
function kaku_handle_fix_link( WP_REST_Request $request ) {
    $target_url      = esc_url_raw( kaku_string_param( $request, 'target_url' ) );
    $action          = kaku_string_param( $request, 'action' );
    $replacement_url = esc_url_raw( kaku_string_param( $request, 'replacement_url' ) );

    if ( ! $target_url ) {
        return new WP_Error( 'missing_params', 'target_url is required', [ 'status' => 422 ] );
    }

    if ( ! in_array( $action, [ 'replace', 'unlink', 'rewrite' ], true ) ) {
        return new WP_Error( 'invalid_action', 'action must be replace, unlink or rewrite', [ 'status' => 422 ] );
    }

    $variants = kaku_fix_link_href_variants( $target_url );

    if ( $action === 'rewrite' ) {
        return kaku_fix_link_rewrite_batch( $request, $variants );
    }

    // `source_url` suelto se acepta como lote de una página.
    $source_urls = $request->get_param( 'source_urls' );
    if ( ! is_array( $source_urls ) ) {
        $single      = $request->get_param( 'source_url' );
        $source_urls = $single ? [ $single ] : [];
    }
    // `esc_url_raw` y no `sanitize_text_field`: esta se come los octetos
    // codificados de una URL (`%c3%ad`), así que la dirección de cualquier
    // página con un slug acentuado llegaba cambiada y no resolvía a ningún post.
    $source_urls = array_values( array_unique( array_filter( array_map( static function ( $url ) {
        return is_string( $url ) ? esc_url_raw( $url ) : '';
    }, $source_urls ) ) ) );

    if ( empty( $source_urls ) ) {
        return new WP_Error( 'missing_params', 'source_urls and target_url are required', [ 'status' => 422 ] );
    }

    if ( count( $source_urls ) > KAKU_FIX_LINK_MAX_SOURCES ) {
        return new WP_Error( 'too_many_sources', 'Too many source_urls in one request', [ 'status' => 422 ] );
    }

    if ( $action === 'replace' && ! $replacement_url ) {
        return new WP_Error( 'missing_params', 'replacement_url is required for replace', [ 'status' => 422 ] );
    }

    $results = [];

    foreach ( $source_urls as $source_url ) {
        $results[] = kaku_fix_link_in_page( $source_url, $variants, $action, $replacement_url );
    }

    return rest_ensure_response( [ 'results' => $results ] );
}

/**
 * Aplica el arreglo dentro de una página concreta. Devuelve el resultado por
 * página sin abortar el lote: que el enlace no aparezca en el contenido de una
 * (vive en un menú o un widget) no impide arreglarlo en las demás.
 *
 * @return array{source_url: string, status: string, post_url?: string}
 */
function kaku_fix_link_in_page( string $source_url, array $variants, string $action, ?string $replacement_url ): array {
    $post = kaku_link_resolve_source_post( $source_url );

    if ( ! $post ) {
        return [ 'source_url' => $source_url, 'status' => 'post_not_found' ];
    }

    // ── Elementor path ────────────────────────────────────────────────────────
    // Layout utilizable y Elementor activo: si la meta falta, está corrupta o
    // quedó vacía, o Elementor está desactivado, WordPress renderiza el
    // `post_content` y hay que escribir ahí.
    $elementor_data = kaku_refresh_elementor_layout( $post->ID );

    if ( $elementor_data !== null ) {
        $total = 0;

        kaku_walk_elementor_html( $elementor_data, function ( &$html ) use ( $variants, $action, $replacement_url, &$total ) {
            $count = 0;
            $html  = kaku_fix_link_apply_to_html( $html, $variants, $action, $replacement_url, $count );
            $total += $count;
        } );

        if ( $total > 0 ) {
            $saved = kaku_link_save_elementor( $post->ID, $elementor_data );
            if ( is_wp_error( $saved ) ) {
                return [ 'source_url' => $source_url, 'status' => kaku_fix_link_failure( $saved ) ];
            }

            return [ 'source_url' => $source_url, 'status' => 'fixed', 'post_url' => get_permalink( $post->ID ) ];
        }

        // La página se renderiza desde el layout de Elementor: escribir en
        // post_content no arreglaría nada visible y marcaría el roto como
        // resuelto. El enlace vive fuera del contenido editable de este post.
        return [ 'source_url' => $source_url, 'status' => 'link_not_found' ];
    }

    // ── Standard post_content path (Gutenberg / Classic) ─────────────────────
    $count   = 0;
    $content = kaku_fix_link_apply_to_html( $post->post_content, $variants, $action, $replacement_url, $count );

    if ( $count === 0 ) {
        return [ 'source_url' => $source_url, 'status' => 'link_not_found' ];
    }

    $result = kaku_update_post_content( $post->ID, $content );

    if ( is_wp_error( $result ) ) {
        return [ 'source_url' => $source_url, 'status' => kaku_fix_link_failure( $result ) ];
    }

    return [ 'source_url' => $source_url, 'status' => 'fixed', 'post_url' => get_permalink( $post->ID ) ];
}

/**
 * El estado de una página cuyo arreglo no se pudo guardar: `unfiltered_markup`
 * si guardarla se llevaría marcado que la página ya tenía, `update_failed` si
 * WordPress no la guardó.
 */
function kaku_fix_link_failure( WP_Error $error ): string {
    // El código con el que sale cualquier otra escritura, que ya distingue los
    // dos casos: así un motivo nuevo no se clasifica distinto aquí.
    return (string) kaku_write_error( $error )->get_error_code();
}

/**
 * Genera las variantes de href con las que un mismo enlace puede aparecer en el
 * contenido: el crawler guarda `target_url` siempre absoluto, pero en el HTML
 * el href puede ser relativo, con/sin barra final o con el otro esquema.
 *
 * @return array<int, string>
 */
function kaku_fix_link_href_variants( string $target_url ): array {
    $decoded  = html_entity_decode( $target_url, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
    $variants = [];

    $add = function ( $url ) use ( &$variants ) {
        $url = trim( (string) $url );
        if ( $url === '' ) {
            return;
        }
        $variants[ $url ] = true;
        if ( substr( $url, -1 ) === '/' ) {
            // La raíz relativa (`/`) no tiene forma sin barra: quitársela deja una
            // variante vacía, que casaría con cualquier `href=""` del contenido.
            $trimmed = rtrim( $url, '/' );
            if ( $trimmed !== '' ) {
                $variants[ $trimmed ] = true;
            }
        } else {
            $variants[ $url . '/' ] = true;
        }
    };

    $add( $decoded );

    // Intercambio http/https.
    if ( str_starts_with( $decoded, 'https://' ) ) {
        $add( 'http://' . substr( $decoded, 8 ) );
    } elseif ( str_starts_with( $decoded, 'http://' ) ) {
        $add( 'https://' . substr( $decoded, 7 ) );
    }

    // Forma protocolo-relativa (//host/path): el crawler la resuelve a URL
    // absoluta, así que el target llega siempre con esquema — pero el href del
    // contenido puede seguir escrito sin él, y sin esta variante ese enlace
    // sería inarreglable (reportado como link_not_found con el enlace a la
    // vista en el contenido).
    if ( preg_match( '~^https?://~i', $decoded ) ) {
        $add( preg_replace( '~^https?:~i', '', $decoded ) );
    }

    // Path relativo: solo si el destino es del propio sitio. Un roto externo
    // como https://otro-dominio.com/contacto/ generaría la variante /contacto/,
    // que casa con los enlaces internos sanos a la página de contacto propia y
    // los reescribiría (o desenlazaría) todos.
    $parts = wp_parse_url( $decoded );
    if ( ! empty( $parts['path'] ) && kaku_link_is_same_site( $parts['host'] ?? '' ) ) {
        $relative = $parts['path'];
        if ( ! empty( $parts['query'] ) ) {
            $relative .= '?' . $parts['query'];
        }
        $add( $relative );
    }

    return array_keys( $variants );
}

/**
 * Aplica la acción (replace/unlink) sobre un string HTML, tocando TODAS las
 * ocurrencias del enlace roto. Devuelve el HTML resultante y fija $count con el
 * número de ocurrencias afectadas.
 *
 * El trabajo ocurre SIEMPRE sobre el contenido original: solo cambian los <a>
 * localizados y el resto se conserva byte a byte. Decodificar el post entero
 * para buscar (y devolver la copia decodificada) reescribiría todas las
 * entidades del contenido — y un texto escapado a propósito, como el
 * `&lt;script&gt;` de un tutorial de código, acabaría convertido en markup
 * vivo. En su lugar, el patrón del href tolera las formas
 * escapadas del ampersand (&amp; / &#038;) con las que el editor de WP escribe
 * las URLs con query string.
 */
function kaku_fix_link_apply_to_html( string $html, array $variants, string $action, ?string $replacement_url, int &$count ): string {
    $count = 0;

    // Una variante vacía es una alternativa que casa con cualquier `href=""`.
    $variants = array_filter( $variants, static function ( $v ) {
        return is_string( $v ) && $v !== '';
    } );

    $alts = implode( '|', array_map( function ( $v ) {
        $quoted = preg_quote( $v, '/' );

        return str_replace( '&', '(?:&(?:amp;|#0?38;)?)', $quoted );
    }, $variants ) );
    if ( $alts === '' ) {
        return $html;
    }

    // `(?<![-\w])href` y no `\bhref`: `\b` casa entre el guion y la h, así que
    // un `data-href` de un lightbox satisfacía el patrón y el arreglo reescribía
    // el atributo de datos dejando el href real intacto — y respondiendo `fixed`.
    $href = '(?<![-\w])href\s*=\s*';

    if ( $action === 'replace' ) {
        // Conserva atributos y texto interno; solo sustituye el valor del href.
        $pattern = '/<a\b([^>]*?)' . $href . '(["\'])(?:' . $alts . ')\2([^>]*)>(.*?)<\/a>/is';
        $result  = preg_replace_callback( $pattern, function ( $m ) use ( $replacement_url ) {
            return '<a' . $m[1] . 'href=' . $m[2] . esc_url( $replacement_url ) . $m[2] . $m[3] . '>' . $m[4] . '</a>';
        }, $html, -1, $count );
    } else { // unlink
        // Quita el <a> conservando el contenido interno (texto/markup).
        $pattern = '/<a\b[^>]*' . $href . '(["\'])(?:' . $alts . ')\1[^>]*>(.*?)<\/a>/is';
        $result  = preg_replace( $pattern, '$2', $html, -1, $count );
    }

    // El veredicto lo decide el RESULTADO, no el contador: al agotarse el
    // backtrack_limit de PCRE la función devuelve null con $count ya positivo, y
    // dar eso por bueno reescribía el post sin cambio alguno respondiendo
    // `fixed` — el backend marcaba el roto como arreglado sin estarlo.
    if ( ! is_string( $result ) ) {
        $count = 0;

        return $html;
    }

    return $count > 0 ? $result : $html;
}
