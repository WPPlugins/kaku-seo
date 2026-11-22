<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Los bloques de los artículos del agente de Kaku: índice, tabla, preguntas frecuentes,
 * vídeo, llamada a la acción y aviso fijo. Como el TL;DR y los Pros/Contras, cada
 * uno llega en el markdown como un contenedor que abre con su línea literal y
 * cierra con `:::`, y se pinta con bloques core válidos más una clase `kaku-*`
 * para la hoja de estilos del plugin.
 *
 *     :::toc            índice de las secciones H2 del artículo; sin contenido
 *     :::table          filas `| a | b |`; la primera es la cabecera, la de guiones se ignora
 *     :::faq            `Q: pregunta` y `A: respuesta`; las líneas siguientes amplían la respuesta
 *     :::video          una línea con la dirección de un vídeo de YouTube
 *     :::cta            primera línea el título, luego el texto y `[Botón](https://…)`
 *     :::disclaimer     párrafos del aviso
 *
 * El backend no los manda a un plugin que no los conoce: los convierte antes en
 * bloques de siempre (App\Support\ArticleDialect).
 */

/** Los contenedores de este fichero. */
const KAKU_ARTICLE_CONTAINERS = [ 'toc', 'table', 'faq', 'video', 'cta', 'disclaimer' ];

/**
 * Las líneas de un contenedor que abre en `$start`, sin las de apertura y cierre,
 * y la línea donde sigue el artículo. Un contenedor sin cerrar llega hasta el final.
 *
 * @param array<int, string> $lines
 * @return array{0: array<int, string>, 1: int}
 */
function kaku_container_lines( array $lines, int $start ): array {
    $inner = [];
    $count = count( $lines );
    $j     = $start + 1;

    while ( $j < $count ) {
        if ( trim( $lines[ $j ] ) === ':::' ) {
            return [ $inner, $j + 1 ];
        }
        $inner[] = $lines[ $j ];
        $j++;
    }

    return [ $inner, $j ];
}

/**
 * Los anclajes de las secciones H2, en el orden del artículo, para que el índice
 * enlace a cada una. Únicos aunque dos secciones se llamen igual.
 *
 * @param array<int, string> $lines
 * @return list<array{text: string, anchor: string}>
 */
function kaku_heading_anchors( array $lines ): array {
    $anchors = [];
    $used    = [];
    $in_container = false;

    foreach ( $lines as $line ) {
        $t = trim( $line );

        if ( $in_container ) {
            $in_container = $t !== ':::';
            continue;
        }

        if ( str_starts_with( $t, ':::' ) && $t !== ':::' ) {
            $in_container = true;
            continue;
        }

        if ( ! str_starts_with( $line, '## ' ) ) {
            continue;
        }

        $text = trim( wp_strip_all_tags( kaku_inline_markdown( substr( $line, 3 ) ) ) );
        $base = sanitize_title( $text );
        if ( $base === '' ) {
            $base = 'section';
        }

        $anchor = $base;
        $n      = 2;
        while ( isset( $used[ $anchor ] ) ) {
            $anchor = $base . '-' . $n;
            $n++;
        }
        $used[ $anchor ] = true;

        $anchors[] = [ 'text' => $text, 'anchor' => $anchor ];
    }

    return $anchors;
}

/** El rótulo del índice en el idioma del artículo, con el inglés de reserva. */
function kaku_toc_label( string $language ): string {
    $labels = [
        'en' => 'In this article',
        'es' => 'En este artículo',
        'ca' => 'En aquest article',
        'fr' => 'Dans cet article',
        'de' => 'In diesem Artikel',
        'it' => 'In questo articolo',
        'pt' => 'Neste artigo',
        'nl' => 'In dit artikel',
    ];

    $key = strtolower( substr( $language, 0, 2 ) );

    return $labels[ $key ] ?? $labels['en'];
}

/** @param list<array{text: string, anchor: string}> $anchors */
function kaku_render_toc_block( array $anchors, string $language ): string {
    if ( empty( $anchors ) ) {
        return '';
    }

    $items = implode( '', array_map(
        fn( $a ) => "<!-- wp:list-item -->\n<li><a href=\"#" . esc_attr( $a['anchor'] ) . '">' . esc_html( $a['text'] ) . "</a></li>\n<!-- /wp:list-item -->",
        $anchors
    ) );

    return "<!-- wp:group {\"className\":\"kaku-toc\"} -->\n"
         . '<div class="wp-block-group kaku-toc">'
         . "<!-- wp:heading {\"level\":4,\"className\":\"kaku-toc__title\"} -->\n"
         . '<h4 class="wp-block-heading kaku-toc__title">' . esc_html( kaku_toc_label( $language ) ) . "</h4>\n"
         . "<!-- /wp:heading -->\n\n"
         . "<!-- wp:list -->\n<ul class=\"wp-block-list\">{$items}</ul>\n<!-- /wp:list -->\n"
         . "</div>\n"
         . "<!-- /wp:group -->\n\n";
}

/**
 * Las celdas de una fila `| a | b |`, o null si la línea no es una fila o es la de
 * guiones que separa la cabecera.
 *
 * @return array<int, string>|null
 */
function kaku_table_row( string $line ): ?array {
    $t = trim( $line );
    if ( ! str_starts_with( $t, '|' ) ) {
        return null;
    }

    $t = trim( $t, '|' );
    if ( preg_match( '/^\s*:?-{3,}:?\s*(\|\s*:?-{3,}:?\s*)*$/', $t ) ) {
        return null;
    }

    return array_map( 'trim', explode( '|', $t ) );
}

/** @param array<int, string> $lines */
function kaku_render_table_block( array $lines ): string {
    $rows = array_values( array_filter( array_map( 'kaku_table_row', $lines ), fn( $r ) => $r !== null ) );
    if ( count( $rows ) < 2 ) {
        return '';
    }

    $header  = array_shift( $rows );
    $columns = count( $header );
    $cells   = function ( array $row, string $tag ) use ( $columns ): string {
        $row = array_pad( array_slice( $row, 0, $columns ), $columns, '' );

        return '<tr>' . implode( '', array_map( fn( $c ) => "<{$tag}>" . kaku_inline_markdown( $c ) . "</{$tag}>", $row ) ) . '</tr>';
    };

    return "<!-- wp:table -->\n"
         . '<figure class="wp-block-table"><table class="has-fixed-layout">'
         . '<thead>' . $cells( $header, 'th' ) . '</thead>'
         . '<tbody>' . implode( '', array_map( fn( $r ) => $cells( $r, 'td' ), $rows ) ) . '</tbody>'
         . "</table></figure>\n"
         . "<!-- /wp:table -->\n\n";
}

/**
 * Las preguntas y respuestas de un contenedor `:::faq`, en markdown de línea.
 *
 * @param array<int, string> $lines
 * @return list<array{question: string, answer: list<string>}>
 */
function kaku_faq_pairs( array $lines ): array {
    $pairs   = [];
    $current = null;

    foreach ( $lines as $line ) {
        $t = trim( $line );
        if ( $t === '' ) {
            continue;
        }

        if ( preg_match( '/^Q:\s*(.+)$/u', $t, $m ) ) {
            if ( $current !== null && ! empty( $current['answer'] ) ) {
                $pairs[] = $current;
            }
            $current = [ 'question' => $m[1], 'answer' => [] ];
            continue;
        }

        if ( $current === null ) {
            continue;
        }

        $current['answer'][] = preg_match( '/^A:\s*(.+)$/u', $t, $m ) ? $m[1] : $t;
    }

    if ( $current !== null && ! empty( $current['answer'] ) ) {
        $pairs[] = $current;
    }

    return $pairs;
}

/** @param array<int, string> $lines */
function kaku_render_faq_block( array $lines ): string {
    $pairs = kaku_faq_pairs( $lines );
    if ( empty( $pairs ) ) {
        return '';
    }

    $details = implode( '', array_map( function ( $pair ) {
        $answer = implode( '', array_map(
            fn( $p ) => "<!-- wp:paragraph -->\n<p>" . kaku_inline_markdown( $p ) . "</p>\n<!-- /wp:paragraph -->",
            $pair['answer']
        ) );

        return "<!-- wp:details -->\n<details class=\"wp-block-details\"><summary>" . kaku_inline_markdown( $pair['question'] ) . "</summary>{$answer}</details>\n<!-- /wp:details -->";
    }, $pairs ) );

    return "<!-- wp:group {\"className\":\"kaku-faq\"} -->\n"
         . "<div class=\"wp-block-group kaku-faq\">{$details}</div>\n"
         . "<!-- /wp:group -->\n\n";
}

/** El identificador de un vídeo de YouTube, o null si la dirección no es de uno. */
function kaku_youtube_id( string $url ): ?string {
    $patterns = [
        '#^https?://(?:www\.|m\.)?youtube\.com/watch\?(?:[^\s]*&)?v=([A-Za-z0-9_-]{11})(?:[&\#][^\s]*)?$#',
        '#^https?://youtu\.be/([A-Za-z0-9_-]{11})(?:[?\#][^\s]*)?$#',
        '#^https?://(?:www\.)?youtube\.com/(?:embed|shorts)/([A-Za-z0-9_-]{11})(?:[?\#][^\s]*)?$#',
    ];

    foreach ( $patterns as $pattern ) {
        if ( preg_match( $pattern, trim( $url ), $m ) ) {
            return $m[1];
        }
    }

    return null;
}

/** @param array<int, string> $lines */
function kaku_render_video_block( array $lines ): string {
    $url = '';
    foreach ( $lines as $line ) {
        if ( trim( $line ) !== '' ) {
            $url = trim( $line );
            break;
        }
    }

    $id = kaku_youtube_id( $url );
    if ( $id === null ) {
        return '';
    }

    $watch = 'https://www.youtube.com/watch?v=' . $id;

    return "<!-- wp:embed {\"url\":\"{$watch}\",\"type\":\"video\",\"providerNameSlug\":\"youtube\",\"responsive\":true,\"className\":\"wp-embed-aspect-16-9 wp-has-aspect-ratio\"} -->\n"
         . '<figure class="wp-block-embed is-type-video is-provider-youtube wp-block-embed-youtube wp-embed-aspect-16-9 wp-has-aspect-ratio"><div class="wp-block-embed__wrapper">' . "\n"
         . $watch . "\n"
         . "</div></figure>\n"
         . "<!-- /wp:embed -->\n\n";
}

/** @param array<int, string> $lines */
function kaku_render_cta_block( array $lines ): string {
    $title  = '';
    $texts  = [];
    $button = null;

    foreach ( $lines as $line ) {
        $t = trim( $line );
        if ( $t === '' ) {
            continue;
        }

        if ( $button === null && preg_match( '/^\[([^\]]+)\]\(([^)\s]+)\)$/', $t, $m ) ) {
            $href = esc_url( $m[2], [ 'http', 'https' ] );
            if ( $href !== '' ) {
                $button = [ 'label' => $m[1], 'href' => $href ];
            }
            continue;
        }

        if ( $title === '' ) {
            $title = $t;
        } else {
            $texts[] = $t;
        }
    }

    if ( $title === '' ) {
        return '';
    }

    $body = "<!-- wp:paragraph {\"className\":\"kaku-cta__title\"} -->\n<p class=\"kaku-cta__title\">" . kaku_inline_markdown( $title ) . "</p>\n<!-- /wp:paragraph -->";

    foreach ( $texts as $text ) {
        $body .= "\n\n<!-- wp:paragraph -->\n<p>" . kaku_inline_markdown( $text ) . "</p>\n<!-- /wp:paragraph -->";
    }

    if ( $button !== null ) {
        $body .= "\n\n<!-- wp:buttons -->\n<div class=\"wp-block-buttons\"><!-- wp:button -->\n"
               . '<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="' . $button['href'] . '">' . esc_html( $button['label'] ) . "</a></div>\n"
               . "<!-- /wp:button --></div>\n<!-- /wp:buttons -->";
    }

    return "<!-- wp:group {\"className\":\"kaku-cta\"} -->\n"
         . "<div class=\"wp-block-group kaku-cta\">{$body}</div>\n"
         . "<!-- /wp:group -->\n\n";
}

/** @param array<int, string> $lines */
function kaku_render_disclaimer_block( array $lines ): string {
    $paragraphs = array_values( array_filter( array_map( 'trim', $lines ), fn( $t ) => $t !== '' ) );
    if ( empty( $paragraphs ) ) {
        return '';
    }

    $body = implode( '', array_map(
        fn( $p ) => "<!-- wp:paragraph -->\n<p>" . kaku_inline_markdown( $p ) . "</p>\n<!-- /wp:paragraph -->",
        $paragraphs
    ) );

    return "<!-- wp:group {\"className\":\"kaku-disclaimer\"} -->\n"
         . "<div class=\"wp-block-group kaku-disclaimer\">{$body}</div>\n"
         . "<!-- /wp:group -->\n\n";
}

/**
 * Pinta un contenedor de este fichero.
 *
 * @param array<int, string> $inner
 * @param list<array{text: string, anchor: string}> $anchors
 */
function kaku_render_article_container( string $name, array $inner, array $anchors, string $language ): string {
    switch ( $name ) {
        case 'toc':
            return kaku_render_toc_block( $anchors, $language );
        case 'table':
            return kaku_render_table_block( $inner );
        case 'faq':
            return kaku_render_faq_block( $inner );
        case 'video':
            return kaku_render_video_block( $inner );
        case 'cta':
            return kaku_render_cta_block( $inner );
        case 'disclaimer':
            return kaku_render_disclaimer_block( $inner );
        default:
            return '';
    }
}
