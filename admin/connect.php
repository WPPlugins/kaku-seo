<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Página «Kaku» del escritorio y conexión del sitio desde WordPress.
 *
 * Sin credenciales —instalado desde el directorio, o un ZIP cuyo código ya no
 * vale— el plugin no habla con Kaku hasta que un administrador pulsa
 * «Connect to Kaku». El botón lleva a Kaku, que pide entrar o crear la cuenta,
 * enseña qué web se va a conectar y devuelve aquí el código de activación de ese
 * sitio, que se canjea con la activación de siempre (`kaku_activation_validation`).
 *
 * El `state` que viaja de ida y vuelta lo genera este WordPress para el usuario que
 * pulsó el botón: una vuelta que no lo traiga no se canjea, así que un enlace ajeno
 * no puede conectar el sitio a otra cuenta.
 */

define( 'KAKU_ADMIN_PAGE', 'kaku' );
define( 'KAKU_ADMIN_SCREEN', 'toplevel_page_kaku' );
define( 'KAKU_CONNECT_STATE_TTL', HOUR_IN_SECONDS );

/** ¿Tiene el sitio las credenciales con las que Kaku le habla? */
function kaku_is_connected(): bool {
    return (bool) get_option( 'kaku_api_key' ) && (bool) get_option( 'kaku_site_uuid' );
}

function kaku_admin_page_url( array $args = [] ): string {
    return add_query_arg( $args, admin_url( 'admin.php?page=' . KAKU_ADMIN_PAGE ) );
}

/**
 * La K del logo en negro: WordPress recolorea el icono del menú con el tema del
 * escritorio. Está dibujada sobre los 20 px a los que WordPress pinta el icono, con
 * el palo y los extremos en píxeles enteros para que no se vean borrosos, y con 15 px
 * de alto, como los iconos del resto del menú.
 */
function kaku_menu_icon(): string {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="black" d="M4 3v15h3v-5.39l1.31-1.64L13.61 18h3.52L10.28 8.91 16.66 3h-3.47L7 8.95V3z"/></svg>';

    // WordPress solo recolorea los iconos de menú que recibe como SVG en base64.
    // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
    return 'data:image/svg+xml;base64,' . base64_encode( $svg );
}

function kaku_register_admin_page(): void {
    add_menu_page(
        __( 'Kaku', 'kaku-seo' ),
        __( 'Kaku', 'kaku-seo' ),
        'manage_options',
        KAKU_ADMIN_PAGE,
        'kaku_render_admin_page',
        kaku_menu_icon()
    );
}
add_action( 'admin_menu', 'kaku_register_admin_page' );

function kaku_enqueue_admin_styles( string $hook_suffix ): void {
    if ( ! in_array( $hook_suffix, [ KAKU_ADMIN_SCREEN, 'index.php', 'plugins.php' ], true ) ) {
        return;
    }

    wp_enqueue_style( 'kaku-admin', plugins_url( 'assets/admin.css', KAKU_PLUGIN_FILE ), [], KAKU_PLUGIN_VERSION );
}
add_action( 'admin_enqueue_scripts', 'kaku_enqueue_admin_styles' );

// ─── Conectar ────────────────────────────────────────────────────────────────

/** Clave del `state` de la conexión en curso, una por usuario de WordPress. */
function kaku_connect_state_key(): string {
    return 'kaku_connect_state_' . get_current_user_id();
}

/**
 * Dirección de Kaku a la que lleva el botón: la web que se conecta, a dónde volver
 * y el `state` que la vuelta tiene que traer de regreso.
 *
 * La web va por su dirección pública (la de los ajustes, «Dirección del sitio»), no
 * por la del núcleo: con el núcleo en una carpeta (`/wp`), la web sigue en la raíz
 * del dominio. Se lee del ajuste y no con `home_url()`, que WPML reescribe también
 * en el escritorio con el idioma de la petición (`/en`), y Kaku la tomaría por una
 * web metida en una carpeta.
 */
function kaku_connect_url( string $state ): string {
    $params = [
        'site_url'   => untrailingslashit( (string) get_option( 'home' ) ),
        'return_url' => kaku_admin_page_url(),
        'name'       => html_entity_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ),
        'state'      => $state,
        'v'          => KAKU_PLUGIN_VERSION,
    ];

    return add_query_arg( array_map( 'rawurlencode', $params ), KAKU_BACKEND_URL . '/connect/wordpress' );
}

/** Abre una conexión: guarda el `state` y devuelve a dónde llevar al administrador. */
function kaku_begin_connect(): string {
    $state = wp_generate_password( 32, false, false );
    set_transient( kaku_connect_state_key(), $state, KAKU_CONNECT_STATE_TTL );

    return kaku_connect_url( $state );
}

/** Deja salir hacia Kaku la redirección del botón, y nada más. */
function kaku_allow_redirect_to_kaku( array $hosts ): array {
    $host = wp_parse_url( KAKU_BACKEND_URL, PHP_URL_HOST );

    if ( is_string( $host ) && '' !== $host ) {
        $hosts[] = $host;
    }

    return $hosts;
}

function kaku_handle_connect_request(): void {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( esc_html__( 'Sorry, you are not allowed to connect this site to Kaku.', 'kaku-seo' ), 403 );
    }

    check_admin_referer( 'kaku_connect' );

    add_filter( 'allowed_redirect_hosts', 'kaku_allow_redirect_to_kaku' );
    wp_safe_redirect( kaku_begin_connect() );
    exit;
}
add_action( 'admin_post_kaku_connect', 'kaku_handle_connect_request' );

/**
 * Canjea la vuelta de Kaku. Comprueba que trae el `state` de la conexión que abrió
 * este usuario, que solo vale una vez, y conecta con el código del sitio. Cualquier
 * fallo queda como motivo en la página.
 *
 * @param array<string, string> $query `kaku_state`, `kaku_uuid` y `kaku_token`, ya saneados.
 */
function kaku_complete_connect( array $query ): void {
    $read = static function ( string $key ) use ( $query ): string {
        return isset( $query[ $key ] ) && is_string( $query[ $key ] ) ? $query[ $key ] : '';
    };

    $state    = $read( 'kaku_state' );
    $uuid     = $read( 'kaku_uuid' );
    $token    = $read( 'kaku_token' );
    $expected = get_transient( kaku_connect_state_key() );

    delete_transient( kaku_connect_state_key() );

    if ( ! is_string( $expected ) || '' === $expected || '' === $state || ! hash_equals( $expected, $state ) ) {
        kaku_set_connect_error( __( 'The connection link has expired or was not started from this site. Click Connect to Kaku to try again.', 'kaku-seo' ) );
        return;
    }

    if ( kaku_is_connected() ) {
        return;
    }

    if ( ! preg_match( '/^[0-9a-f-]{36}$/i', $uuid ) || ! preg_match( '/^[A-Za-z0-9]{20,100}$/', $token ) ) {
        kaku_set_connect_error( __( 'Kaku sent back an invalid connection code. Click Connect to Kaku to try again.', 'kaku-seo' ) );
        return;
    }

    kaku_activation_validation( $uuid, $token );
}

/**
 * La vuelta de Kaku llega a la página «Kaku» con el código en la dirección. Se
 * canjea antes de pintar nada y se redirige a la página limpia, para que el código
 * no se quede en el historial del navegador.
 */
function kaku_handle_connect_return(): void {
    // La vuelta la autentica el `state` de la conexión de este usuario, no un nonce:
    // la firma Kaku, que no puede generar nonces de este WordPress.
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    if ( ! isset( $_GET['kaku_state'] ) || ! current_user_can( 'manage_options' ) ) {
        return;
    }

    $query = [];

    foreach ( [ 'kaku_state', 'kaku_uuid', 'kaku_token' ] as $key ) {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $query[ $key ] = isset( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
    }

    kaku_complete_connect( $query );

    wp_safe_redirect( kaku_admin_page_url() );
    exit;
}
add_action( 'load-' . KAKU_ADMIN_SCREEN, 'kaku_handle_connect_return' );

/**
 * Desconecta el sitio a petición de un administrador: avisa a Kaku y retira de
 * WordPress las credenciales, conteste Kaku o no. Es también la salida cuando el
 * sitio se borró en Kaku sin que el plugin se enterara (por ejemplo, porque un plugin
 * de seguridad bloqueó el aviso): sin ella, la página seguiría diciendo que está
 * conectado y no habría forma de volver a conectarlo.
 */
function kaku_disconnect_site(): void {
    kaku_notify_disconnect();
    kaku_forget_connection();
    delete_option( 'kaku_connect_error' );
}

function kaku_handle_disconnect_request(): void {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( esc_html__( 'Sorry, you are not allowed to disconnect this site from Kaku.', 'kaku-seo' ), 403 );
    }

    check_admin_referer( 'kaku_disconnect' );

    kaku_disconnect_site();

    wp_safe_redirect( kaku_admin_page_url() );
    exit;
}
add_action( 'admin_post_kaku_disconnect', 'kaku_handle_disconnect_request' );

// ─── Página ─────────────────────────────────────────────────────────────────

function kaku_render_admin_page(): void {
    if ( ! current_user_can( 'manage_options' ) ) {
        return;
    }

    ?>
    <div class="wrap kaku-admin">
        <h1 class="kaku-admin__title">
            <img src="<?php echo esc_url( plugins_url( 'assets/icon.svg', KAKU_PLUGIN_FILE ) ); ?>" alt="" width="28" height="28">
            <?php esc_html_e( 'Kaku', 'kaku-seo' ); ?>
        </h1>

        <?php
        if ( kaku_is_connected() ) {
            kaku_render_connected_page();
        } else {
            kaku_render_connect_page( (string) get_option( 'kaku_connect_error', '' ) );
        }
        ?>
    </div>
    <?php
}

/**
 * Sin conectar, la página presenta Kaku a quien acaba de instalar el plugin desde el
 * directorio —qué hace el agente y cómo funciona— y termina en el botón de conectar.
 */
function kaku_render_connect_page( string $error ): void {
    $steps = [
        [
            'title' => __( 'Connect', 'kaku-seo' ),
            'text'  => __( 'Create your Kaku account or sign in. You return here with the site connected.', 'kaku-seo' ),
        ],
        [
            'title' => __( 'Try Kaku for 7 days', 'kaku-seo' ),
            'text'  => __( 'Kaku plans start with a 7-day trial for each site. Cancel in Kaku before it ends and you are not charged.', 'kaku-seo' ),
        ],
        [
            'title' => __( 'Let the agent work', 'kaku-seo' ),
            'text'  => __( 'It plans the month, publishes on your schedule and leaves the bigger changes for you to review. The plugin applies its work here.', 'kaku-seo' ),
        ],
    ];
    ?>
    <div class="kaku-admin__panel">
        <div class="kaku-admin__hero">
            <p class="kaku-admin__eyebrow"><?php esc_html_e( 'AI SEO agent for WordPress', 'kaku-seo' ); ?></p>
            <h2><?php esc_html_e( 'Kaku writes new articles for this site and keeps the ones you already have in shape.', 'kaku-seo' ); ?></h2>
        </div>

        <div class="kaku-admin__section">
            <h3><?php esc_html_e( 'What the agent does', 'kaku-seo' ); ?></h3>
            <ul class="kaku-admin__tools">
                <?php foreach ( kaku_agent_work() as $tool ) : ?>
                    <li>
                        <span class="kaku-admin__icon"><?php kaku_render_icon( $tool['icon'] ); ?></span>
                        <span>
                            <strong><?php echo esc_html( $tool['name'] ); ?></strong>
                            <span class="kaku-admin__muted"><?php echo esc_html( $tool['line'] ); ?></span>
                        </span>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>

        <div class="kaku-admin__section">
            <h3><?php esc_html_e( 'How it works', 'kaku-seo' ); ?></h3>
            <ol class="kaku-admin__steps">
                <?php foreach ( $steps as $step ) : ?>
                    <li>
                        <strong><?php echo esc_html( $step['title'] ); ?></strong>
                        <span class="kaku-admin__muted"><?php echo esc_html( $step['text'] ); ?></span>
                    </li>
                <?php endforeach; ?>
            </ol>
        </div>

        <div class="kaku-admin__section">
            <?php if ( '' !== $error ) : ?>
                <div class="notice notice-error inline kaku-admin__error">
                    <p><strong><?php esc_html_e( 'Kaku could not connect.', 'kaku-seo' ); ?></strong></p>
                    <p><?php echo esc_html( $error ); ?></p>
                </div>
            <?php endif; ?>

            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="kaku-admin__connect">
                <input type="hidden" name="action" value="kaku_connect">
                <?php wp_nonce_field( 'kaku_connect' ); ?>
                <button type="submit" class="kaku-admin__cta">
                    <?php esc_html_e( 'Connect to Kaku', 'kaku-seo' ); ?>
                    <?php kaku_render_icon( 'arrow', 16 ); ?>
                </button>
                <span class="kaku-admin__muted"><?php esc_html_e( 'Create an account or sign in', 'kaku-seo' ); ?></span>
            </form>

            <p class="kaku-admin__privacy">
                <?php esc_html_e( 'Connecting shares this site\'s address and name with Kaku, along with technical details: the WordPress, PHP and database versions, the web server and its limits, the plugins Kaku works with, and the site\'s languages, categories and tags. While the agent is on, Kaku reads your posts, pages, products and images to plan and carry out its work.', 'kaku-seo' ); ?>
                <a href="<?php echo esc_url( KAKU_BACKEND_URL . '/legal/privacy' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Privacy policy', 'kaku-seo' ); ?></a>
            </p>
        </div>
    </div>
    <?php
}

/**
 * Conectado, la página lleva a cada pantalla del agente ya sobre este sitio, y aparta
 * la desconexión de lo que se hace a diario.
 */
function kaku_render_connected_page(): void {
    $site_name = (string) get_option( 'kaku_site_name', '' );
    ?>
    <div class="kaku-admin__panel">
        <div class="kaku-admin__status">
            <span class="kaku-admin__status-icon"><?php kaku_render_icon( 'check', 20 ); ?></span>
            <div>
                <h2><?php esc_html_e( 'This site is connected to Kaku', 'kaku-seo' ); ?></h2>
                <?php if ( '' !== $site_name ) : ?>
                    <p class="kaku-admin__muted">
                        <?php esc_html_e( 'Site name in Kaku:', 'kaku-seo' ); ?>
                        <strong><?php echo esc_html( $site_name ); ?></strong>
                    </p>
                <?php endif; ?>
            </div>
        </div>

        <div class="kaku-admin__section">
            <h3><?php esc_html_e( 'Open Kaku', 'kaku-seo' ); ?></h3>
            <p class="kaku-admin__muted"><?php esc_html_e( 'Each link opens Kaku in a new tab, on this site.', 'kaku-seo' ); ?></p>
            <ul class="kaku-admin__shortcuts">
                <?php foreach ( kaku_shortcuts() as $key => $tool ) : ?>
                    <li>
                        <a href="<?php echo esc_url( kaku_open_url( $key ) ); ?>" target="_blank" rel="noopener noreferrer">
                            <span class="kaku-admin__icon"><?php kaku_render_icon( $tool['icon'] ); ?></span>
                            <span class="kaku-admin__shortcut-name"><?php echo esc_html( $tool['name'] ); ?></span>
                            <span class="kaku-admin__external"><?php kaku_render_icon( 'external', 14 ); ?></span>
                            <span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'kaku-seo' ); ?></span>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
    </div>

    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="kaku-admin__disconnect">
        <input type="hidden" name="action" value="kaku_disconnect">
        <?php wp_nonce_field( 'kaku_disconnect' ); ?>
        <button type="submit" class="kaku-admin__disconnect-button"><?php esc_html_e( 'Disconnect', 'kaku-seo' ); ?></button>
        <p class="kaku-admin__muted">
            <?php esc_html_e( 'Kaku will stop sending changes to this site. Content already published stays as it is, and you can connect it again, to this or another Kaku account, at any time.', 'kaku-seo' ); ?>
        </p>
    </form>
    <?php
}

// ─── Avisos ─────────────────────────────────────────────────────────────────

/**
 * Mientras el sitio no está conectado, un aviso en el escritorio y en la pantalla de
 * plugins lleva a conectarlo; cada administrador lo puede descartar. Al conectarse,
 * un aviso de un solo uso lo confirma.
 */
function kaku_admin_notices(): void {
    if ( ! current_user_can( 'manage_options' ) ) {
        return;
    }

    $screen    = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
    $screen_id = $screen ? $screen->id : '';

    // También en la página «Kaku», que es donde aterriza la conexión desde el botón:
    // el aviso es lo que lleva a la pantalla de Kaku con los primeros pasos.
    if ( get_transient( 'kaku_connected_notice' ) && kaku_is_connected() ) {
        delete_transient( 'kaku_connected_notice' );
        kaku_render_connected_notice();

        return;
    }

    if ( kaku_is_connected() || ! in_array( $screen_id, [ 'dashboard', 'plugins' ], true ) ) {
        return;
    }

    $error = (string) get_option( 'kaku_connect_error', '' );

    if ( '' === $error && get_user_meta( get_current_user_id(), 'kaku_connect_notice_dismissed', true ) ) {
        return;
    }

    kaku_render_connect_notice( $error );
}
add_action( 'admin_notices', 'kaku_admin_notices' );

/**
 * Su botón abre en Kaku la pantalla de sitio conectado, que dice por dónde seguir:
 * quien conecta desde aquí no pasa por ella.
 */
function kaku_render_connected_notice(): void {
    ?>
    <div class="notice notice-success is-dismissible kaku-notice">
        <p><strong><?php esc_html_e( 'Kaku is connected.', 'kaku-seo' ); ?></strong> <?php esc_html_e( 'This site is ready: start the agent from your Kaku dashboard.', 'kaku-seo' ); ?></p>
        <p>
            <a class="button button-primary" href="<?php echo esc_url( kaku_open_url( 'connected' ) ); ?>" target="_blank" rel="noopener noreferrer">
                <?php esc_html_e( 'Open Kaku', 'kaku-seo' ); ?>
            </a>
        </p>
    </div>
    <?php
}

function kaku_render_connect_notice( string $error ): void {
    $dismiss_url = wp_nonce_url( admin_url( 'admin-post.php?action=kaku_dismiss_notice' ), 'kaku_dismiss_notice' );
    ?>
    <div class="notice <?php echo '' !== $error ? 'notice-error' : 'notice-info'; ?> kaku-notice">
        <?php if ( '' !== $error ) : ?>
            <p><strong><?php esc_html_e( 'Kaku could not connect.', 'kaku-seo' ); ?></strong> <?php echo esc_html( $error ); ?></p>
        <?php else : ?>
            <p><strong><?php esc_html_e( 'Kaku is not connected yet.', 'kaku-seo' ); ?></strong> <?php esc_html_e( 'Connect this site so Kaku can start working on it.', 'kaku-seo' ); ?></p>
        <?php endif; ?>
        <p>
            <a class="button button-primary" href="<?php echo esc_url( kaku_admin_page_url() ); ?>"><?php esc_html_e( 'Connect to Kaku', 'kaku-seo' ); ?></a>
            <a class="kaku-notice__dismiss" href="<?php echo esc_url( $dismiss_url ); ?>"><?php esc_html_e( 'Dismiss', 'kaku-seo' ); ?></a>
        </p>
    </div>
    <?php
}

function kaku_handle_dismiss_notice(): void {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'kaku-seo' ), 403 );
    }

    check_admin_referer( 'kaku_dismiss_notice' );

    update_user_meta( get_current_user_id(), 'kaku_connect_notice_dismissed', 1 );
    delete_option( 'kaku_connect_error' );

    wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
    exit;
}
add_action( 'admin_post_kaku_dismiss_notice', 'kaku_handle_dismiss_notice' );
