<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Encola la hoja de estilos de los bloques de contenido de Kaku (TL;DR,
 * Pros & Cons). En frontend solo cuando el contenido mostrado los usa; en el
 * editor de bloques siempre, para que el preview coincida con el frontend.
 */

/**
 * Detecta si el post usa alguno de los bloques de contenido de Kaku.
 * En posts Elementor el contenido vive en el meta _elementor_data (el
 * post_content queda vacío), por eso se inspeccionan ambos.
 */
function kaku_content_needs_block_styles( WP_Post $post ): bool {
    $classes = [ 'kaku-tldr', 'kaku-proscons', 'kaku-related-link', 'kaku-toc', 'kaku-faq', 'kaku-cta', 'kaku-disclaimer' ];

    $uses = function ( string $content ) use ( $classes ): bool {
        foreach ( $classes as $class ) {
            if ( str_contains( $content, $class ) ) {
                return true;
            }
        }

        return false;
    };

    if ( $uses( $post->post_content ) ) {
        return true;
    }

    $elementor_data = get_post_meta( $post->ID, '_elementor_data', true );

    return is_string( $elementor_data ) && $uses( $elementor_data );
}

add_action( 'wp_enqueue_scripts', function () {
    if ( ! is_singular() ) {
        return;
    }

    $post = get_post();
    if ( ! $post || ! kaku_content_needs_block_styles( $post ) ) {
        return;
    }

    wp_enqueue_style(
        'kaku-content-blocks',
        plugins_url( 'assets/content-blocks.css', KAKU_PLUGIN_FILE ),
        [],
        KAKU_PLUGIN_VERSION
    );
} );

// enqueue_block_assets llega también al iframe del canvas del editor (WP 6.3+),
// cosa que enqueue_block_editor_assets no hace. En frontend ya encola el hook
// condicional de arriba, así que aquí solo actuamos dentro del admin.
add_action( 'enqueue_block_assets', function () {
    if ( ! is_admin() ) {
        return;
    }

    wp_enqueue_style(
        'kaku-content-blocks',
        plugins_url( 'assets/content-blocks.css', KAKU_PLUGIN_FILE ),
        [],
        KAKU_PLUGIN_VERSION
    );
} );
