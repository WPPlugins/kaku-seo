<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Marcado retroactivo del contenido que la IA de Kaku escribió con versiones
 * del plugin anteriores al marcado (ver ai-content/marking.php).
 *
 * Corre una sola vez por sitio: la marca la deja KAKU_AI_MARKING_BACKFILL_DONE.
 * Una actualización ejecuta todavía el código de la versión anterior durante
 * la propia petición, así que el arranque lo detecta la versión nueva en su
 * primera carga, y la activación lo arranca en el acto. El trabajo va por
 * lotes con un cursor persistido y un presupuesto de tiempo por pasada, de
 * modo que un sitio grande no agota ninguna petición: lo que no cabe en una
 * pasada sigue en un evento de WP-Cron y en las cargas del admin, para los
 * sitios que tienen WP-Cron desactivado.
 *
 * Solo marca lo que dejó un rastro inequívoco de Kaku, sin suponer nada:
 *  - generado: los artículos de create-post (`_kaku_idempotency_key`, que el
 *    backend envía en cada publicación), las traducciones que escribían las
 *    versiones con traducción de entradas (`_kaku_translated_from`) y las
 *    imágenes generadas que subió create-post
 *    (`_kaku_source_url` con la ruta en la que Kaku guarda las imágenes de la
 *    IA; ver KAKU_AI_IMAGE_SOURCE_PATTERN).
 *  - editado: las fichas en las que optimize-product escribió el FAQ
 *    (`_kaku_faq`, que solo escribe ese endpoint).
 * Content Refresh y las fichas optimizadas sin FAQ no dejaban ninguna postmeta,
 * así que su contenido anterior no se puede reconocer desde WordPress.
 */

/**
 * Postmeta con la que las versiones anteriores del plugin dejaban marcada cada
 * traducción de una entrada que escribía Kaku: el id de la entrada original.
 */
const KAKU_TRANSLATION_ORIGIN_META = '_kaku_translated_from';

/** Opción que marca el sitio como ya recorrido (fecha GMT de cuando terminó). */
const KAKU_AI_MARKING_BACKFILL_DONE = 'kaku_ai_marking_backfilled';

/** Opción con el último id de post procesado, para seguir donde se quedó. */
const KAKU_AI_MARKING_BACKFILL_CURSOR = 'kaku_ai_marking_backfill_cursor';

/** Evento de WP-Cron que continúa el recorrido. */
const KAKU_AI_MARKING_BACKFILL_HOOK = 'kaku_ai_marking_backfill';

/** Posts por lote: acota la memoria y el tiempo de cada consulta. */
const KAKU_AI_MARKING_BACKFILL_BATCH = 200;

/** Presupuesto de una pasada en segundo plano (WP-Cron). */
const KAKU_AI_MARKING_BACKFILL_CRON_SECONDS = 10.0;

/** Presupuesto de una pasada dentro de una petición del admin o de la activación. */
const KAKU_AI_MARKING_BACKFILL_ADMIN_SECONDS = 1.0;

/**
 * Ruta de una imagen generada por la IA en el almacenamiento de Kaku:
 * `post-images/{uuid}/cover.webp` para la portada e `image-{n}.webp` para las
 * del cuerpo. Las imágenes externas que create-post descarga del contenido
 * también llevan `_kaku_source_url`, con su URL original, y esas no se marcan.
 */
const KAKU_AI_IMAGE_SOURCE_PATTERN = '#/post-images/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/(?:cover|image-\d+)\.webp$#i';

add_action( 'init', 'kaku_ai_marking_backfill_schedule' );
add_action( 'admin_init', 'kaku_ai_marking_backfill_admin_slice' );
add_action( KAKU_AI_MARKING_BACKFILL_HOOK, 'kaku_ai_marking_backfill_cron' );
register_activation_hook( KAKU_PLUGIN_FILE, 'kaku_ai_marking_backfill_on_activation' );
register_deactivation_hook( KAKU_PLUGIN_FILE, 'kaku_ai_marking_backfill_unschedule' );

/**
 * Recorre el siguiente tramo del sitio. Procesa lotes hasta agotar el
 * presupuesto de tiempo —siempre al menos uno— y devuelve true cuando el
 * recorrido ha terminado (también si ya había terminado antes).
 */
function kaku_ai_marking_backfill( float $time_budget, int $batch_size = KAKU_AI_MARKING_BACKFILL_BATCH ): bool {
    global $wpdb;

    if ( get_option( KAKU_AI_MARKING_BACKFILL_DONE ) ) {
        return true;
    }

    $batch_size = max( 1, $batch_size );
    $started    = microtime( true );
    $cursor     = (int) get_option( KAKU_AI_MARKING_BACKFILL_CURSOR, 0 );

    do {
        $ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT post_id
             FROM {$wpdb->postmeta}
             WHERE meta_key IN (%s, %s, %s, %s)
               AND post_id > %d
             ORDER BY post_id ASC
             LIMIT %d",
            '_kaku_idempotency_key',
            KAKU_TRANSLATION_ORIGIN_META,
            '_kaku_source_url',
            '_kaku_faq',
            $cursor,
            $batch_size
        ) ) );

        if ( $ids !== [] ) {
            // Una consulta para la postmeta de todo el lote, en vez de una por post.
            update_meta_cache( 'post', $ids );

            foreach ( $ids as $post_id ) {
                $kind = kaku_ai_marking_backfill_kind( $post_id );
                if ( $kind !== null ) {
                    kaku_mark_ai_content( $post_id, $kind );
                }
            }

            $cursor = end( $ids );
            update_option( KAKU_AI_MARKING_BACKFILL_CURSOR, $cursor, false );
        }

        // Un lote incompleto es que no queda nada detrás.
        if ( count( $ids ) < $batch_size ) {
            update_option( KAKU_AI_MARKING_BACKFILL_DONE, gmdate( 'Y-m-d H:i:s' ), true );
            delete_option( KAKU_AI_MARKING_BACKFILL_CURSOR );
            wp_clear_scheduled_hook( KAKU_AI_MARKING_BACKFILL_HOOK );

            return true;
        }
    } while ( microtime( true ) - $started < $time_budget );

    return false;
}

/**
 * Grado de intervención de la IA que se deduce del rastro que dejaron las
 * versiones anteriores del plugin, o null si no hay rastro inequívoco.
 */
function kaku_ai_marking_backfill_kind( int $post_id ): ?string {
    if ( get_post_meta( $post_id, '_kaku_idempotency_key', true ) !== ''
        || get_post_meta( $post_id, KAKU_TRANSLATION_ORIGIN_META, true ) !== '' ) {
        return KAKU_AI_GENERATED;
    }

    $source_url = get_post_meta( $post_id, '_kaku_source_url', true );
    if ( is_string( $source_url ) && preg_match( KAKU_AI_IMAGE_SOURCE_PATTERN, (string) strtok( $source_url, '?#' ) ) ) {
        return KAKU_AI_GENERATED;
    }

    $faq = get_post_meta( $post_id, '_kaku_faq', true );
    if ( is_array( $faq ) && $faq !== [] ) {
        return KAKU_AI_EDITED;
    }

    return null;
}

/**
 * Pasada de WP-Cron: si el tramo no termina el recorrido, deja programada la
 * siguiente.
 */
function kaku_ai_marking_backfill_cron(): void {
    kaku_ai_marking_backfill_step( KAKU_AI_MARKING_BACKFILL_CRON_SECONDS );
}

/** Un tramo del recorrido, con la continuación programada si queda trabajo. */
function kaku_ai_marking_backfill_step( float $time_budget, int $batch_size = KAKU_AI_MARKING_BACKFILL_BATCH ): void {
    if ( kaku_ai_marking_backfill( $time_budget, $batch_size ) ) {
        return;
    }

    if ( ! wp_next_scheduled( KAKU_AI_MARKING_BACKFILL_HOOK ) ) {
        wp_schedule_single_event( time() + MINUTE_IN_SECONDS, KAKU_AI_MARKING_BACKFILL_HOOK );
    }
}

/**
 * Arranque en la primera carga de la versión que trae el marcado: programa el
 * recorrido si aún no está hecho ni en marcha. Una vez terminado solo cuesta
 * leer una opción con autoload.
 */
function kaku_ai_marking_backfill_schedule(): void {
    if ( get_option( KAKU_AI_MARKING_BACKFILL_DONE ) || wp_next_scheduled( KAKU_AI_MARKING_BACKFILL_HOOK ) ) {
        return;
    }

    wp_schedule_single_event( time(), KAKU_AI_MARKING_BACKFILL_HOOK );
}

/**
 * Tramo corto en cada carga del admin mientras el recorrido no termine: avanza
 * aunque el sitio tenga WP-Cron desactivado. Las peticiones de fondo del escritorio
 * (`admin-ajax.php`, como el Heartbeat) no lo avanzan: se repiten cada pocos
 * segundos y cada una pagaría el tramo entero.
 */
function kaku_ai_marking_backfill_admin_slice(): void {
    if ( wp_doing_ajax() || get_option( KAKU_AI_MARKING_BACKFILL_DONE ) ) {
        return;
    }

    kaku_ai_marking_backfill_step( KAKU_AI_MARKING_BACKFILL_ADMIN_SECONDS );
}

/**
 * Al activar el plugin el `init` de la petición ya ha pasado, así que el
 * primer tramo se hace aquí mismo.
 */
function kaku_ai_marking_backfill_on_activation(): void {
    kaku_ai_marking_backfill_step( KAKU_AI_MARKING_BACKFILL_ADMIN_SECONDS );
}

/** Con el plugin desactivado no queda nadie que atienda el evento. */
function kaku_ai_marking_backfill_unschedule(): void {
    wp_clear_scheduled_hook( KAKU_AI_MARKING_BACKFILL_HOOK );
}
