<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Lo que la página «Kaku» cuenta de Kaku: lo que hace el agente y, con el sitio
 * conectado, el acceso directo a cada pantalla del agente sobre este sitio.
 *
 * Todo va dentro del plugin, iconos incluidos: la página no carga nada de Kaku hasta
 * que el administrador decide conectar.
 */

/**
 * Lo que hace el agente de Kaku en la web, para quien todavía no la ha conectado.
 *
 * @return list<array{icon: string, name: string, line: string}>
 */
function kaku_agent_work(): array {
    return [
        [
            'icon' => 'write',
            'name' => __( 'Plans and writes articles', 'kaku-seo' ),
            'line' => __( 'Picks the topics that can bring you visits and publishes them on the days you choose.', 'kaku-seo' ),
        ],
        [
            'icon' => 'refresh',
            'name' => __( 'Keeps old posts current', 'kaku-seo' ),
            'line' => __( 'Proposes updates to outdated posts. You review each change before it goes live.', 'kaku-seo' ),
        ],
        [
            'icon' => 'tag',
            'name' => __( 'SEO titles and descriptions', 'kaku-seo' ),
            'line' => __( 'Fills in the missing ones and improves those that get few clicks, in Yoast, Rank Math, AIOSEO or SEOPress.', 'kaku-seo' ),
        ],
        [
            'icon' => 'image',
            'name' => __( 'Image alt text and compression', 'kaku-seo' ),
            'line' => __( 'Descriptive alt text and lighter files for your media library.', 'kaku-seo' ),
        ],
        [
            'icon' => 'link',
            'name' => __( 'Internal links', 'kaku-seo' ),
            'line' => __( 'Links related posts to each other and fixes the broken links.', 'kaku-seo' ),
        ],
        [
            'icon' => 'bag',
            'name' => __( 'WooCommerce products', 'kaku-seo' ),
            'line' => __( 'Improves product pages, which you review before they are published.', 'kaku-seo' ),
        ],
        [
            'icon' => 'translate',
            'name' => __( 'More languages', 'kaku-seo' ),
            'line' => __( 'Each extra language gets its own articles, with Polylang or WPML.', 'kaku-seo' ),
        ],
        [
            'icon' => 'pulse',
            'name' => __( 'Site health and traffic', 'kaku-seo' ),
            'line' => __( 'A weekly score with what to fix, next to your Search Console traffic.', 'kaku-seo' ),
        ],
    ];
}

/**
 * Las pantallas del agente, por la clave con la que Kaku las abre sobre este sitio
 * (`/connect/wordpress/open/{uuid}/{clave}`). Un test de Kaku comprueba que conoce
 * todas estas claves.
 *
 * @return array<string, array{icon: string, name: string}>
 */
function kaku_shortcuts(): array {
    return [
        'overview'     => [
            'icon' => 'chart',
            'name' => __( 'Overview', 'kaku-seo' ),
        ],
        'calendar'     => [
            'icon' => 'calendar',
            'name' => __( 'Content calendar', 'kaku-seo' ),
        ],
        'improvements' => [
            'icon' => 'refresh',
            'name' => __( 'Improvements', 'kaku-seo' ),
        ],
        'health'       => [
            'icon' => 'pulse',
            'name' => __( 'Site health', 'kaku-seo' ),
        ],
        'settings'     => [
            'icon' => 'sliders',
            'name' => __( 'Agent settings', 'kaku-seo' ),
        ],
    ];
}

/**
 * Dirección de Kaku que abre una pantalla sobre este sitio: Kaku lo hace antes el
 * sitio activo de la cuenta, así que el enlace no cae sobre otro sitio de la misma
 * cuenta. `connected` abre la pantalla de sitio conectado.
 */
function kaku_open_url( string $tool ): string {
    $uuid = (string) get_option( 'kaku_site_uuid', '' );

    return KAKU_BACKEND_URL . '/connect/wordpress/open/' . rawurlencode( $uuid ) . '/' . rawurlencode( $tool );
}

/**
 * Pinta uno de los iconos de la página: trazos de 24 × 24 en el color del texto.
 * Son decorativos; lo que significan lo dice el texto de al lado.
 */
function kaku_render_icon( string $icon, int $size = 18 ): void {
    $paths = [
        'write'     => [ 'M12 20h9', 'M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4Z' ],
        'tag'       => [ 'M20.6 13.4l-7.2 7.2a2 2 0 0 1-2.8 0L3 13V3h10l7.6 7.6a2 2 0 0 1 0 2.8Z', 'M7.5 7.5h.01' ],
        'link'      => [ 'M10 13a5 5 0 0 0 7.5.5l3-3a5 5 0 0 0-7-7l-1.7 1.7', 'M14 11a5 5 0 0 0-7.5-.5l-3 3a5 5 0 0 0 7 7l1.7-1.7' ],
        'refresh'   => [ 'M21 12a9 9 0 1 1-2.6-6.4L21 8', 'M21 3v5h-5' ],
        'image'     => [ 'M5 3h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Z', 'M9 9h.01', 'M21 15l-5-5L5 21' ],
        'translate' => [ 'M5 8l6 6', 'M4 14l6-6 2-3', 'M2 5h12', 'M7 2h1', 'M22 22l-5-10-5 10', 'M14 18h6' ],
        'bag'       => [ 'M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z', 'M3 6h18', 'M16 10a4 4 0 0 1-8 0' ],
        'chart'     => [ 'M3 3v18h18', 'M7 15l4-4 3 3 6-6' ],
        'check'     => [ 'm5 12 5 5L20 7' ],
        'external'  => [ 'M15 3h6v6', 'M10 14 21 3', 'M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6' ],
        'arrow'     => [ 'M5 12h14', 'm13 6 6 6-6 6' ],
        'calendar'  => [ 'M8 2v4', 'M16 2v4', 'M3 10h18', 'M5 4h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2Z' ],
        'pulse'     => [ 'M22 12h-4l-3 9L9 3l-3 9H2' ],
        'sliders'   => [ 'M4 21v-7', 'M4 10V3', 'M12 21v-9', 'M12 8V3', 'M20 21v-5', 'M20 12V3', 'M1 14h6', 'M9 8h6', 'M17 16h6' ],
    ];

    if ( ! isset( $paths[ $icon ] ) ) {
        return;
    }
    ?>
    <svg width="<?php echo esc_attr( (string) $size ); ?>" height="<?php echo esc_attr( (string) $size ); ?>" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
        <?php foreach ( $paths[ $icon ] as $d ) : ?>
            <path d="<?php echo esc_attr( $d ); ?>"></path>
        <?php endforeach; ?>
    </svg>
    <?php
}
