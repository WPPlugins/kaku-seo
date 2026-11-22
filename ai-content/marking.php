<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Marcado legible por máquina del contenido que escribe la IA de Kaku.
 *
 * El art. 50.2 del Reglamento europeo de IA (Reglamento (UE) 2024/1689) obliga
 * al proveedor de un sistema que genera texto o imágenes a marcar lo que
 * produce en un formato legible por máquina, en la medida en que sea
 * técnicamente viable. Kaku es ese proveedor, y lo generado llega al sitio del
 * cliente a través de este plugin, así que es aquí donde se marca: cada
 * entrada, traducción, producto o imagen que el plugin escribe con contenido de
 * la IA lleva la postmeta KAKU_AI_CONTENT_META, y su vista pública lo declara
 * en el <head> (ver kaku_print_ai_content_marker()).
 *
 * No hay filtro ni ajuste para apagarlo: es una obligación del proveedor, no
 * una preferencia del sitio.
 */

/** Postmeta con el grado de intervención de la IA en el contenido de la entrada. */
const KAKU_AI_CONTENT_META = '_kaku_ai_content';

/** Contenido creado entero por la IA: artículos de Kaku, traducciones e imágenes generadas. */
const KAKU_AI_GENERATED = 'generated';

/** Contenido existente reescrito en parte por la IA: Content Refresh y fichas de producto optimizadas. */
const KAKU_AI_EDITED = 'edited';

/**
 * Valor de `digitalSourceType` para cada grado. Son los dos conceptos del
 * vocabulario controlado de tipos de fuente digital del IPTC
 * (https://cv.iptc.org/newscodes/digitalsourcetype/) que describen la IA
 * generativa, en la forma en que schema.org los incorpora
 * (IPTCDigitalSourceEnumeration):
 *  - trainedAlgorithmicMedia, "Created using Generative AI".
 *  - compositeWithTrainedAlgorithmicMedia, "Edited using Generative AI":
 *    aumento, corrección o mejora de un contenido existente con un modelo generativo.
 */
const KAKU_AI_DIGITAL_SOURCE_TYPES = [
    KAKU_AI_GENERATED => 'https://schema.org/TrainedAlgorithmicMediaDigitalSource',
    KAKU_AI_EDITED    => 'https://schema.org/CompositeWithTrainedAlgorithmicMediaDigitalSource',
];

add_action( 'wp_head', 'kaku_print_ai_content_marker' );

/**
 * Marca una entrada (o un adjunto) como contenido de la IA.
 *
 * Lo generado manda sobre lo editado: una entrada que creó la IA y que después
 * se refrescó sigue siendo, entera, obra de la IA, y el retoque no la rebaja.
 */
function kaku_mark_ai_content( int $post_id, string $kind ): void {
    if ( $post_id <= 0 || ! array_key_exists( $kind, KAKU_AI_DIGITAL_SOURCE_TYPES ) ) {
        return;
    }

    if ( $kind === KAKU_AI_EDITED && kaku_ai_content_kind( $post_id ) === KAKU_AI_GENERATED ) {
        return;
    }

    update_post_meta( $post_id, KAKU_AI_CONTENT_META, $kind );
}

/** Grado de intervención de la IA en la entrada, o null si no lleva la marca. */
function kaku_ai_content_kind( int $post_id ): ?string {
    $kind = get_post_meta( $post_id, KAKU_AI_CONTENT_META, true );

    return is_string( $kind ) && array_key_exists( $kind, KAKU_AI_DIGITAL_SOURCE_TYPES ) ? $kind : null;
}

/**
 * Nodo JSON-LD con el que la vista pública declara el origen de su contenido,
 * o null si la entrada no lleva la marca.
 *
 * El formato es la propiedad `digitalSourceType` de schema.org —su dominio es
 * CreativeWork, y WebPage lo es— con los valores del IPTC: es el vocabulario
 * reconocido para declarar contenido generado por IA (el mismo que llevan los
 * metadatos IPTC de las imágenes), en datos estructurados que los buscadores ya
 * leen de la página. Un nombre de meta propio no lo interpretaría nadie, y la
 * propuesta `ai-disclosure` del W3C sigue siendo un borrador de grupo
 * comunitario. Va en el <head> y nunca dentro de `post_content`: los bloques
 * del artículo tienen que seguir limpios para el editor y para el theme.
 */
function kaku_ai_content_marker( int $post_id ): ?array {
    $kind = kaku_ai_content_kind( $post_id );
    if ( $kind === null ) {
        return null;
    }

    $marker = [
        '@context' => 'https://schema.org',
        '@type'    => 'WebPage',
    ];

    $url = get_permalink( $post_id );
    if ( is_string( $url ) && $url !== '' ) {
        $marker['url'] = $url;
    }

    $marker['digitalSourceType'] = KAKU_AI_DIGITAL_SOURCE_TYPES[ $kind ];

    return $marker;
}

/**
 * Imprime el marcador en el <head> de la vista individual de una entrada
 * marcada. Solo ahí: en un listado (portada del blog, archivo, búsqueda) la
 * página no es ninguna de las entradas que enseña.
 */
function kaku_print_ai_content_marker(): void {
    if ( ! is_singular() ) {
        return;
    }

    $marker = kaku_ai_content_marker( (int) get_queried_object_id() );
    if ( $marker === null ) {
        return;
    }

    // JSON_HEX_TAG: ningún "<" de un valor puede cerrar la etiqueta <script>.
    wp_print_inline_script_tag(
        wp_json_encode( $marker, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG ),
        [ 'type' => 'application/ld+json' ]
    );
}
