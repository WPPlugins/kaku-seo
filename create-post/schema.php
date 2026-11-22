<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Los datos estructurados de los artículos que crea Kaku, en el <head> de su vista
 * individual:
 *
 * - FAQPage con las preguntas frecuentes que el artículo enseña, siempre que las
 *   tenga. Se leen de su contenido en cada vista (kaku_content_faq).
 * - Article, solo en un sitio sin plugin SEO: Yoast, Rank Math, AIOSEO y SEOPress ya
 *   pintan el suyo de cada entrada, y dos Article de la misma página se contradicen.
 *
 * Una entrada protegida con contraseña no lleva ninguno mientras el visitante no
 * la haya dado: el <head> enseñaría lo que la página guarda tras el formulario.
 *
 * Como el marcado del contenido de IA, va en el <head> y nunca dentro de
 * `post_content`.
 */

/** La entrada la creó Kaku como artículo: se le pintan sus datos estructurados. */
const KAKU_ARTICLE_META = '_kaku_article';

/** Marca la entrada recién creada como artículo de Kaku. */
function kaku_save_article_schema( int $post_id ): void {
    update_post_meta( $post_id, KAKU_ARTICLE_META, '1' );
}

/**
 * Un texto de WordPress como valor del JSON-LD: sin etiquetas, con las entidades
 * resueltas y los espacios juntados. El JSON-LD no se lee como HTML, así que el
 * `&amp;` con el que se guardan el nombre del sitio y los textos escapados, o el
 * `&#8217;` que pone wptexturize en un título, llegarían tal cual a Google.
 */
function kaku_schema_text( string $html ): string {
    $text      = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
    $collapsed = preg_replace( '/\s+/u', ' ', $text );

    return trim( is_string( $collapsed ) ? $collapsed : $text );
}

/**
 * Los bloques de desplegable de las preguntas frecuentes: los que cuelgan, a
 * cualquier profundidad, de un grupo con la clase `kaku-faq`, que es como las
 * pinta la creación del artículo (kaku_render_faq_block). El cliente puede haber
 * metido el grupo dentro de otro bloque, o añadirle clases.
 *
 * @param array<int, array<string, mixed>> $blocks
 * @return list<array<string, mixed>>
 */
function kaku_faq_details_blocks( array $blocks, bool $in_faq = false ): array {
    $found = [];

    foreach ( $blocks as $block ) {
        $name = $block['blockName'] ?? null;

        if ( $in_faq && $name === 'core/details' ) {
            $found[] = $block;
            continue;
        }

        $classes = preg_split( '/\s+/', (string) ( $block['attrs']['className'] ?? '' ) );
        $is_faq  = $name === 'core/group' && in_array( 'kaku-faq', (array) $classes, true );

        $found = array_merge( $found, kaku_faq_details_blocks( $block['innerBlocks'] ?? [], $in_faq || $is_faq ) );
    }

    return $found;
}

/**
 * El texto de un bloque y de los que lleva dentro, en el orden en que se leen.
 *
 * @param array<string, mixed> $block
 */
function kaku_block_plain_text( array $block ): string {
    $parts = [];
    $inner = 0;

    foreach ( $block['innerContent'] ?? [] as $chunk ) {
        if ( is_string( $chunk ) ) {
            $parts[] = kaku_schema_text( $chunk );
        } elseif ( isset( $block['innerBlocks'][ $inner ] ) ) {
            $parts[] = kaku_block_plain_text( $block['innerBlocks'][ $inner ] );
            $inner++;
        }
    }

    return implode( ' ', array_filter( $parts, fn( $part ) => $part !== '' ) );
}

/**
 * Las preguntas frecuentes que la entrada enseña hoy, en texto llano. Se leen del
 * contenido y no de una copia guardada al publicar: Google exige que el FAQPage
 * coincida con lo que se ve, y el cliente o Content Refresh pueden cambiar o
 * quitar esas preguntas después. Un desplegable sin pregunta o sin respuesta no
 * cuenta.
 *
 * @return list<array{question: string, answer: string}>
 */
function kaku_content_faq( string $content ): array {
    // Sin el grupo no hay nada que leer, y la entrada se ahorra el análisis de
    // sus bloques.
    if ( strpos( $content, 'kaku-faq' ) === false ) {
        return [];
    }

    $faq = [];
    foreach ( kaku_faq_details_blocks( parse_blocks( $content ) ) as $details ) {
        if ( ! preg_match( '#<summary\b[^>]*>(.*?)</summary>#is', (string) ( $details['innerHTML'] ?? '' ), $m ) ) {
            continue;
        }

        // La respuesta es todo lo que el desplegable enseña al abrirse.
        $details['innerContent'] = array_map(
            fn( $chunk ) => is_string( $chunk ) ? (string) preg_replace( '#<summary\b[^>]*>.*?</summary>#is', '', $chunk ) : $chunk,
            $details['innerContent'] ?? []
        );

        $question = kaku_schema_text( $m[1] );
        $answer   = kaku_block_plain_text( $details );

        if ( $question !== '' && $answer !== '' ) {
            $faq[] = [ 'question' => $question, 'answer' => $answer ];
        }
    }

    return $faq;
}

/** @return array<string, mixed>|null */
function kaku_faq_schema( WP_Post $post ): ?array {
    $questions = array_map(
        fn( $pair ) => [
            '@type'          => 'Question',
            'name'           => $pair['question'],
            'acceptedAnswer' => [ '@type' => 'Answer', 'text' => $pair['answer'] ],
        ],
        kaku_content_faq( (string) $post->post_content )
    );

    if ( empty( $questions ) ) {
        return null;
    }

    return [
        '@context'   => 'https://schema.org',
        '@type'      => 'FAQPage',
        'mainEntity' => $questions,
    ];
}

/** @return array<string, mixed>|null */
function kaku_article_schema( WP_Post $post ): ?array {
    if ( kaku_has_seo_plugin() ) {
        return null;
    }

    $schema = [
        '@context'      => 'https://schema.org',
        '@type'         => 'Article',
        'headline'      => kaku_schema_text( get_the_title( $post ) ),
        'datePublished' => get_post_time( 'c', true, $post ),
        'dateModified'  => get_post_modified_time( 'c', true, $post ),
        'publisher'     => [ '@type' => 'Organization', 'name' => kaku_schema_text( (string) get_bloginfo( 'name' ) ) ],
    ];

    $url = get_permalink( $post );
    if ( is_string( $url ) && $url !== '' ) {
        $schema['mainEntityOfPage'] = $url;
    }

    $author = kaku_schema_text( (string) get_the_author_meta( 'display_name', (int) $post->post_author ) );
    if ( $author !== '' ) {
        $schema['author'] = [ '@type' => 'Person', 'name' => $author ];
    }

    $image = get_the_post_thumbnail_url( $post, 'full' );
    if ( is_string( $image ) && $image !== '' ) {
        $schema['image'] = $image;
    }

    return $schema;
}

function kaku_print_article_schema(): void {
    if ( ! is_singular() ) {
        return;
    }

    $post = get_post( get_queried_object_id() );
    if ( ! $post instanceof WP_Post
         || get_post_meta( $post->ID, KAKU_ARTICLE_META, true ) !== '1'
         || post_password_required( $post ) ) {
        return;
    }

    foreach ( [ kaku_article_schema( $post ), kaku_faq_schema( $post ) ] as $schema ) {
        if ( $schema === null ) {
            continue;
        }

        // JSON_HEX_TAG: ningún "<" de un valor puede cerrar la etiqueta <script>.
        wp_print_inline_script_tag(
            wp_json_encode( $schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG ),
            [ 'type' => 'application/ld+json' ]
        );
    }
}
add_action( 'wp_head', 'kaku_print_article_schema' );
