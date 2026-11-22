<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * POST /kaku/v1/disconnect — Kaku lo llama cuando se borra el sitio en Kaku. El
 * plugin olvida sus credenciales y su página «Kaku» vuelve a ofrecer conectar;
 * el plugin sigue activo, porque activarlo o desactivarlo es cosa de quien
 * administra el WordPress.
 */
add_action( 'rest_api_init', function () {
    register_rest_route( 'kaku/v1', '/disconnect', [
        'methods'             => 'POST',
        'callback'            => 'kaku_handle_remote_disconnect',
        'permission_callback' => 'kaku_rest_permission',
    ] );
} );

function kaku_handle_remote_disconnect( WP_REST_Request $request ) {
    kaku_forget_connection();

    return rest_ensure_response( [ 'status' => 'disconnected' ] );
}

/**
 * Resuelve el autor de un post creado desde Kaku.
 * Prioridad: author_id solicitado (si el usuario existe y puede editar posts) →
 * primer administrador del site → 1 como último recurso. Evita atribuir posts a
 * un ID fijo que puede no existir o pertenecer a quien no escribe (agencias).
 */
function kaku_resolve_post_author( int $requested_id = 0 ): int {
    if ( $requested_id > 0 ) {
        $user = get_user_by( 'id', $requested_id );
        if ( $user && $user->has_cap( 'edit_posts' ) ) {
            return $requested_id;
        }
    }

    $admins = get_users( [
        'role'    => 'administrator',
        'orderby' => 'ID',
        'order'   => 'ASC',
        'number'  => 1,
        'fields'  => 'ID',
    ] );

    return ! empty( $admins ) ? (int) $admins[0] : 1;
}

/**
 * Vincula al post las imágenes de su contenido: la primera pasa a ser la
 * featured image (si el post no tiene una) y los attachments sin padre quedan
 * adjuntos al post, para que la media library los muestre asociados y no como
 * huérfanos. El contenido llega con las URLs ya locales (el sideload ocurre
 * antes de la conversión), por lo que attachment_url_to_postid las resuelve.
 */
function kaku_attach_content_images( int $post_id, string $content ): void {
    if ( ! preg_match_all( '/^\s*!\[[^\]]*\]\(\s*(?:media-(?:left|right)\|\|)?(https?:\/\/[^)\s]+)\s*\)\s*$/m', $content, $matches ) ) {
        return;
    }
    kaku_attach_content_images_list( $post_id, $matches[1] );
}

/**
 * Fija la portada del post desde el payload del backend: sube la imagen (o
 * reutiliza el attachment ya subido para esa source_url, para que los updates
 * no dupliquen media) y la marca como featured image. La portada explícita
 * tiene prioridad sobre la promoción de la primera imagen del contenido.
 *
 * @param array $featured { source_url, filename, data (base64), mime, alt }
 */
function kaku_set_featured_image_from_payload( int $post_id, array $featured ): void {
    $source_url = isset( $featured['source_url'] ) && is_string( $featured['source_url'] ) ? esc_url_raw( $featured['source_url'] ) : '';
    $b64        = isset( $featured['data'] ) && is_string( $featured['data'] ) ? $featured['data'] : '';

    $attachment_id = $source_url ? kaku_find_attachment_by_source_url( $source_url ) : 0;

    if ( ! $attachment_id ) {
        if ( ! $b64 ) {
            return;
        }

        $filename      = isset( $featured['filename'] ) && is_string( $featured['filename'] ) ? $featured['filename'] : 'cover';
        $attachment_id = kaku_sideload_base64_image( $b64, $filename, $post_id );
        if ( is_wp_error( $attachment_id ) ) {
            kaku_debug_log( 'the cover of post ' . $post_id . ' could not be added: ' . $attachment_id->get_error_message() );
            return;
        }

        if ( $source_url ) {
            update_post_meta( $attachment_id, '_kaku_source_url', $source_url );
        }
    }

    // La portada la genera la IA de Kaku. Se marca también al reutilizarla: el
    // adjunto pudo subirse antes de que el plugin marcara las imágenes.
    kaku_mark_ai_content( (int) $attachment_id, KAKU_AI_GENERATED );
    kaku_set_image_alt( (int) $attachment_id, $featured['alt'] ?? null );

    set_post_thumbnail( $post_id, $attachment_id );
}

/** Hasta dónde se guarda el texto alternativo que llega con una imagen. */
define( 'KAKU_IMAGE_ALT_MAX', 300 );

/**
 * Escribe el texto alternativo que Kaku manda con una imagen en su adjunto de la
 * biblioteca de medios, que es de donde lo toman el theme (la imagen destacada) y
 * cualquier sitio que vuelva a insertar la imagen. Solo si el adjunto no tiene uno:
 * al reutilizar un adjunto, el alt que le pusieron en el sitio se queda.
 *
 * @param mixed $alt Lo que llegó en la petición: solo cuenta si es texto.
 */
function kaku_set_image_alt( int $attachment_id, $alt ): void {
    if ( ! is_string( $alt ) ) {
        return;
    }

    $alt = trim( wp_strip_all_tags( $alt, true ) );
    if ( '' === $alt || '' !== (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) ) {
        return;
    }

    update_post_meta( $attachment_id, '_wp_attachment_image_alt', mb_substr( $alt, 0, KAKU_IMAGE_ALT_MAX ) );
}

/**
 * Sube a la biblioteca de medios una imagen que llega dentro de la petición de
 * Kaku, codificada en base64. Solo admite imágenes de verdad: el tipo se lee del
 * propio fichero, no del que diga la petición, y la extensión sale de ese tipo.
 *
 * @return int|WP_Error Id del adjunto.
 */
function kaku_sideload_base64_image( string $b64, string $filename, int $parent_id ) {
    // Son los bytes de una imagen, no código: la imagen viaja dentro de la
    // petición para que el plugin no tenga que descargarla de ninguna parte.
    // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
    $bytes = base64_decode( $b64, true );
    if ( false === $bytes || '' === $bytes ) {
        return new WP_Error( 'invalid_image', 'The image data is not valid base64.' );
    }

    // Una petición REST no carga las includes de administración: `wp_tempnam`
    // vive en file.php, `media_handle_sideload` en media.php, y este último llama
    // a `wp_generate_attachment_metadata`, de image.php.
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/media.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';

    $tmp = wp_tempnam( 'kaku-image' );
    if ( ! $tmp || ! kaku_direct_filesystem()->put_contents( $tmp, $bytes ) ) {
        if ( $tmp && file_exists( $tmp ) ) {
            wp_delete_file( $tmp );
        }
        return new WP_Error( 'image_write_failed', 'The image could not be saved to a temporary file.' );
    }

    $extensions = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
        'image/gif'  => 'gif',
        'image/avif' => 'avif',
    ];
    $mime = wp_get_image_mime( $tmp );

    if ( ! $mime || ! isset( $extensions[ $mime ] ) ) {
        wp_delete_file( $tmp );
        return new WP_Error( 'invalid_image', 'The file is not a supported image.' );
    }

    $name = sanitize_file_name( (string) pathinfo( $filename, PATHINFO_FILENAME ) );
    $file = [
        'name'     => ( '' !== $name ? $name : 'kaku-image' ) . '.' . $extensions[ $mime ],
        'tmp_name' => $tmp,
        'type'     => $mime,
    ];

    $attachment_id = media_handle_sideload( $file, $parent_id );

    // Si la subida sale bien, WordPress ya se ha llevado el temporal.
    if ( file_exists( $tmp ) ) {
        wp_delete_file( $tmp );
    }

    return $attachment_id;
}

/**
 * Cuerpo de kaku_attach_content_images sobre una lista de URLs ya extraída.
 */
function kaku_attach_content_images_list( int $post_id, array $urls ): void {
    $thumbnail_set = (bool) get_post_thumbnail_id( $post_id );

    foreach ( $urls as $url ) {
        $attachment_id = attachment_url_to_postid( $url );
        if ( ! $attachment_id ) {
            continue;
        }

        if ( ! $thumbnail_set ) {
            set_post_thumbnail( $post_id, $attachment_id );
            $thumbnail_set = true;
        }

        $attachment = get_post( $attachment_id );
        if ( $attachment && (int) $attachment->post_parent === 0 ) {
            wp_update_post( [
                'ID'          => $attachment_id,
                'post_parent' => $post_id,
            ] );
        }
    }
}

/**
 * Returns true when the post was built (and saved) with Elementor.
 */
function kaku_is_elementor_post( int $post_id ): bool {
    return get_post_meta( $post_id, '_elementor_edit_mode', true ) === 'builder';
}

/**
 * Recursively walks Elementor node tree, calling $callback( &$html ) for every
 * text-bearing settings field (editor, description, text, html).
 *
 * `html` es el campo del widget HTML: su texto llega a la página pintada, que es
 * de donde Kaku saca las frases de sus sugerencias, así que sin recorrerlo un
 * enlace propuesto sobre él no se podría aplicar, ni arreglarse un roto dentro.
 */
function kaku_walk_elementor_html( array &$nodes, callable $callback ): void {
    foreach ( $nodes as &$node ) {
        foreach ( [ 'editor', 'description', 'text', 'html' ] as $field ) {
            if ( isset( $node['settings'][ $field ] ) && is_string( $node['settings'][ $field ] ) && $node['settings'][ $field ] !== '' ) {
                $callback( $node['settings'][ $field ] );
            }
        }
        if ( ! empty( $node['elements'] ) ) {
            kaku_walk_elementor_html( $node['elements'], $callback );
        }
    }
}

/**
 * Construye un patrón PCRE que localiza el snippet de forma tolerante: ignora
 * mayúsculas/minúsculas, trata apóstrofes/comillas tipográficas y rectas como
 * equivalentes, y colapsa cualquier tipo de espacio (incl. nbsp y saltos) entre
 * palabras. Devuelve '' si el snippet queda vacío.
 *
 * El patrón se aplica sobre el contenido **sin decodificar**, así que cada
 * carácter que WordPress guarda como entidad admite las dos formas: el editor de
 * bloques escribe todo `&` como `&amp;` y los espacios duros como `&nbsp;`, de
 * modo que un fragmento perfectamente válido no se localizaría de otra manera.
 */
function kaku_link_fuzzy_pattern( string $snippet ): string {
    $snippet = trim( $snippet );
    if ( $snippet === '' ) {
        return '';
    }

    $apos_class = "(?:['" . "\u{2019}\u{2018}" . ']|&#0*39;|&apos;|&lsquo;|&rsquo;|&#0*8216;|&#0*8217;)';
    $quot_class = '(?:["' . "\u{201C}\u{201D}" . ']|&quot;|&#0*34;|&ldquo;|&rdquo;|&#0*8220;|&#0*8221;)';
    $amp_class  = '(?:&amp;|&#0*38;|&)';

    $tokens = preg_split( '/[\s\x{00A0}]+/u', $snippet );
    $parts  = [];
    foreach ( $tokens as $tok ) {
        if ( $tok === '' ) {
            continue;
        }
        $q = preg_quote( $tok, '/' );
        // El ampersand primero: las demás alternativas contienen `&` y una
        // sustitución posterior lo rompería dentro de ellas.
        $q = str_replace( '&', $amp_class, $q );
        $q = strtr( $q, [
            "'"        => $apos_class,
            "\u{2019}" => $apos_class,
            "\u{2018}" => $apos_class,
            '"'        => $quot_class,
            "\u{201C}" => $quot_class,
            "\u{201D}" => $quot_class,
        ] );
        $parts[] = $q;
    }

    if ( $parts === [] ) {
        return '';
    }

    // Palabras separadas por cualquier espacio: real (incluido nbsp y saltos) o
    // escrito como entidad, que es como lo guarda el editor de bloques.
    return '/' . implode( '(?:[\s\x{00A0}]|&nbsp;|&#0*160;)+', $parts ) . '/iu';
}

/**
 * Guarda el contenido de un post. Las peticiones de Kaku no llevan usuario, así
 * que WordPress filtra lo que se guarda (kses) como con cualquier usuario sin el
 * permiso `unfiltered_html`. Si ese filtro fuera a quitar algo que el contenido
 * lleva —un `<iframe>`, un `<script>`, un estilo que no admite—, no se guarda
 * nada: Kaku no puede conservarlo y tampoco lo va a borrar.
 *
 * @return int|WP_Error
 */
function kaku_update_post_content( int $post_id, string $content ) {
    $post = get_post( $post_id );

    if ( ( $post && ! kaku_post_fields_survive_filter( $post ) ) || ! kaku_content_survives_filter( $content ) ) {
        return kaku_unfiltered_markup_error();
    }

    // wp_slash explícito: wp_update_post solo slashea los campos que lee de la
    // base de datos, y desliza (`wp_unslash`) el array entero antes del UPDATE —
    // sin esto, cada escritura se come un nivel de barras del post (rutas de
    // Windows, regex, LaTeX) de forma irreversible.
    return wp_update_post( [ 'ID' => $post_id, 'post_content' => wp_slash( $content ) ], true );
}

/**
 * Resuelve la URL de origen a un post escribible del PROPIO sitio.
 *
 * El respaldo por slug existe porque `url_to_postid()` falla con estructuras de
 * permalink poco comunes, pero `get_page_by_path()` no mira el host ni el
 * idioma: sin comprobar antes que la URL es de este sitio, un `source_url` de
 * otro dominio con el mismo último segmento resolvía a un post local y se
 * escribía en él. Solo se recurre al slug para URLs propias.
 */
function kaku_link_resolve_source_post( string $source_url ): ?WP_Post {
    $post_id = url_to_postid( $source_url );
    $post    = $post_id ? get_post( $post_id ) : null;

    if ( ! $post ) {
        $host = (string) ( wp_parse_url( $source_url, PHP_URL_HOST ) ?: '' );

        if ( kaku_link_is_same_site( $host ) ) {
            $slug = basename( rtrim( (string) ( wp_parse_url( $source_url, PHP_URL_PATH ) ?? '' ), '/' ) );
            if ( $slug ) {
                $post = get_page_by_path( $slug, OBJECT, 'post' )
                     ?? get_page_by_path( $slug, OBJECT, 'page' );
            }
        }
    }

    return ( $post && kaku_link_post_is_writable( $post ) ) ? $post : null;
}

/**
 * ¿El host pertenece al propio sitio? Compara sin `www.`, que WordPress sirve
 * indistintamente. Un host vacío significa que la URL ya era relativa.
 */
function kaku_link_is_same_site( string $host ): bool {
    $normalize = static function ( string $h ): string {
        return preg_replace( '/^www\./i', '', strtolower( $h ) );
    };

    if ( $host === '' ) {
        return true;
    }

    return $normalize( $host ) === $normalize( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
}

/**
 * ¿Puede la tool de enlazado escribir en este post? `url_to_postid()` resuelve
 * también `?attachment_id=`, y `get_page_by_path()` devuelve entradas en
 * cualquier estado, así que sin este filtro un enlace acabaría aplicado sobre la
 * descripción de un adjunto o sobre contenido en papelera. Solo se opera sobre
 * el contenido editorial del sitio.
 */
function kaku_link_post_is_writable( WP_Post $post ): bool {
    return in_array( $post->post_type, [ 'post', 'page' ], true )
        && in_array( $post->post_status, [ 'publish', 'draft', 'future', 'private' ], true );
}

/**
 * Guarda el layout de Elementor y borra lo que Elementor tenía calculado de la
 * versión anterior. Elementor sanea esta meta al guardarla según quién guarda:
 * sin usuario con `unfiltered_html`, como en las peticiones de Kaku, pasa cada
 * texto del layout por kses. Si ese saneado fuera a quitar algo, no se guarda
 * nada (ver kaku_update_post_content).
 *
 * @return true|WP_Error
 */
function kaku_save_elementor( int $post_id, array $data ) {
    $json = wp_json_encode( $data );
    if ( ! is_string( $json ) ) {
        return new WP_Error( 'update_failed', 'The Elementor layout could not be encoded.', [ 'status' => 500 ] );
    }

    // Tras el layout se guarda la entrada, para dejar al día su copia en texto
    // (ver kaku_refresh_elementor_sync_plain_text), y eso vuelve a filtrar su
    // título y su extracto.
    $post = get_post( $post_id );
    if ( $post && ! kaku_post_fields_survive_filter( $post ) ) {
        return kaku_unfiltered_markup_error();
    }

    $sanitized = sanitize_meta( '_elementor_data', $json, 'post', (string) get_post_type( $post_id ) );

    if ( $sanitized !== $json ) {
        $after = is_string( $sanitized ) ? json_decode( $sanitized, true ) : null;

        if ( ! is_array( $after ) || ! kaku_elementor_survives_filter( $data, $after ) ) {
            return kaku_unfiltered_markup_error();
        }
    }

    update_post_meta( $post_id, '_elementor_data', wp_slash( $json ) );
    kaku_clear_elementor_caches( $post_id );

    return true;
}

/**
 * ¿El layout saneado conserva todo lo del original? Recorre los dos a la par y
 * compara cada texto con kaku_markup_survives. Un texto de CSS se exige igual:
 * kses escribe sus `>` como `&gt;`, que en una hoja de estilos ya no seleccionan
 * nada aunque al leerlo como HTML sean lo mismo.
 *
 * @param mixed $before
 * @param mixed $after
 */
function kaku_elementor_survives_filter( $before, $after, string $key = '' ): bool {
    if ( is_array( $before ) ) {
        if ( ! is_array( $after ) || array_keys( $before ) !== array_keys( $after ) ) {
            return false;
        }

        foreach ( $before as $child_key => $child ) {
            if ( ! kaku_elementor_survives_filter( $child, $after[ $child_key ], (string) $child_key ) ) {
                return false;
            }
        }

        return true;
    }

    if ( $before === $after ) {
        return true;
    }

    if ( ! is_string( $before ) || ! is_string( $after ) || false !== stripos( $key, 'css' ) ) {
        return false;
    }

    return kaku_markup_survives( $before, $after );
}

/** Código con el que el plugin rechaza un cambio que no se puede guardar sin perder marcado. */
const KAKU_UNFILTERED_MARKUP = 'unfiltered_markup';

function kaku_unfiltered_markup_error(): WP_Error {
    return new WP_Error(
        KAKU_UNFILTERED_MARKUP,
        'This post contains HTML that WordPress only lets administrators save, such as an embed or a script. Kaku leaves it unchanged so that nothing is lost.',
        [ 'status' => 422 ]
    );
}

/**
 * El error de una escritura, tal y como lo devuelve la ruta: el rechazo por
 * marcado sale con su código; cualquier otro fallo de WordPress, como
 * `update_failed`.
 */
function kaku_write_error( WP_Error $error ): WP_Error {
    if ( KAKU_UNFILTERED_MARKUP === $error->get_error_code() ) {
        return $error;
    }

    return new WP_Error( 'update_failed', $error->get_error_message(), [ 'status' => 500 ] );
}

/**
 * ¿Guardar la entrada deja como están los campos que viajan con ella? WordPress
 * filtra todos los campos de una entrada cada vez que la guarda, no solo el que
 * cambia: el título con las etiquetas de un texto corto, el extracto como el
 * contenido, y también `post_content_filtered`, donde plugins como el Markdown
 * de Jetpack guardan la fuente de la entrada.
 */
function kaku_post_fields_survive_filter( WP_Post $post ): bool {
    if ( false !== has_filter( 'title_save_pre', 'wp_filter_kses' )
         && ! kaku_markup_survives( $post->post_title, wp_kses( $post->post_title, 'title_save_pre' ) ) ) {
        return false;
    }

    if ( false !== has_filter( 'excerpt_save_pre', 'wp_filter_post_kses' )
         && ! kaku_markup_survives( $post->post_excerpt, wp_kses_post( $post->post_excerpt ) ) ) {
        return false;
    }

    return false === has_filter( 'content_filtered_save_pre', 'wp_filter_post_kses' )
        || $post->post_content_filtered === ''
        || kaku_markup_survives( $post->post_content_filtered, wp_kses_post( $post->post_content_filtered ) );
}

/**
 * ¿Guardar este contenido lo deja como llega? Solo hay que mirarlo cuando
 * WordPress va a filtrarlo, que es cuando quien guarda no puede escribir HTML
 * sin filtrar.
 */
function kaku_content_survives_filter( string $content ): bool {
    if ( false === has_filter( 'content_save_pre', 'wp_filter_post_kses' ) ) {
        return true;
    }

    return kaku_markup_survives( $content, wp_kses_post( $content ) );
}

/**
 * ¿El HTML filtrado conserva todo lo del original? Se compara lo que lee un
 * navegador —etiquetas, atributos y texto, ya decodificados— y no los bytes,
 * porque kses reescribe sin quitar nada: las comillas de los atributos, un `&`
 * suelto como `&amp;`, los separadores de un atributo `style`. Lo que sí quita
 * —una etiqueta, un atributo, una regla de estilo, el texto de un comentario—
 * hace que no coincidan.
 */
function kaku_markup_survives( string $original, string $filtered ): bool {
    if ( $original === $filtered ) {
        return true;
    }

    $before = kaku_markup_signature( $original );

    return null !== $before && $before === kaku_markup_signature( $filtered );
}

/**
 * Lo que un navegador lee de un fragmento de HTML, ficha a ficha, o null si el
 * fragmento acaba a medias: lo que sigue a una etiqueta sin cerrar no se lee, y
 * dos textos que solo se diferencian ahí darían la misma firma. Sin firma, solo
 * valen idénticos.
 *
 * @return array<int, array<int, mixed>>|null
 */
function kaku_markup_signature( string $html ): ?array {
    $processor = new WP_HTML_Tag_Processor( $html );
    $tokens    = [];
    $text      = null;

    while ( $processor->next_token() ) {
        $type = $processor->get_token_type();

        // El texto seguido se une: kses no mueve sus cortes, pero las entidades
        // que reescribe pueden partirlo en fichas distintas.
        if ( '#text' === $type ) {
            $text = ( $text ?? '' ) . $processor->get_modifiable_text();
            continue;
        }

        if ( null !== $text ) {
            $tokens[] = [ '#text', $text ];
            $text     = null;
        }

        if ( '#tag' !== $type ) {
            $tokens[] = [ $type, $processor->get_modifiable_text() ];
            continue;
        }

        if ( $processor->is_tag_closer() ) {
            $tokens[] = [ '/' . $processor->get_tag() ];
            continue;
        }

        $attributes = [];
        foreach ( (array) $processor->get_attribute_names_with_prefix( '' ) as $name ) {
            $value               = $processor->get_attribute( $name );
            $attributes[ $name ] = ( 'style' === $name && is_string( $value ) ) ? kaku_style_signature( $value ) : $value;
        }
        ksort( $attributes );

        $tokens[] = [ $processor->get_tag(), $attributes, $processor->get_modifiable_text() ];
    }

    if ( null !== $text ) {
        $tokens[] = [ '#text', $text ];
    }

    if ( $processor->paused_at_incomplete_token() ) {
        return null;
    }

    return $tokens;
}

/**
 * Las reglas de un atributo `style`, escritas como las deja kses: sin saltos de
 * línea ni tabuladores y separadas por un `;` sin espacios.
 */
function kaku_style_signature( string $css ): string {
    $css          = str_replace( [ "\n", "\r", "\t" ], '', $css );
    $declarations = array_filter( array_map( 'trim', explode( ';', $css ) ), 'strlen' );

    return implode( ';', $declarations );
}

/**
 * Borra lo que Elementor guarda ya calculado a partir de `_elementor_data`: el
 * CSS del post y el HTML pintado de sus widgets. Elementor sirve ese HTML en
 * vez de volver a pintar el widget, así que con la caché viva un cambio escrito
 * en el JSON queda guardado pero no se ve en la página — un enlace aplicado
 * que nadie encuentra. Ambas se regeneran solas en la siguiente visita.
 */
function kaku_clear_elementor_caches( int $post_id ): void {
    delete_post_meta( $post_id, '_elementor_css' );
    delete_post_meta( $post_id, '_elementor_element_cache' );
}

/**
 * Detecta los page builders activos en el site.
 * Devuelve un array con los builders encontrados.
 */
function kaku_detect_page_builders() {
    $builders = [];

    if ( defined( 'ELEMENTOR_VERSION' ) ) {
        $builders[] = 'elementor';
    }

    if ( defined( 'WPB_VC_VERSION' ) ) {
        $builders[] = 'wpbakery';
    }

    if ( defined( 'ET_BUILDER_VERSION' ) || defined( 'ET_CORE_VERSION' ) ) {
        $builders[] = 'divi';
    }

    // Gutenberg está siempre presente desde WP 5.0
    if ( function_exists( 'register_block_type' ) ) {
        $builders[] = 'gutenberg';
    }

    return $builders;
}

/**
 * Argumentos de consulta que anulan el filtro de idioma de los multilingües,
 * para recorrer el contenido de todos los idiomas a la vez. Cada plugin acota
 * la consulta a su manera —WPML con sus filtros de SQL, Polylang con su query
 * var `lang`—, y esto los neutraliza a los dos: es el único sitio del plugin
 * que sabe cómo, así que un cambio en cualquiera de ellos se arregla aquí.
 */
function kaku_all_languages_query_args( array $args ): array {
    // WPML acota el idioma con sus filtros de SQL sobre la consulta, y no tiene un
    // argumento que los desactive: sin esto, cada idioma salvo el principal
    // quedaría fuera de lo que Kaku lee. Solo se aplica a las consultas de Kaku.
    // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters
    $args['suppress_filters'] = true;
    $args['lang']             = '';

    return $args;
}

/**
 * ¿La petición REST la hace Kaku? La credencial es la `api_key` de la cuenta
 * que conectó el sitio, en la cabecera `Authorization`.
 */
function kaku_is_kaku_request( WP_REST_Request $request ): bool {
    $api_key = (string) get_option( 'kaku_api_key' );

    return $api_key !== ''
        && hash_equals( 'Bearer ' . $api_key, (string) $request->get_header( 'Authorization' ) );
}

/**
 * Permiso de las rutas `kaku/v1` que solo atienden a Kaku. El rechazo es el 401
 * `unauthorized` con el que Kaku distingue su propia credencial rechazada de un
 * plugin de seguridad que bloquea la petición, así que no puede ser el
 * `rest_forbidden` que WordPress devuelve ante un `false`.
 *
 * @return true|WP_Error
 */
function kaku_rest_permission( WP_REST_Request $request ) {
    return kaku_is_kaku_request( $request )
        ? true
        : new WP_Error( 'unauthorized', 'Unauthorized', [ 'status' => 401 ] );
}

/**
 * Un parámetro de la petición que tiene que ser texto. Cualquier otro tipo cuenta
 * como vacío: lo que sigue lo trata como texto, y una lista lo rompería.
 */
function kaku_string_param( WP_REST_Request $request, string $key ): string {
    $value = $request->get_param( $key );

    return is_string( $value ) ? $value : '';
}

/**
 * El sistema de ficheros de WordPress en su modo directo, para trabajar con los
 * ficheros de la biblioteca de medios. WordPress los escribe así al subirlos, con
 * PHP y sin pasar por el método de acceso configurado en el sitio (FTP, SSH), que
 * pediría credenciales que una petición de Kaku no tiene.
 */
function kaku_direct_filesystem(): WP_Filesystem_Direct {
    require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
    require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';

    // Los permisos con los que escribe la clase: son constantes del núcleo, que
    // WP_Filesystem() define al arrancarla y que aquí se calculan igual.
    if ( ! defined( 'FS_CHMOD_DIR' ) ) {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
        define( 'FS_CHMOD_DIR', ( fileperms( ABSPATH ) & 0777 | 0755 ) );
    }
    if ( ! defined( 'FS_CHMOD_FILE' ) ) {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
        define( 'FS_CHMOD_FILE', ( fileperms( ABSPATH . 'index.php' ) & 0777 | 0644 ) );
    }

    return new WP_Filesystem_Direct( null );
}

/**
 * Deja constancia de un fallo en el registro de depuración del sitio, solo si su
 * administrador lo tiene activado (WP_DEBUG_LOG): es donde se mira cuando algo de
 * Kaku no funciona en ese WordPress, y fuera de ese caso no escribe nada.
 */
function kaku_debug_log( string $message ): void {
    if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG || ! defined( 'WP_DEBUG_LOG' ) || ! WP_DEBUG_LOG ) {
        return;
    }

    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
    error_log( 'Kaku: ' . $message );
}

/**
 * Detecta los plugins multilingüe activos en el site.
 */
function kaku_detect_multilingual() {
    $plugins = [];

    if ( defined( 'POLYLANG_VERSION' ) ) {
        $plugins[] = 'polylang';
    }

    if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
        $plugins[] = 'wpml';
    }

    if ( defined( 'TRP_PLUGIN_VERSION' ) ) {
        $plugins[] = 'translatepress';
    }

    return $plugins;
}

/**
 * Detecta los idiomas activos del site según el plugin multilingüe.
 * Devuelve ['default' => 'es', 'active' => ['es','en','fr']] o null si no hay plugin.
 */
function kaku_detect_languages() {
    // Polylang
    if ( defined( 'POLYLANG_VERSION' ) && function_exists( 'pll_languages_list' ) ) {
        $active  = pll_languages_list( [ 'fields' => 'slug' ] );
        $default = function_exists( 'pll_default_language' ) ? pll_default_language() : null;

        if ( ! empty( $active ) ) {
            return [
                'default' => $default ?: $active[0],
                'active'  => array_values( $active ),
            ];
        }
    }

    // WPML
    if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
        $active_langs  = apply_filters( 'wpml_active_languages', null, [] );
        $default_lang  = apply_filters( 'wpml_default_language', null );

        if ( is_array( $active_langs ) && ! empty( $active_langs ) ) {
            $codes = array_values( array_keys( $active_langs ) );
            return [
                'default' => $default_lang ?: $codes[0],
                'active'  => $codes,
            ];
        }
    }

    // TranslatePress
    if ( defined( 'TRP_PLUGIN_VERSION' ) ) {
        $settings = get_option( 'trp_settings' );

        if ( is_array( $settings ) && ! empty( $settings['translation-languages'] ) ) {
            return [
                'default' => $settings['default-language'] ?? $settings['translation-languages'][0],
                'active'  => array_values( $settings['translation-languages'] ),
            ];
        }
    }

    // Fallback: usar el idioma configurado en WordPress (Settings → General).
    $wp_locale  = get_locale() ?: 'en_US';
    $normalized = strtolower( str_replace( '_', '-', $wp_locale ) );

    return [
        'default' => $normalized,
        'active'  => [ $normalized ],
    ];
}

/**
 * Indica si el sitio tiene la opción de traducir media (attachments) habilitada
 * a nivel global del plugin de idiomas. Esto es prerequisito para aplicar un
 * alt distinto por idioma: sin Translate Media, todos los idiomas comparten el
 * mismo attachment en WP y un alt por idioma no se puede materializar.
 *
 *  - Polylang: opción `media_support` en `pll_options`.
 *  - WPML: el companion plugin "WPML Media Translation" expone WPML_MEDIA_VERSION.
 *
 * Devuelve null si no hay plugin de idiomas (no aplica), false si lo hay pero
 * media translation está OFF, true si está ON.
 */
function kaku_detect_media_translation() {
    if ( defined( 'POLYLANG_VERSION' ) ) {
        $options = get_option( 'polylang' );
        if ( is_array( $options ) && array_key_exists( 'media_support', $options ) ) {
            return (bool) $options['media_support'];
        }
        return false;
    }

    if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
        // El addon WPML Media Translation aporta la capacidad. Sin él, WPML no
        // duplica attachments por idioma aunque haya varias lenguas activas.
        return defined( 'WPML_MEDIA_VERSION' );
    }

    return null;
}

/** Lo que se le manda a Kaku de los idiomas del site, sin el uuid. */
function kaku_languages_payload(): array {
    $languages = kaku_detect_languages();

    return [
        'default'            => $languages['default'] ?? '',
        'active'             => $languages['active']  ?? [],
        'i18n_media_enabled' => kaku_detect_media_translation(),
    ];
}

/**
 * Manda a Kaku los idiomas del site. Con `$wait` espera la respuesta y devuelve si
 * Kaku los aceptó; sin él los manda sin esperar y devuelve false.
 */
function kaku_send_languages( array $payload, bool $wait ): bool {
    $response = wp_remote_post( KAKU_BACKEND_URL . '/api/sync-languages', [
        'timeout'  => $wait ? 5 : 10,
        'blocking' => $wait,
        'headers'  => [
            'Accept'        => 'application/json',
            'Authorization' => 'Bearer ' . get_option( 'kaku_api_key' ),
        ],
        'body'     => array_merge( [ 'uuid' => get_option( 'kaku_site_uuid' ) ], $payload ),
    ] );

    if ( ! $wait || is_wp_error( $response ) ) {
        return false;
    }

    $code = (int) wp_remote_retrieve_response_code( $response );

    return $code >= 200 && $code < 300;
}

/**
 * Notifica a Kaku los idiomas actuales del site. Se llama desde los hooks de cambio
 * de los plugins multilingüe, dentro del guardado de sus ajustes, así que no espera
 * la respuesta ni da el envío por confirmado: eso lo hace la comprobación del
 * escritorio (`kaku_maybe_sync_languages`), que lo repite si no llegó.
 */
function kaku_sync_languages() {
    if ( ! kaku_is_connected() ) {
        return;
    }

    kaku_send_languages( kaku_languages_payload(), false );
}

// Polylang dispara update_option en su array de settings cuando se cambia
// "Media Support" en el panel: el mismo hook detecta cambios de idiomas y de
// activación de translate-media, así que un solo listener cubre ambos.
add_action( 'update_option_polylang', 'kaku_sync_languages', 10, 0 );

// Hooks de cambio de idiomas — Polylang
add_action( 'pll_add_language',    'kaku_sync_languages', 10, 0 );
add_action( 'pll_delete_language', 'kaku_sync_languages', 10, 0 );
add_action( 'pll_update_language', 'kaku_sync_languages', 10, 0 );

// Hooks de cambio de idiomas — WPML / TranslatePress (cambian via update_option)
add_action( 'update_option_icl_sitepress_settings', 'kaku_sync_languages', 10, 0 );
add_action( 'update_option_trp_settings',           'kaku_sync_languages', 10, 0 );

// Cambio del idioma del propio WordPress (Settings → General → Site Language)
add_action( 'update_option_WPLANG', 'kaku_sync_languages', 10, 0 );

/** Cada cuánto, como mucho, el escritorio comprueba si Kaku tiene la foto al día. */
define( 'KAKU_SYNC_CHECK_INTERVAL', 10 * 60 );

/** Marca de espera entre dos comprobaciones de los idiomas desde el escritorio. */
define( 'KAKU_LANGUAGES_CHECK', 'kaku_languages_checked' );

/**
 * ¿Toca ya la comprobación de `$check` en esta carga del escritorio? Las peticiones
 * de fondo (`admin-ajax.php`, el Heartbeat cada pocos segundos) no comprueban nada,
 * y entre dos comprobaciones pasa `KAKU_SYNC_CHECK_INTERVAL` aunque la anterior no
 * llegara a Kaku: con Kaku caído, cada carga esperaría su respuesta. Si toca, deja
 * puesta la marca de espera.
 */
function kaku_sync_check_due( string $check ): bool {
    if ( wp_doing_ajax() || get_transient( $check ) ) {
        return false;
    }

    set_transient( $check, 1, KAKU_SYNC_CHECK_INTERVAL );

    return true;
}

/**
 * Sincronización defensiva desde el escritorio: si los idiomas no son los que Kaku
 * confirmó por última vez, se le mandan esperando la respuesta, y solo un 2xx los
 * da por entregados. Cubre los casos en los que los hooks específicos no llegaron a
 * dispararse (p. ej. el plugin multilingüe se configuró antes de que Kaku estuviera
 * activo) y los avisos de los hooks que no llegaron.
 */
function kaku_maybe_sync_languages() {
    if ( ! kaku_is_connected() || ! kaku_sync_check_due( KAKU_LANGUAGES_CHECK ) ) {
        return;
    }

    $payload = kaku_languages_payload();
    $hash    = md5( wp_json_encode( $payload ) );

    if ( get_option( 'kaku_languages_hash' ) === $hash ) {
        return;
    }

    if ( kaku_send_languages( $payload, true ) ) {
        update_option( 'kaku_languages_hash', $hash );
    }
}
add_action( 'admin_init', 'kaku_maybe_sync_languages' );

/**
 * Detecta los plugins de e-commerce activos en el site. Hoy solo WooCommerce —
 * el resto de plataformas (Shopify/Magento) no son WP. EDD podría sumarse aquí
 * si en el futuro extendemos la tool de Woo Optimizer a productos digitales.
 */
function kaku_detect_ecommerce() {
    $plugins = [];

    if ( class_exists( 'WooCommerce' ) || defined( 'WC_VERSION' ) ) {
        $plugins[] = 'woocommerce';
    }

    return $plugins;
}

/**
 * Companion de WooCommerce del plugin multilingüe activo — el que sincroniza los
 * datos de comercio (precio/stock/atributos/variaciones/galería) al crear la
 * traducción de un producto. Kaku solo crea+enlaza el hermano; el companion hace
 * el resto. Devuelve el slug del companion ACTIVO, o null si no hay ninguno:
 *   - Polylang → 'polylang-wc' (Polylang for WooCommerce)
 *   - WPML     → 'wcml'        (WooCommerce Multilingual)
 */
function kaku_detect_woo_multilingual() {
    if ( defined( 'PLLWC_VERSION' ) || function_exists( 'PLLWC' ) ) {
        return 'polylang-wc';
    }

    if ( defined( 'WCML_VERSION' ) || class_exists( 'woocommerce_wpml' ) ) {
        return 'wcml';
    }

    return null;
}

/**
 * Companion de WooCommerce que DEBERÍA estar activo según el plugin multilingüe
 * del site (el esperado para traducir productos con sus datos de comercio).
 * Sirve para avisar al usuario del plugin concreto que le falta. Null si el
 * multilingüe activo no maneja siblings de producto (p. ej. TranslatePress).
 */
function kaku_expected_woo_multilingual() {
    if ( defined( 'POLYLANG_VERSION' ) ) {
        return 'polylang-wc';
    }

    if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
        return 'wcml';
    }

    return null;
}

/**
 * Detecta los plugins SEO activos en el site.
 */
function kaku_detect_seo() {
    // Constante que define cada plugin al cargarse y su fichero principal. WordPress
    // carga los plugins por orden alfabético, y kaku-seo va antes que todos ellos:
    // lo que se pregunta mientras se cargan (al activar varios a la vez, por
    // ejemplo) no encontraría la constante, así que cuenta también la lista de
    // plugins activos.
    $known = [
        'yoast'    => [ 'WPSEO_VERSION', 'wordpress-seo/wp-seo.php' ],
        'rankmath' => [ 'RANK_MATH_VERSION', 'seo-by-rank-math/rank-math.php' ],
        'aioseo'   => [ 'AIOSEO_VERSION', 'all-in-one-seo-pack/all_in_one_seo_pack.php' ],
        'seopress' => [ 'SEOPRESS_VERSION', 'wp-seopress/seopress.php' ],
    ];

    $plugins = [];
    foreach ( $known as $slug => [ $constant, $file ] ) {
        if ( defined( $constant ) || kaku_plugin_file_active( $file ) ) {
            $plugins[] = $slug;
        }
    }

    return $plugins;
}

/** Los plugins SEO que puede devolver kaku_detect_seo(). */
function kaku_known_seo_plugins() {
    return [ 'aioseo', 'rankmath', 'seopress', 'yoast' ];
}

/**
 * Si un plugin está activo en el sitio o en toda la red, sin depender de que ya se
 * haya cargado: lee la misma lista que WordPress recorre al cargarlos.
 */
function kaku_plugin_file_active( string $plugin_file ): bool {
    if ( in_array( $plugin_file, (array) get_option( 'active_plugins', [] ), true ) ) {
        return true;
    }

    if ( is_multisite() ) {
        $network = (array) get_site_option( 'active_sitewide_plugins', [] );

        return isset( $network[ $plugin_file ] );
    }

    return false;
}

/**
 * Si el sitio tiene un plugin SEO que pinta los datos estructurados de cada entrada.
 * Un sitio con otro plugin que lo haga lo declara con el filtro
 * `kaku_has_seo_plugin`, para que Kaku no le añada un segundo Article.
 */
function kaku_has_seo_plugin(): bool {
    return (bool) apply_filters( 'kaku_has_seo_plugin', kaku_detect_seo() !== [] );
}

/**
 * Escribe el título y la descripción SEO de una entrada en todos los plugins SEO
 * activos: no hay forma fiable de saber cuál pinta la meta, y escribirla en uno solo
 * se arriesga a fijarla en el que no la enseña. Los valores llegan ya saneados; un
 * null deja el valor que hubiera. Devuelve si algún plugin la recibió.
 */
function kaku_write_seo_meta( int $post_id, ?string $title, ?string $description ): bool {
    $targets = [
        'WPSEO_VERSION'     => [ '_yoast_wpseo_title',     '_yoast_wpseo_metadesc' ],
        'RANK_MATH_VERSION' => [ 'rank_math_title',        'rank_math_description' ],
        'AIOSEO_VERSION'    => [ '_aioseo_title',          '_aioseo_description' ],
        'SEOPRESS_VERSION'  => [ '_seopress_titles_title', '_seopress_titles_desc' ],
    ];

    $written = false;

    foreach ( $targets as $constant => list( $title_key, $desc_key ) ) {
        if ( ! defined( $constant ) ) {
            continue;
        }

        // update_post_meta desliza lo que recibe: sin wp_slash, una barra
        // invertida del título o de la descripción se perdería al guardar.
        if ( $title !== null ) {
            update_post_meta( $post_id, $title_key, wp_slash( $title ) );
        }
        if ( $description !== null ) {
            update_post_meta( $post_id, $desc_key, wp_slash( $description ) );
        }
        $written = true;
    }

    return $written;
}

/**
 * Pone una entrada nueva en su idioma en Polylang o WPML, si el sitio tiene ese
 * idioma configurado. Se compara el código entero y, si no, el idioma sin la región
 * (`pt` con `pt-br`). Devuelve el código que se le puso, o null si no se pudo.
 */
function kaku_set_post_language( int $post_id, string $language ): ?string {
    $language = strtolower( trim( $language ) );
    if ( $language === '' ) {
        return null;
    }

    $languages = kaku_detect_languages();
    if ( ! in_array( 'polylang', kaku_detect_multilingual(), true ) && ! in_array( 'wpml', kaku_detect_multilingual(), true ) ) {
        return null;
    }

    $active = array_map( 'strtolower', $languages['active'] ?? [] );
    $code   = in_array( $language, $active, true ) ? $language : null;

    if ( $code === null ) {
        $base = substr( $language, 0, 2 );
        foreach ( $active as $candidate ) {
            if ( substr( $candidate, 0, 2 ) === $base ) {
                $code = $candidate;
                break;
            }
        }
    }

    if ( $code === null ) {
        return null;
    }

    if ( function_exists( 'pll_set_post_language' ) ) {
        pll_set_post_language( $post_id, $code );

        return $code;
    }

    if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
        do_action( 'wpml_set_element_language_details', [
            'element_id'    => $post_id,
            'element_type'  => 'post_' . get_post_type( $post_id ),
            'trid'          => false,
            'language_code' => $code,
        ] );

        return $code;
    }

    return null;
}

/**
 * Mapa de archivo de plugin → categoría + slug de Kaku.
 * Usado para detectar activaciones/desactivaciones.
 */
function kaku_get_plugin_map() {
    return [
        // Page builders
        'elementor/elementor.php'                             => [ 'category' => 'page_builders', 'slug' => 'elementor' ],
        'js_composer/js_composer.php'                         => [ 'category' => 'page_builders', 'slug' => 'wpbakery' ],
        // Multilingual
        'polylang/polylang.php'                               => [ 'category' => 'multilingual',  'slug' => 'polylang' ],
        'sitepress-multilingual-cms/sitepress.php'            => [ 'category' => 'multilingual',  'slug' => 'wpml' ],
        'translatepress-multilingual/index.php'               => [ 'category' => 'multilingual',  'slug' => 'translatepress' ],
        // SEO
        'wordpress-seo/wp-seo.php'                            => [ 'category' => 'seo_plugins',   'slug' => 'yoast' ],
        'seo-by-rank-math/rank-math.php'                      => [ 'category' => 'seo_plugins',   'slug' => 'rankmath' ],
        'all-in-one-seo-pack/all_in_one_seo_pack.php'         => [ 'category' => 'seo_plugins',   'slug' => 'aioseo' ],
        'wp-seopress/seopress.php'                            => [ 'category' => 'seo_plugins',   'slug' => 'seopress' ],
        // Security
        'wordfence/wordfence.php'                             => [ 'category' => 'security',      'slug' => 'wordfence' ],
        'sucuri-scanner/sucuri.php'                           => [ 'category' => 'security',      'slug' => 'sucuri' ],
        'better-wp-security/better-wp-security.php'           => [ 'category' => 'security',      'slug' => 'ithemes' ],
        'all-in-one-wp-security-and-firewall/wp-security.php' => [ 'category' => 'security',      'slug' => 'aiowps' ],
        'jetpack/jetpack.php'                                 => [ 'category' => 'security',      'slug' => 'jetpack' ],
        // E-commerce
        'woocommerce/woocommerce.php'                         => [ 'category' => 'ecommerce',     'slug' => 'woocommerce' ],
    ];
}

/**
 * Se ejecuta cuando se activa o desactiva un plugin.
 * Si es uno de los nuestros, notifica a la API de Kaku.
 */
function kaku_on_plugin_change( $plugin_file, $activated ) {
    $map = kaku_get_plugin_map();

    if ( ! isset( $map[ $plugin_file ] ) ) {
        return; // No es un plugin que nos interese
    }

    $api_key   = get_option( 'kaku_api_key' );
    $site_uuid = get_option( 'kaku_site_uuid' );

    if ( ! $api_key || ! $site_uuid ) {
        return; // El site no está conectado todavía
    }

    $entry = $map[ $plugin_file ];

    kaku_send_plugin_change( $entry['category'], $entry['slug'], $activated );
}

/**
 * Comunica a Kaku un alta o baja de un slug dentro de una categoría.
 * Devuelve true solo si el backend la aceptó.
 */
function kaku_send_plugin_change( $category, $slug, $activated ) {
    $response = wp_remote_post( KAKU_BACKEND_URL . '/api/sync-plugins', [
        'timeout' => 10,
        'headers' => [
            'Accept'        => 'application/json',
            'Authorization' => 'Bearer ' . get_option( 'kaku_api_key' ),
        ],
        'body' => [
            'uuid'     => get_option( 'kaku_site_uuid' ),
            'action'   => $activated ? 'activated' : 'deactivated',
            'category' => $category,
            'slug'     => $slug,
        ],
    ] );

    if ( is_wp_error( $response ) ) {
        return false;
    }

    $code = (int) wp_remote_retrieve_response_code( $response );

    return $code >= 200 && $code < 300;
}

add_action( 'activated_plugin',   function ( $plugin ) { kaku_on_plugin_change( $plugin, true  ); } );
add_action( 'deactivated_plugin', function ( $plugin ) { kaku_on_plugin_change( $plugin, false ); } );

/**
 * Slugs que puede devolver kaku_detect_page_builders().
 */
function kaku_known_page_builders() {
    return [ 'elementor', 'wpbakery', 'divi', 'gutenberg' ];
}

/**
 * Altas y bajas de una categoría de plugins entre lo último que se comunicó a Kaku
 * y lo detectado ahora. Con `$reported` a null no hay registro previo, así que se
 * manda la foto completa: alta de lo detectado y baja del resto de lo conocido (el
 * backend aplica ambas de forma idempotente).
 */
function kaku_plugin_changes( $reported, array $detected, array $known ) {
    if ( ! is_array( $reported ) ) {
        return [
            'activated'   => array_values( $detected ),
            'deactivated' => array_values( array_diff( $known, $detected ) ),
        ];
    }

    return [
        'activated'   => array_values( array_diff( $detected, $reported ) ),
        'deactivated' => array_values( array_diff( $reported, $detected ) ),
    ];
}

/** Altas y bajas de page builders (ver kaku_plugin_changes()). */
function kaku_page_builder_changes( $reported, array $detected ) {
    return kaku_plugin_changes( $reported, $detected, kaku_known_page_builders() );
}

/** Lo que se espera tras un aviso que Kaku no aceptó antes de volver a intentarlo. */
define( 'KAKU_PLUGIN_SYNC_RETRY_WAIT', 15 * 60 );

/**
 * Mantiene al día en Kaku una categoría de plugins del sitio. Los hooks de
 * activación no bastan: Divi llega con el theme, y cambiar de theme no dispara
 * activated_plugin/deactivated_plugin; y un plugin SEO activado a la vez que
 * kaku-seo, o mientras Kaku no contestaba, se quedaría sin avisar. En cada carga
 * del admin se contrasta la detección con lo último comunicado (la opción
 * `kaku_reported_{categoría}`) y solo se avisa de la diferencia. El registro se
 * actualiza únicamente si Kaku aceptó todos los cambios: si alguno falla, se
 * vuelve a intentar pasado `KAKU_PLUGIN_SYNC_RETRY_WAIT`, no en la carga
 * siguiente, porque esto corre también en las peticiones de fondo del escritorio y
 * un Kaku caído, o que ya no reconoce el sitio, recibiría avisos sin parar.
 */
function kaku_sync_plugin_category( string $category, array $detected, array $known ) {
    if ( ! get_option( 'kaku_api_key' ) || ! get_option( 'kaku_site_uuid' ) ) {
        return;
    }

    sort( $detected );

    $option   = "kaku_reported_{$category}";
    $retry    = "kaku_{$category}_retry";
    $reported = get_option( $option, null );
    $changes  = kaku_plugin_changes( $reported, $detected, $known );

    if ( is_array( $reported ) && ! $changes['activated'] && ! $changes['deactivated'] ) {
        return;
    }

    if ( get_transient( $retry ) ) {
        return;
    }

    $all_sent = true;

    foreach ( $changes['activated'] as $slug ) {
        $all_sent = kaku_send_plugin_change( $category, $slug, true ) && $all_sent;
    }

    foreach ( $changes['deactivated'] as $slug ) {
        $all_sent = kaku_send_plugin_change( $category, $slug, false ) && $all_sent;
    }

    if ( $all_sent ) {
        update_option( $option, $detected );
    } else {
        set_transient( $retry, 1, KAKU_PLUGIN_SYNC_RETRY_WAIT );
    }
}

/** Los page builders (ver kaku_sync_plugin_category()). */
function kaku_maybe_sync_page_builders() {
    kaku_sync_plugin_category( 'page_builders', kaku_detect_page_builders(), kaku_known_page_builders() );
}
add_action( 'admin_init', 'kaku_maybe_sync_page_builders' );

/**
 * Los plugins SEO (ver kaku_sync_plugin_category()): sin saber que hay uno, Kaku
 * no escribe títulos ni descripciones.
 */
function kaku_maybe_sync_seo_plugins() {
    kaku_sync_plugin_category( 'seo_plugins', kaku_detect_seo(), kaku_known_seo_plugins() );
}
add_action( 'admin_init', 'kaku_maybe_sync_seo_plugins' );

/**
 * Detecta los plugins de seguridad activos en el site.
 */
function kaku_detect_security() {
    $plugins = [];

    if ( defined( 'WORDFENCE_VERSION' ) ) {
        $plugins[] = 'wordfence';
    }

    if ( defined( 'SUCURISCAN_VERSION' ) ) {
        $plugins[] = 'sucuri';
    }

    if ( defined( 'ITSEC_VERSION' ) ) {
        $plugins[] = 'ithemes';
    }

    if ( class_exists( 'AIO_WP_Security' ) ) {
        $plugins[] = 'aiowps';
    }

    // Jetpack: solo si el módulo de seguridad/protect está activo
    if ( defined( 'JETPACK__VERSION' ) && class_exists( 'Jetpack' ) && method_exists( 'Jetpack', 'is_module_active' ) && Jetpack::is_module_active( 'protect' ) ) {
        $plugins[] = 'jetpack';
    }

    return $plugins;
}

// ─── Hooks de ciclo de vida del plugin ───────────────────────────────────────

/**
 * Se ejecuta al activar el plugin.
 *
 * Con credenciales guardadas (una reactivación), se reconecta. Sin ellas solo
 * habla con Kaku el ZIP descargado desde la cuenta, que trae en `kaku-connect.php`
 * el código de su sitio: quien lo descarga ya ha pedido conectar esa web. La copia
 * del directorio no llama a nadie al activarse; espera a que un administrador
 * pulse «Connect to Kaku». Si la conexión falla, el plugin sigue activo y la
 * página «Kaku» dice el motivo y deja volver a intentarlo.
 *
 * Aquí se registra también la desinstalación: WordPress la guarda en una opción, y
 * registrarla en cada carga la volvería a comprobar en cada petición.
 */
function kaku_activate_plugin() {
    register_uninstall_hook( KAKU_PLUGIN_FILE, 'kaku_uninstall' );

    if ( kaku_is_connected() ) {
        kaku_reconnect();
        return;
    }

    $bundled = kaku_bundled_connection();

    if ( null !== $bundled ) {
        kaku_activation_validation( $bundled['site_uuid'], $bundled['token'] );
    }
}

/**
 * Reconexión rápida cuando el plugin ya tiene credenciales guardadas.
 */
function kaku_reconnect() {
    $api_key   = get_option( 'kaku_api_key' );
    $site_uuid = get_option( 'kaku_site_uuid' );

    wp_remote_post( KAKU_BACKEND_URL . '/api/reconnect-site', [
        'timeout' => 10,
        'headers' => [
            'Accept'        => 'application/json',
            'Authorization' => 'Bearer ' . $api_key,
        ],
        'body' => [
            'uuid'           => $site_uuid,
            'plugin_version' => defined( 'KAKU_PLUGIN_VERSION' ) ? KAKU_PLUGIN_VERSION : null,
            'page_builders'  => implode( ',', kaku_detect_page_builders() ),
            'multilingual'   => implode( ',', kaku_detect_multilingual() ),
            'seo_plugins'    => implode( ',', kaku_detect_seo() ),
            'security'       => implode( ',', kaku_detect_security() ),
            'ecommerce'      => implode( ',', kaku_detect_ecommerce() ),
            'languages'      => kaku_detect_languages(),
            'i18n_media_enabled' => kaku_detect_media_translation(),
            'categories'     => kaku_detect_categories(),
            'tags'           => kaku_detect_tags(),
            'system_info'    => wp_json_encode( kaku_collect_system_info() ),
        ],
    ] );
}

/**
 * Se ejecuta al desactivar el plugin.
 */
function kaku_deactivate_plugin() {
    // Se conservan las credenciales, para reconectar al reactivar.
    kaku_notify_disconnect();
}

/**
 * Avisa a Kaku de que este sitio deja de estar conectado. Sin esperar a que
 * conteste bien: quien desconecta lo hace también cuando Kaku ya no reconoce el
 * sitio (lo borraron allí sin que el plugin se enterara).
 */
function kaku_notify_disconnect(): void {
    $api_key   = get_option( 'kaku_api_key' );
    $site_uuid = get_option( 'kaku_site_uuid' );

    if ( ! $api_key || ! $site_uuid ) {
        return;
    }

    wp_remote_post( KAKU_BACKEND_URL . '/api/disconnect-site', [
        'timeout' => 10,
        'headers' => [
            'Accept'        => 'application/json',
            'Authorization' => 'Bearer ' . $api_key,
        ],
        'body'    => [
            'uuid' => $site_uuid,
        ],
    ] );
}

/** Retira de este WordPress las credenciales con las que Kaku le habla. */
function kaku_forget_connection(): void {
    delete_option( 'kaku_api_key' );
    delete_option( 'kaku_site_uuid' );
    delete_option( 'kaku_site_name' );
    delete_option( 'kaku_reported_page_builders' );
    delete_option( 'kaku_reported_seo_plugins' );
    // Parte de la conexión en las versiones que escribían en nombre del
    // administrador que la hizo: una instalación que venga de ellas tiene la
    // fila guardada y nada más la borraría.
    delete_option( 'kaku_connection_owner' );
    delete_transient( 'kaku_page_builders_retry' );
    delete_transient( 'kaku_seo_plugins_retry' );
}

/**
 * Se ejecuta al desinstalar el plugin (Plugins > Eliminar).
 * Retira de la base de datos de WordPress todo lo que guarda la instalación.
 */
function kaku_uninstall() {
    kaku_forget_connection();
    delete_option( 'kaku_languages_hash' );
    delete_option( 'kaku_categories_hash' );
    delete_option( 'kaku_tags_hash' );
    delete_option( 'kaku_connect_error' );
    delete_transient( 'kaku_connected_notice' );
    delete_transient( KAKU_IMAGE_USAGE_TRANSIENT );
    delete_transient( KAKU_LANGUAGES_CHECK );
    delete_transient( KAKU_CATEGORIES_CHECK );
    delete_transient( KAKU_TAGS_CHECK );
    // El `state` de una conexión a medias, uno por administrador que pulsó el botón.
    foreach ( get_users( [ 'capability' => 'manage_options', 'fields' => 'ID' ] ) as $user_id ) {
        delete_transient( 'kaku_connect_state_' . (int) $user_id );
    }
    delete_metadata( 'user', 0, 'kaku_connect_notice_dismissed', '', true );
    // Estado del marcado retroactivo (ai-content/backfill.php). La marca de cada
    // entrada se queda: describe el contenido, no la instalación del plugin.
    delete_option( 'kaku_ai_marking_backfilled' );
    delete_option( 'kaku_ai_marking_backfill_cursor' );
    wp_clear_scheduled_hook( 'kaku_ai_marking_backfill' );
}
