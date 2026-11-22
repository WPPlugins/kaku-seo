<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Endpoint REST para crear un post con bloques Gutenberg desde Kaku.
 * Laravel lo llama cuando el usuario pulsa "Publicar en WordPress".
 */
add_action( 'rest_api_init', function () {
    register_rest_route( 'kaku/v1', '/create-post/gutenberg', [
        'methods'             => 'POST',
        'callback'            => 'kaku_create_gutenberg_post',
        'permission_callback' => 'kaku_rest_permission',
    ] );
} );

function kaku_create_gutenberg_post( WP_REST_Request $request ) {
    $params = $request->get_json_params();
    $params = is_array( $params ) ? $params : [];
    $string = static function ( string $key ) use ( $params ): string {
        return isset( $params[ $key ] ) && is_string( $params[ $key ] ) ? $params[ $key ] : '';
    };

    $title = sanitize_text_field( $string( 'title' ) );
    // El artículo llega en markdown y no se sanea como texto: el conversor escapa
    // todo el texto y los atributos al montar los bloques (kaku_inline_markdown,
    // esc_url, esc_attr), y `sanitize_textarea_field` estropearía un «x < 5».
    $content    = wp_check_invalid_utf8( $string( 'content' ) );
    $slug       = sanitize_title( $string( 'slug' ) );
    $excerpt    = sanitize_textarea_field( $string( 'excerpt' ) );
    $meta_title = sanitize_text_field( $string( 'meta_title' ) );
    $meta_desc  = sanitize_textarea_field( $string( 'meta_description' ) );

    // La programación llega en UTC y al minuto (`2026-11-20T09:30`).
    $scheduled_at = '';
    if ( preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $string( 'scheduled_at' ) ) ) {
        $timestamp    = strtotime( $string( 'scheduled_at' ) . ':00 UTC' );
        $scheduled_at = $timestamp ? gmdate( 'Y-m-d H:i:s', $timestamp ) : '';
    }

    $allowed_statuses = [ 'draft', 'publish', 'future' ];
    $status           = in_array( $string( 'status' ), $allowed_statuses, true ) ? $string( 'status' ) : 'draft';

    // If a date is provided, force future status regardless of what was sent
    if ( $scheduled_at ) {
        $status = 'future';
    }

    // Tipo de contenido destino: solo 'post' o 'page'.
    $post_type = in_array( $string( 'post_type' ), [ 'post', 'page' ], true ) ? $string( 'post_type' ) : 'post';

    if ( empty( $title ) || empty( $content ) ) {
        return new WP_Error( 'invalid_params', 'Title and content are required.', [ 'status' => 422 ] );
    }

    // Idempotencia: si esta clave ya creó un post, devolverlo sin duplicar. Cierra
    // el caso del autopilot, que reintenta la publicación cuando se pierde la
    // respuesta después de que WordPress ya insertó el post.
    $idempotency_key = substr( sanitize_text_field( (string) $request->get_header( 'Idempotency-Key' ) ), 0, 191 );
    if ( $idempotency_key !== '' ) {
        $existing_id = kaku_find_post_by_idempotency_key( $idempotency_key );
        if ( $existing_id ) {
            return rest_ensure_response( [
                'post_id'      => $existing_id,
                'edit_url'     => kaku_post_edit_url( $existing_id ),
                'view_url'     => get_permalink( $existing_id ),
                'content_hash' => kaku_post_content_hash( $existing_id ),
            ] );
        }
    }

    // Las imágenes llegan con el artículo, nunca por descarga: el plugin no pide nada
    // a otras webs. Si una no se puede subir, el artículo no se publica: saldría
    // con la imagen servida desde Kaku. El reintento reutiliza las ya subidas.
    $images = $params['images'] ?? [];
    if ( is_array( $images ) && ! empty( $images ) ) {
        $content = kaku_upload_images_from_payload( $content, $images );
        if ( is_wp_error( $content ) ) {
            return new WP_Error( 'image_upload_failed', $content->get_error_message(), [ 'status' => 422 ] );
        }
    }

    // Idioma del artículo: localiza los rótulos fijos de los bloques propios
    // (Pros/Contras). Sin idioma, los rótulos caen al inglés.
    $language = sanitize_text_field( $string( 'language' ) );
    $blocks   = kaku_markdown_to_gutenberg_blocks( $content, $language );

    $author_id = isset( $params['author_id'] ) && is_numeric( $params['author_id'] ) ? absint( $params['author_id'] ) : 0;
    $post_args = [
        'post_title'   => $title,
        'post_content' => $blocks,
        'post_status'  => $status,
        'post_author'  => kaku_resolve_post_author( $author_id ),
        'post_type'    => $post_type,
    ];

    if ( $scheduled_at ) {
        $post_args['post_date']     = get_date_from_gmt( $scheduled_at, 'Y-m-d H:i:s' );
        $post_args['post_date_gmt'] = $scheduled_at;
    }

    if ( ! empty( $slug ) ) {
        $post_args['post_name'] = $slug;
    }

    if ( $excerpt !== '' ) {
        $post_args['post_excerpt'] = $excerpt;
    }

    // wp_slash sobre el array entero: wp_insert_post lo desliza antes del
    // INSERT, así que sin esto el artículo pierde un nivel de barras
    // invertidas (bloques de código con rutas, regex o LaTeX).
    $post_id = wp_insert_post( wp_slash( $post_args ), true );

    if ( is_wp_error( $post_id ) ) {
        return new WP_Error( 'insert_failed', $post_id->get_error_message(), [ 'status' => 500 ] );
    }

    // Registrar la clave para que un reintento con la misma clave devuelva este post.
    if ( $idempotency_key ) {
        update_post_meta( $post_id, '_kaku_idempotency_key', $idempotency_key );
    }

    // El artículo lo escribe la IA de principio a fin (ver ai-content/marking.php).
    kaku_mark_ai_content( $post_id, KAKU_AI_GENERATED );

    // En un sitio con Polylang o WPML la entrada nace en su idioma, y no en el
    // principal, que es el que le pondría el multilingüe.
    $language_set = kaku_set_post_language( $post_id, $language );

    // Sin plugin SEO la meta no tiene dónde ir y el artículo se publica igual.
    $meta_written = ( $meta_title !== '' || $meta_desc !== '' )
        && kaku_write_seo_meta( $post_id, $meta_title !== '' ? $meta_title : null, $meta_desc !== '' ? $meta_desc : null );

    kaku_save_article_schema( $post_id );

    // Las pages no soportan categorías ni tags por defecto en WordPress.
    if ( $post_type === 'post' ) {
        kaku_assign_post_categories( $post_id, $params['category_ids'] ?? null );
        kaku_assign_post_tags( $post_id, $params['tag_ids'] ?? null );
    }

    // Portada explícita del backend antes de promover imágenes del contenido:
    // así el fallback de kaku_attach_content_images no la pisa.
    if ( ! empty( $params['featured_image'] ) && is_array( $params['featured_image'] ) ) {
        kaku_set_featured_image_from_payload( $post_id, $params['featured_image'] );
    }

    kaku_attach_content_images( $post_id, $content );

    return rest_ensure_response( [
        'post_id'      => $post_id,
        'edit_url'     => kaku_post_edit_url( $post_id ),
        'view_url'     => get_permalink( $post_id ),
        'content_hash' => kaku_post_content_hash( $post_id ),
        'language'     => $language_set,
        'meta_written' => $meta_written,
    ] );
}

/**
 * URL del editor de WordPress para un post. Construida a mano porque
 * get_edit_post_link exige current_user_can('edit_post') y esta petición REST
 * se autentica con el Bearer de Kaku, sin usuario de WordPress — devolvería
 * siempre null y el enlace "Edit in WP" nunca llegaría al dashboard.
 */
function kaku_post_edit_url( int $post_id ): string {
    return admin_url( 'post.php?post=' . $post_id . '&action=edit' );
}

/**
 * Hash del post_content actualmente almacenado — baseline para detectar drift
 * (ediciones hechas a mano en WordPress) en futuras re-sincronizaciones.
 */
function kaku_post_content_hash( int $post_id ): string {
    $post = get_post( $post_id );

    return $post ? sha1( (string) $post->post_content ) : '';
}

/**
 * Busca un post creado previamente con esta clave de idempotencia.
 * Devuelve el ID o 0 si no existe ninguno.
 */
function kaku_find_post_by_idempotency_key( string $key ): int {
    $found = get_posts( [
        'post_type'        => [ 'post', 'page' ],
        'post_status'      => [ 'draft', 'pending', 'publish', 'future', 'private' ],
        'meta_key'         => '_kaku_idempotency_key',
        'meta_value'       => $key,
        'posts_per_page'   => 1,
        'fields'           => 'ids',
        'no_found_rows'    => true,
    ] );

    return empty( $found ) ? 0 : (int) $found[0];
}

/**
 * Convierte el markdown simplificado que genera Kaku en bloques Gutenberg.
 * Soporta: ## h2, ### h3, - listas, --- separador, **negrita**, *cursiva*, párrafos,
 * imágenes ![alt](), ![alt](url), ![alt](media-left), ![alt](media-right), ![alt](media-left||url),
 * los contenedores :::tldr y :::proscons, y los de los artículos del agente
 * (ver create-post/article-blocks.php).
 */
function kaku_markdown_to_gutenberg_blocks( string $markdown, string $language = '' ): string {
    $lines       = explode( "\n", $markdown );
    $count       = count( $lines );
    $output      = '';
    $list_buffer = [];
    $i           = 0;

    // Con índice, cada sección H2 lleva el ancla a la que enlaza.
    $anchors    = in_array( ':::toc', array_map( 'trim', $lines ), true ) ? kaku_heading_anchors( $lines ) : [];
    $h2_index   = 0;

    while ( $i < $count ) {
        $line = $lines[ $i ];

        // Volcar buffer de lista si la línea actual no es un item
        if ( ! empty( $list_buffer ) && ! str_starts_with( $line, '- ' ) ) {
            $output     .= kaku_render_list_block( $list_buffer );
            $list_buffer = [];
        }

        // Contenedor TL;DR: :::tldr ... :::
        if ( trim( $line ) === ':::tldr' ) {
            $points = [];
            $j = $i + 1;
            while ( $j < $count ) {
                $t = trim( $lines[ $j ] );
                if ( $t === ':::' ) { $j++; break; }
                if ( str_starts_with( $t, '- ' ) ) {
                    $points[] = substr( $t, 2 );
                }
                $j++;
            }
            $output .= kaku_render_tldr_block( $points );
            $i = $j;
            continue;
        }

        // Contenedor Pros & Cons: :::proscons ... :::
        if ( trim( $line ) === ':::proscons' ) {
            $pros = [];
            $cons = [];
            $j = $i + 1;
            while ( $j < $count ) {
                $t = trim( $lines[ $j ] );
                if ( $t === ':::' ) { $j++; break; }
                if ( str_starts_with( $t, '+ ' ) )      { $pros[] = substr( $t, 2 ); }
                elseif ( str_starts_with( $t, '- ' ) )  { $cons[] = substr( $t, 2 ); }
                $j++;
            }
            $output .= kaku_render_proscons_block( $pros, $cons, $language );
            $i = $j;
            continue;
        }

        if ( preg_match( '/^:::([a-z]+)$/', trim( $line ), $container ) && in_array( $container[1], KAKU_ARTICLE_CONTAINERS, true ) ) {
            [ $inner, $next ] = kaku_container_lines( $lines, $i );
            $output .= kaku_render_article_container( $container[1], $inner, $anchors, $language );
            $i = $next;
            continue;
        }

        // Detectar marcador de imagen: ![alt](src)
        if ( preg_match( '/^!\[([^\]]*)\]\(([^)]*)\)$/', trim( $line ), $m ) ) {
            $alt = $m[1];
            $src = $m[2]; // '', url, 'media-left', 'media-right', 'media-left||url', 'media-right||url'

            if ( str_starts_with( $src, 'media-' ) ) {
                $parts    = explode( '||', $src, 2 );
                $position = str_replace( 'media-', '', $parts[0] ); // 'left' | 'right'
                $img_url  = $parts[1] ?? '';

                // Las líneas inmediatamente siguientes (sin línea en blanco entre ellas)
                // son los párrafos que acompañan la imagen dentro del media-text.
                $text_paragraphs = [];
                while ( isset( $lines[ $i + 1 ] ) && trim( $lines[ $i + 1 ] ) !== '' ) {
                    $next = trim( $lines[ $i + 1 ] );
                    // Detener al encontrar otro marcador de bloque
                    if ( $next === '---'
                        || str_starts_with( $next, '!' )
                        || str_starts_with( $next, '#' )
                        || str_starts_with( $next, '> ' )
                        || str_starts_with( $next, '- ' ) ) {
                        break;
                    }
                    $text_paragraphs[] = kaku_inline_markdown( $next );
                    $i++;
                }

                $output .= kaku_render_media_text_block( $alt, $img_url, $position, $text_paragraphs );
            } else {
                $output .= kaku_render_image_block( $alt, $src );
            }

            $i++;
            continue;
        }

        if ( str_starts_with( $line, '### ' ) ) {
            $text    = kaku_inline_markdown( substr( $line, 4 ) );
            $output .= "<!-- wp:heading {\"level\":3} -->\n<h3 class=\"wp-block-heading\">{$text}</h3>\n<!-- /wp:heading -->\n\n";

        } elseif ( str_starts_with( $line, '## ' ) ) {
            $text    = kaku_inline_markdown( substr( $line, 3 ) );
            $id      = isset( $anchors[ $h2_index ] ) ? ' id="' . esc_attr( $anchors[ $h2_index ]['anchor'] ) . '"' : '';
            $h2_index++;
            $output .= "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\"{$id}>{$text}</h2>\n<!-- /wp:heading -->\n\n";

        } elseif ( str_starts_with( $line, '- ' ) ) {
            $list_buffer[] = substr( $line, 2 );

        } elseif ( str_starts_with( $line, '> ' ) || trim( $line ) === '>' ) {
            // Agrupa líneas consecutivas de blockquote en un bloque nativo wp:quote.
            $quote_lines = [ kaku_inline_markdown( ltrim( substr( $line, 1 ) ) ) ];
            while ( isset( $lines[ $i + 1 ] )
                && ( str_starts_with( $lines[ $i + 1 ], '> ' ) || trim( $lines[ $i + 1 ] ) === '>' ) ) {
                $i++;
                $quote_lines[] = kaku_inline_markdown( ltrim( substr( $lines[ $i ], 1 ) ) );
            }
            $qp = implode( '', array_map(
                fn( $q ) => "<!-- wp:paragraph -->\n<p>{$q}</p>\n<!-- /wp:paragraph -->",
                $quote_lines
            ) );
            $output .= "<!-- wp:quote -->\n<blockquote class=\"wp-block-quote\">{$qp}</blockquote>\n<!-- /wp:quote -->\n\n";

        } elseif ( trim( $line ) === '---' ) {
            $output .= "<!-- wp:separator -->\n<hr class=\"wp-block-separator has-alpha-channel-opacity\"/>\n<!-- /wp:separator -->\n\n";

        } elseif ( trim( $line ) !== '' ) {
            $text    = kaku_inline_markdown( $line );
            $output .= "<!-- wp:paragraph -->\n<p>{$text}</p>\n<!-- /wp:paragraph -->\n\n";
        }

        $i++;
    }

    // Volcar lista pendiente al final
    if ( ! empty( $list_buffer ) ) {
        $output .= kaku_render_list_block( $list_buffer );
    }

    return trim( $output );
}

function kaku_render_image_block( string $alt, string $src ): string {
    $alt_attr = esc_attr( $alt );
    $src_attr = esc_url( $src );

    // Una imagen sin dirección (el hueco de una imagen que no llegó a generarse)
    // no se publica: pintaría un <img> vacío en la página.
    if ( $src_attr === '' ) {
        return '';
    }

    // Con el attachment ID el bloque queda vinculado a la media library:
    // WordPress genera srcset/sizes responsive y el editor lo valida sin avisos.
    $attachment_id = $src_attr ? attachment_url_to_postid( $src_attr ) : 0;
    if ( $attachment_id ) {
        return "<!-- wp:image {\"id\":{$attachment_id},\"sizeSlug\":\"full\",\"linkDestination\":\"none\"} -->\n"
             . "<figure class=\"wp-block-image size-full\"><img src=\"{$src_attr}\" alt=\"{$alt_attr}\" class=\"wp-image-{$attachment_id}\"/></figure>\n"
             . "<!-- /wp:image -->\n\n";
    }

    return "<!-- wp:image -->\n<figure class=\"wp-block-image\"><img src=\"{$src_attr}\" alt=\"{$alt_attr}\"/></figure>\n<!-- /wp:image -->\n\n";
}

/**
 * @param array<int, string>|string $paragraphs Array of HTML-rendered paragraphs (or single string for back-compat)
 */
function kaku_render_media_text_block( string $alt, string $src, string $position, $paragraphs ): string {
    $alt_attr = esc_attr( $alt );
    $src_attr = esc_url( $src );

    if ( is_string( $paragraphs ) ) {
        $paragraphs = $paragraphs === '' ? [] : [ $paragraphs ];
    }

    $text_block = '';
    foreach ( $paragraphs as $p ) {
        if ( $p === '' ) { continue; }
        $text_block .= "<!-- wp:paragraph -->\n<p>{$p}</p>\n<!-- /wp:paragraph -->";
    }

    // Sin imagen, el bloque de imagen y texto pintaría un <img> vacío: sus
    // párrafos se publican sueltos.
    if ( $src_attr === '' ) {
        $loose = '';
        foreach ( $paragraphs as $p ) {
            if ( $p !== '' ) {
                $loose .= "<!-- wp:paragraph -->\n<p>{$p}</p>\n<!-- /wp:paragraph -->\n\n";
            }
        }

        return $loose;
    }

    // Los atributos del comentario deben reflejar el HTML guardado (align,
    // posición y attachment) o el editor marcará el bloque como inválido: cada
    // clase del wrapper (alignwide, has-media-on-the-right) tiene que respaldarse
    // con su atributo. En themes sin soporte de anchura amplia, alignwide es un
    // no-op — sigue siendo válido.
    $attachment_id = $src_attr ? attachment_url_to_postid( $src_attr ) : 0;

    $attrs = [ '"align":"wide"' ];
    if ( $position === 'right' ) {
        $attrs[] = '"mediaPosition":"right"';
    }
    if ( $attachment_id ) {
        $attrs[] = '"mediaId":' . $attachment_id;
    }
    $attrs[]    = '"mediaType":"image"';
    $attrs_json = '{' . implode( ',', $attrs ) . '}';

    $wrapper_classes = 'wp-block-media-text alignwide'
        . ( $position === 'right' ? ' has-media-on-the-right' : '' )
        . ' is-stacked-on-mobile';

    // El <img> del media-text solo lleva wp-image-{id}; el size-slug no existe en
    // este bloque (a diferencia de wp:image). Añadir size-full lo invalidaría.
    $img_class = $attachment_id ? " class=\"wp-image-{$attachment_id}\"" : '';
    $img_html  = "<img src=\"{$src_attr}\" alt=\"{$alt_attr}\"{$img_class}/>";

    return "<!-- wp:media-text {$attrs_json} -->\n"
         . "<div class=\"{$wrapper_classes}\">"
         . "<figure class=\"wp-block-media-text__media\">{$img_html}</figure>"
         . "<div class=\"wp-block-media-text__content\">{$text_block}</div>"
         . "</div>\n<!-- /wp:media-text -->\n\n";
}

function kaku_render_list_block( array $items ): string {
    return "<!-- wp:list -->\n<ul class=\"wp-block-list\">" . kaku_render_list_items( $items ) . "</ul>\n<!-- /wp:list -->\n\n";
}

/**
 * Ítems como bloques wp:list-item anidados — el formato actual del bloque
 * lista; con <li> sueltos el editor tendría que migrar el bloque al abrirlo.
 *
 * @param array<int, string> $items
 */
function kaku_render_list_items( array $items ): string {
    return implode( '', array_map(
        fn( $item ) => "<!-- wp:list-item -->\n<li>" . kaku_inline_markdown( $item ) . "</li>\n<!-- /wp:list-item -->",
        $items
    ) );
}

/**
 * Render del bloque TL;DR como wp:group con clase 'kaku-tldr'.
 * Solo clases — el estilo lo pone la hoja assets/content-blocks.css (sobreescribible
 * por el theme del cliente) y el markup coincide con el save de los bloques core,
 * de modo que el editor los valida sin avisos de "unexpected or invalid content".
 *
 * @param array<int, string> $points
 */
function kaku_render_tldr_block( array $points ): string {
    if ( empty( $points ) ) {
        return '';
    }

    return "<!-- wp:group {\"className\":\"kaku-tldr\"} -->\n"
         . '<div class="wp-block-group kaku-tldr">'
         . "<!-- wp:heading {\"level\":4,\"className\":\"kaku-tldr__title\"} -->\n"
         . '<h4 class="wp-block-heading kaku-tldr__title">TL;DR</h4>' . "\n"
         . "<!-- /wp:heading -->\n\n"
         . "<!-- wp:list -->\n<ul class=\"wp-block-list\">" . kaku_render_list_items( $points ) . "</ul>\n<!-- /wp:list -->\n"
         . '</div>' . "\n"
         . "<!-- /wp:group -->\n\n";
}

/**
 * Rótulos de las columnas Pros/Contras por idioma del artículo. El mapa se
 * replica en el preview de Kaku (lib/posts/utils.ts, prosConsLabels): ambos
 * lados deben enseñar exactamente lo mismo. Fallback: inglés.
 *
 * @return array{0: string, 1: string} [rótulo pros, rótulo cons]
 */
function kaku_proscons_labels( string $language ): array {
    $labels = [
        'en' => [ 'Pros', 'Cons' ],
        'es' => [ 'Pros', 'Contras' ],
        'ca' => [ 'Pros', 'Contres' ],
        'fr' => [ 'Avantages', 'Inconvénients' ],
        'de' => [ 'Vorteile', 'Nachteile' ],
        'it' => [ 'Pro', 'Contro' ],
        'pt' => [ 'Prós', 'Contras' ],
        'nl' => [ 'Voordelen', 'Nadelen' ],
    ];

    $key = strtolower( substr( $language, 0, 2 ) );

    return $labels[ $key ] ?? $labels['en'];
}

/**
 * Render del bloque Pros & Cons como wp:columns con dos columnas etiquetadas
 * en el idioma del artículo.
 * Mismo criterio que el TL;DR: bloques core válidos + clases para el CSS del plugin.
 *
 * @param array<int, string> $pros
 * @param array<int, string> $cons
 */
function kaku_render_proscons_block( array $pros, array $cons, string $language = '' ): string {
    if ( empty( $pros ) && empty( $cons ) ) {
        return '';
    }

    [ $pros_title, $cons_title ] = kaku_proscons_labels( $language );

    $render_col = function ( string $slug, string $title, array $items ): string {
        return "<!-- wp:column {\"className\":\"kaku-{$slug}\"} -->\n"
             . "<div class=\"wp-block-column kaku-{$slug}\">"
             . "<!-- wp:heading {\"level\":4,\"className\":\"kaku-{$slug}__title\"} -->\n"
             . "<h4 class=\"wp-block-heading kaku-{$slug}__title\">" . esc_html( $title ) . "</h4>\n"
             . "<!-- /wp:heading -->\n\n"
             . "<!-- wp:list -->\n<ul class=\"wp-block-list\">" . kaku_render_list_items( $items ) . "</ul>\n<!-- /wp:list -->\n"
             . '</div>' . "\n"
             . '<!-- /wp:column -->';
    };

    return "<!-- wp:columns {\"className\":\"kaku-proscons\"} -->\n"
         . '<div class="wp-block-columns kaku-proscons">'
         . $render_col( 'pros', $pros_title, $pros )
         . $render_col( 'cons', $cons_title, $cons )
         . '</div>' . "\n"
         . "<!-- /wp:columns -->\n\n";
}

function kaku_inline_markdown( string $text ): string {
    // El texto viene de markdown plano: escapamos < > & para que cualquier HTML
    // embebido quede inerte (sanitización propia, sin depender del KSES de
    // wp_insert_post, que no corre si el autor tiene unfiltered_html). No rompe la
    // validez del bloque —Gutenberg también escapa esos caracteres en el texto, así
    // que el markup coincide— y las marcas ** * [ ] ( ), al ser ASCII, sobreviven.
    // ENT_NOQUOTES deja " y ' sin tocar, coherente con la serialización de texto de
    // Gutenberg (las comillas solo importan en atributos, que se escapan aparte).
    // ENT_SUBSTITUTE evita que una secuencia UTF-8 inválida vacíe el texto.
    $text = htmlspecialchars( $text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' );

    // **negrita**
    $text = preg_replace( '/\*\*(.+?)\*\*/', '<strong>$1</strong>', $text );
    // *cursiva*
    $text = preg_replace( '/(?<!\*)\*(?!\*)(.+?)(?<!\*)\*(?!\*)/', '<em>$1</em>', $text );
    // [texto](url) — enlaces inline; el (?<!\!) evita capturar imágenes ![alt](src)
    $text = preg_replace_callback(
        '/(?<!\!)\[([^\]]+)\]\(([^)\s]+)\)/',
        function ( $m ) {
            $href = esc_url( $m[2] );
            if ( $href === '' ) {
                return $m[0];
            }
            return '<a href="' . $href . '">' . $m[1] . '</a>';
        },
        $text
    );
    return $text;
}

/**
 * Receives images as base64 from the Kaku payload, uploads them to the WP media
 * library, and replaces the original Kaku URLs in the content with WP attachment URLs.
 * Each image gets the alt text Kaku sends with it.
 *
 * @param string                                          $content Markdown content with Kaku image URLs.
 * @param array<string, array{filename:string, data:string, mime:string, alt?:string}> $images  Map of original_url => image data.
 * @return string|WP_Error El contenido con las URLs locales, o el motivo por el que
 *                         una imagen no se pudo subir.
 */
function kaku_upload_images_from_payload( string $content, array $images ) {
    foreach ( $images as $original_url => $image ) {
        // La clave es la dirección que el artículo cita: se sustituye en el texto,
        // así que tiene que ser una URL completa y nada más.
        if ( ! is_string( $original_url ) || ! is_array( $image )
             || ! in_array( wp_parse_url( $original_url, PHP_URL_SCHEME ), [ 'http', 'https' ], true ) ) {
            continue;
        }

        // Reutilizar el attachment ya subido para esta URL de origen: en las
        // re-sincronizaciones (update) evita duplicar la media en cada guardado.
        $source_url  = esc_url_raw( $original_url );
        $existing_id = kaku_find_attachment_by_source_url( $source_url );
        if ( $existing_id ) {
            // Las imágenes del payload las genera la IA de Kaku. La marca se
            // repone también al reutilizar: el adjunto pudo subirse antes de
            // que el plugin las marcara.
            kaku_mark_ai_content( $existing_id, KAKU_AI_GENERATED );
            kaku_set_image_alt( $existing_id, $image['alt'] ?? null );

            $wp_url = wp_get_attachment_url( $existing_id );
            if ( $wp_url ) {
                $content = str_replace( $original_url, $wp_url, $content );
            }
            continue;
        }

        $b64      = isset( $image['data'] ) && is_string( $image['data'] ) ? $image['data'] : '';
        $filename = isset( $image['filename'] ) && is_string( $image['filename'] ) ? $image['filename'] : 'image';

        if ( $b64 === '' ) {
            continue;
        }

        $attachment_id = kaku_sideload_base64_image( $b64, $filename, 0 );
        if ( is_wp_error( $attachment_id ) ) {
            return $attachment_id;
        }

        // Marcar el origen para poder reutilizar el attachment en futuros updates.
        update_post_meta( $attachment_id, '_kaku_source_url', $source_url );
        kaku_mark_ai_content( $attachment_id, KAKU_AI_GENERATED );
        kaku_set_image_alt( $attachment_id, $image['alt'] ?? null );

        $wp_url = wp_get_attachment_url( $attachment_id );
        if ( $wp_url ) {
            $content = str_replace( $original_url, $wp_url, $content );
        }
    }

    return $content;
}

/**
 * Busca un attachment ya subido para una URL de origen de Kaku.
 * Devuelve el ID o 0 si no existe ninguno.
 */
function kaku_find_attachment_by_source_url( string $source_url ): int {
    $found = get_posts( [
        'post_type'        => 'attachment',
        'post_status'      => 'inherit',
        'meta_key'         => '_kaku_source_url',
        'meta_value'       => $source_url,
        'posts_per_page'   => 1,
        'fields'           => 'ids',
        'no_found_rows'    => true,
    ] );

    return empty( $found ) ? 0 : (int) $found[0];
}
