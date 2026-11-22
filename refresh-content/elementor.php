<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Content Refresh sobre una entrada de Elementor.
 *
 * El cuerpo de una entrada de Elementor no está en `post_content` sino repartido
 * por su layout. Content Refresh trabaja sobre la parte de ese cuerpo que es
 * texto corrido: los widgets de texto (`text-editor`) y de encabezado
 * (`heading`), y sus equivalentes del editor nuevo de Elementor, los widgets
 * atómicos de párrafo (`e-paragraph`) y de encabezado (`e-heading`). Cada uno es
 * un «campo» con una clave estable —el id del elemento y el ajuste que guarda
 * su texto—, que es con lo que se lee y con lo que se vuelve a escribir. El
 * resto del layout —columnas, imágenes, botones, estilos— ni se lee ni se toca.
 *
 * Un widget de texto guarda un HTML libre. Los otros tres guardan una sola
 * pieza —el texto de un encabezado o el de un párrafo, con formato en línea y
 * nada más— y su etiqueta la pone el widget, así que el HTML de su campo es
 * siempre un único elemento.
 */

/** Etiquetas con las que un widget de encabezado es de verdad un encabezado. */
const KAKU_REFRESH_HEADING_TAGS = [ 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' ];

/**
 * Widgets atómicos cuyo texto es un campo: el ajuste que lo guarda y la
 * etiqueta con la que se pintan cuando no declaran otra.
 */
const KAKU_REFRESH_ATOMIC_FIELDS = [
    'e-heading'   => [ 'setting' => 'title', 'tag' => 'h2' ],
    'e-paragraph' => [ 'setting' => 'paragraph', 'tag' => 'p' ],
];

/**
 * Formas en que Elementor ha guardado el texto de un widget atómico, de la
 * más antigua a la más nueva (ver kaku_refresh_atomic_text). Cada versión que
 * estrena una hay que añadirla aquí después de comprobar cómo la pinta.
 */
const KAKU_REFRESH_ATOMIC_TEXT_TYPES = [ 'string', 'html', 'html-v2', 'html-v3', 'escaped-html' ];

/**
 * Valores de un ajuste atómico que no son un texto fijo, y que por eso no se
 * dan por un formato desconocido: una etiqueta dinámica y el ajuste que una
 * instancia de componente deja abierto a quien la usa.
 */
const KAKU_REFRESH_ATOMIC_NOT_TEXT = [ 'dynamic', 'overridable' ];

/**
 * Elementos atómicos cuyo interior es interfaz y no texto del artículo: los
 * rótulos de unas pestañas o de un acordeón, un formulario, los controles de
 * un vídeo de fondo y la plantilla de un listado, que se repite por cada
 * resultado. Llevan dentro widgets de párrafo, pero no son párrafos.
 */
const KAKU_REFRESH_INTERFACE_ELEMENTS = [
    'e-tab',
    'e-tabs-menu',
    'e-tabs-list',
    'e-accordion-item-header',
    'e-form',
    'e-background-video-controls',
    'e-collection-loop',
];

/** Tope del texto de un rótulo: es contexto para quien lee el artículo, no contenido. */
const KAKU_REFRESH_LABEL_MAX = 160;

/** Tope de rótulos que se sirven de una entrada. */
const KAKU_REFRESH_MAX_LABELS = 60;

/** Un único elemento de encabezado o de párrafo: (1) etiqueta, (2) lo que lleva dentro. */
const KAKU_REFRESH_ONE_ELEMENT = '/^<(h[1-6]|p)(?:\s[^>]*)?>(.*)<\/\1\s*>$/is';

/** Etiquetas de bloque que el texto de un encabezado o de un párrafo no puede llevar dentro. */
const KAKU_REFRESH_BLOCK_INSIDE = '/<\/?(?:h[1-6]|p|div|ul|ol|li|table|blockquote|section)\b/i';

/**
 * La definición del campo de un widget atómico —su ajuste y su etiqueta por
 * defecto—, o null si el nodo no es uno de ellos.
 */
function kaku_refresh_atomic_field( array $node ): ?array {
    $type = $node['widgetType'] ?? null;

    return is_string( $type ) && array_key_exists( $type, KAKU_REFRESH_ATOMIC_FIELDS ) ? KAKU_REFRESH_ATOMIC_FIELDS[ $type ] : null;
}

/**
 * ¿Pinta Elementor esta instalación? Con el plugin desactivado WordPress sirve
 * el `post_content` de la entrada, y escribir en su layout no cambiaría nada.
 */
function kaku_refresh_elementor_active(): bool {
    return (bool) apply_filters( 'kaku_refresh_elementor_active', defined( 'ELEMENTOR_VERSION' ) );
}

/**
 * ¿Pinta Elementor este tipo de widget en el sitio? Uno que no tiene registrado
 * no sale en la página: los atómicos con su experimento apagado, o cualquiera
 * que el sitio haya desactivado en el gestor de elementos. Su texto sigue en el
 * layout, pero reescribirlo sería trabajar sobre algo que nadie ve.
 *
 * Si Elementor no deja consultarlo se da por pintado: es lo que pasaba antes de
 * preguntar, y dejar la entrada entera sin trabajar por un fallo ajeno al texto
 * sería peor.
 */
function kaku_refresh_elementor_paints( string $widget_type ): bool {
    static $registered = [];

    if ( ! array_key_exists( $widget_type, $registered ) ) {
        $registered[ $widget_type ] = true;

        if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->widgets_manager ) ) {
            try {
                $registered[ $widget_type ] = \Elementor\Plugin::$instance->widgets_manager->get_widget_types( $widget_type ) !== null;
            } catch ( \Throwable $e ) {
                kaku_debug_log( 'could not ask Elementor whether it registers the ' . $widget_type . ' widget: ' . $e->getMessage() );
            }
        }
    }

    return (bool) apply_filters( 'kaku_refresh_elementor_paints_widget', $registered[ $widget_type ], $widget_type );
}

/**
 * El layout de una entrada de Elementor, o null si no tiene uno utilizable.
 */
function kaku_refresh_elementor_layout( int $post_id ): ?array {
    if ( ! kaku_is_elementor_post( $post_id ) || ! kaku_refresh_elementor_active() ) {
        return null;
    }

    $raw    = get_post_meta( $post_id, '_elementor_data', true );
    $layout = is_string( $raw ) ? json_decode( $raw, true ) : $raw;

    return is_array( $layout ) && $layout !== [] ? $layout : null;
}

/**
 * Qué campo de texto es un nodo del layout: el ajuste que guarda su texto
 * (`editor`, `title` o `paragraph`), o null si no es ninguno.
 *
 * Quedan fuera los que no se pueden reescribir sin más: un widget que el sitio
 * no pinta, un texto que sale de una etiqueta dinámica —lo guardado es solo su
 * valor de reserva—, un encabezado o un párrafo pintados con otra etiqueta, un
 * nodo cuyo id no sirva de clave, y un texto que no se podría devolver a su
 * widget tal y como se lee (un encabezado con un párrafo dentro): servirlo
 * acabaría en un borrador que no se puede publicar.
 */
function kaku_refresh_elementor_field( array $node ): ?string {
    if ( ( $node['elType'] ?? '' ) !== 'widget' || ! isset( $node['id'] ) || ! is_string( $node['id'] )
         || ! preg_match( '/^[A-Za-z0-9]{1,32}$/', $node['id'] ) ) {
        return null;
    }

    $type   = $node['widgetType'] ?? null;
    $atomic = kaku_refresh_atomic_field( $node );

    if ( $atomic !== null ) {
        $setting = $atomic['setting'];
    } elseif ( $type === 'text-editor' ) {
        $setting = 'editor';
    } elseif ( $type === 'heading' ) {
        $setting = 'title';
    } else {
        return null;
    }

    $text = kaku_refresh_elementor_text( $node, $setting );
    if ( $text === null || trim( $text ) === '' ) {
        return null;
    }

    $tag = kaku_refresh_elementor_tag( $node, $setting );
    if ( $setting === 'title' && ! in_array( $tag, KAKU_REFRESH_HEADING_TAGS, true ) ) {
        return null;
    }
    if ( $setting === 'paragraph' && $tag !== 'p' ) {
        return null;
    }

    if ( ! kaku_refresh_elementor_paints( $type ) ) {
        return null;
    }

    return kaku_refresh_elementor_value( $setting, kaku_refresh_elementor_field_html( $node, $setting ) ) === null ? null : $setting;
}

/**
 * El texto que guarda un nodo en su ajuste, o null si no lo guarda como texto
 * fijo: no está, sale de una etiqueta dinámica o está desactivado.
 */
function kaku_refresh_elementor_text( array $node, string $setting ): ?string {
    $settings = isset( $node['settings'] ) && is_array( $node['settings'] ) ? $node['settings'] : [];

    if ( kaku_refresh_atomic_field( $node ) !== null ) {
        return kaku_refresh_atomic_text( $settings[ $setting ] ?? null );
    }

    $dynamic = isset( $settings['__dynamic__'] ) && is_array( $settings['__dynamic__'] ) ? $settings['__dynamic__'] : [];

    return isset( $settings[ $setting ] ) && is_string( $settings[ $setting ] ) && empty( $dynamic[ $setting ] )
        ? $settings[ $setting ]
        : null;
}

/**
 * ¿Escapa este Elementor el texto de un widget atómico al pintarlo? Lo hacían
 * las versiones anteriores a la 3.34. Desde ella lo pinta como HTML, lo tenga
 * guardado en la forma que lo tenga.
 */
function kaku_refresh_elementor_escapes_text(): bool {
    $escapes = defined( 'ELEMENTOR_VERSION' ) && version_compare( ELEMENTOR_VERSION, '3.34', '<' );

    return (bool) apply_filters( 'kaku_refresh_elementor_escapes_text', $escapes );
}

/**
 * ¿Es el texto del nodo texto llano, sin HTML? Solo el que está guardado como
 * tal en un Elementor que lo escapa al pintar: una negrita escrita ahí saldría
 * en la página con sus etiquetas a la vista. El mismo valor, en un Elementor
 * que ya lo pinta como HTML, es HTML.
 */
function kaku_refresh_elementor_is_plain( array $node, string $setting ): bool {
    if ( kaku_refresh_atomic_field( $node ) === null ) {
        return false;
    }

    $prop = $node['settings'][ $setting ] ?? null;

    return is_array( $prop ) && ( $prop['$$type'] ?? '' ) === 'string' && kaku_refresh_elementor_escapes_text();
}

/**
 * La etiqueta con la que el widget pinta su texto, o null si lo pinta sin
 * envolver (el widget de texto) o no se puede saber.
 */
function kaku_refresh_elementor_tag( array $node, string $setting ): ?string {
    $settings = isset( $node['settings'] ) && is_array( $node['settings'] ) ? $node['settings'] : [];
    $atomic   = kaku_refresh_atomic_field( $node );

    if ( $atomic !== null ) {
        $tag = $settings['tag'] ?? null;

        if ( $tag === null ) {
            return $atomic['tag'];
        }

        // Elementor la admite envuelta en su tipo o como texto a secas.
        if ( is_string( $tag ) ) {
            return $tag;
        }

        return is_array( $tag ) && ( $tag['$$type'] ?? '' ) === 'string' ? kaku_refresh_atomic_text( $tag ) : null;
    }

    if ( $setting !== 'title' ) {
        return null;
    }

    return isset( $settings['header_size'] ) && is_string( $settings['header_size'] ) ? $settings['header_size'] : 'h2';
}

/**
 * El HTML de un campo tal y como se lee en la página: su texto, dentro de la
 * etiqueta del widget cuando este la guarda aparte. Un texto llano se escapa,
 * como hace Elementor al pintarlo: un `<` suyo es un signo, no el principio de
 * una etiqueta.
 */
function kaku_refresh_elementor_field_html( array $node, string $setting ): string {
    $text = trim( (string) kaku_refresh_elementor_text( $node, $setting ) );
    $tag  = kaku_refresh_elementor_tag( $node, $setting );

    if ( kaku_refresh_elementor_is_plain( $node, $setting ) ) {
        $text = htmlspecialchars( $text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' );
    }

    return $tag === null ? $text : "<{$tag}>{$text}</{$tag}>";
}

/**
 * El texto de un ajuste de un widget atómico. Elementor los guarda envueltos
 * en su tipo —`{"$$type": …, "value": …}`— y el del texto ha cambiado de forma
 * varias veces: texto (`string`, hasta la 3.34), HTML (`html`, 3.35), HTML con
 * el índice de sus elementos en línea al lado (`html-v2` y `html-v3`, hasta la
 * 4.2) y otra vez HTML a secas (`escaped-html`, 4.3). Se leen todas, porque una
 * entrada conserva la que tenía cuando se guardó y Elementor las sigue
 * pintando. Null si el valor no es un texto fijo —una etiqueta dinámica, uno
 * desactivado— o viene en una forma que no se conoce.
 */
function kaku_refresh_atomic_text( $prop ): ?string {
    if ( ! is_array( $prop ) || ! isset( $prop['$$type'] ) || ( $prop['disabled'] ?? false ) === true ) {
        return null;
    }

    $value = $prop['value'] ?? null;

    switch ( $prop['$$type'] ) {
        case 'string':
        case 'html':
        case 'escaped-html':
            return is_string( $value ) ? $value : null;

        case 'html-v2':
            return is_array( $value ) && isset( $value['content'] ) && is_string( $value['content'] ) ? $value['content'] : null;

        case 'html-v3':
            $content = is_array( $value ) && isset( $value['content'] ) ? $value['content'] : null;

            return is_array( $content ) && ( $content['$$type'] ?? '' ) === 'string' && isset( $content['value'] ) && is_string( $content['value'] )
                ? $content['value']
                : null;
    }

    return null;
}

/**
 * Los campos de texto de un layout, en el orden en que se leen en la página.
 *
 * Una clave repetida —dos nodos con el mismo id— no identifica a ninguno de
 * los dos, así que ninguno entra: escribir por ella caería en el que no era.
 *
 * @return array<int, array{key: string, html: string}>
 */
function kaku_refresh_elementor_fields( array $layout ): array {
    $fields = [];
    $seen   = [];

    kaku_refresh_elementor_walk( $layout, function ( array &$node, string $setting ) use ( &$fields, &$seen ) {
        $key = $node['id'] . ':' . $setting;

        $seen[ $key ] = ( $seen[ $key ] ?? 0 ) + 1;
        $fields[]     = [ 'key' => $key, 'html' => kaku_refresh_elementor_field_html( $node, $setting ) ];
    } );

    return array_values( array_filter( $fields, function ( array $field ) use ( $seen ) {
        return $seen[ $field['key'] ] === 1;
    } ) );
}

/** ¿Es el nodo un elemento cuyo interior es interfaz y no texto del artículo? */
function kaku_refresh_elementor_is_interface( array $node ): bool {
    foreach ( [ 'elType', 'widgetType' ] as $key ) {
        if ( isset( $node[ $key ] ) && is_string( $node[ $key ] ) && in_array( $node[ $key ], KAKU_REFRESH_INTERFACE_ELEMENTS, true ) ) {
            return true;
        }
    }

    return false;
}

/**
 * Recorre el layout llamando a `$callback( &$nodo, $ajuste )` por cada campo
 * de texto, en orden de lectura.
 */
function kaku_refresh_elementor_walk( array &$nodes, callable $callback ): void {
    foreach ( $nodes as &$node ) {
        if ( ! is_array( $node ) || kaku_refresh_elementor_is_interface( $node ) ) {
            continue;
        }

        $setting = kaku_refresh_elementor_field( $node );
        if ( $setting !== null ) {
            $callback( $node, $setting );
        }

        if ( ! empty( $node['elements'] ) && is_array( $node['elements'] ) ) {
            kaku_refresh_elementor_walk( $node['elements'], $callback );
        }
    }
    unset( $node );
}

/**
 * Widgets atómicos de texto cuyo texto viene en una forma que este plugin no
 * conoce, como `tipo de widget:tipo del valor`. Elementor ha cambiado esa forma
 * en casi cada versión; cuando estrene otra, esos widgets dejan de ser campos
 * —no se escribe en un formato sin comprobar— y esto es lo que lo delata.
 *
 * @return string[]
 */
function kaku_refresh_elementor_unreadable( array $layout ): array {
    $found = [];

    $visit = function ( array $nodes ) use ( &$visit, &$found ) {
        foreach ( $nodes as $node ) {
            if ( ! is_array( $node ) || kaku_refresh_elementor_is_interface( $node ) ) {
                continue;
            }

            $atomic = kaku_refresh_atomic_field( $node );
            $prop   = $atomic !== null && isset( $node['settings'] ) && is_array( $node['settings'] )
                ? ( $node['settings'][ $atomic['setting'] ] ?? null )
                : null;
            $type   = is_array( $prop ) && isset( $prop['$$type'] ) && is_string( $prop['$$type'] ) ? $prop['$$type'] : null;

            if ( $type !== null
                 && ! in_array( $type, KAKU_REFRESH_ATOMIC_TEXT_TYPES, true )
                 && ! in_array( $type, KAKU_REFRESH_ATOMIC_NOT_TEXT, true ) ) {
                $found[ $node['widgetType'] . ':' . $type ] = true;
            }

            if ( ! empty( $node['elements'] ) && is_array( $node['elements'] ) ) {
                $visit( $node['elements'] );
            }
        }
    };
    $visit( $layout );

    return array_slice( array_keys( $found ), 0, 10 );
}

/** El tipo de un nodo del layout: el de su widget o, si no es uno, el del elemento. */
function kaku_refresh_elementor_node_type( array $node ): string {
    foreach ( [ 'widgetType', 'elType' ] as $key ) {
        if ( isset( $node[ $key ] ) && is_string( $node[ $key ] ) && $node[ $key ] !== '' && $node[ $key ] !== 'widget' ) {
            return $node[ $key ];
        }
    }

    return '';
}

/**
 * Los hijos directos de un nodo cuyo tipo está en la lista, en su orden.
 *
 * @param string[] $types
 * @return array<int, array>
 */
function kaku_refresh_elementor_children( array $node, array $types ): array {
    $children = isset( $node['elements'] ) && is_array( $node['elements'] ) ? $node['elements'] : [];

    return array_values( array_filter( $children, function ( $child ) use ( $types ) {
        return is_array( $child ) && in_array( kaku_refresh_elementor_node_type( $child ), $types, true );
    } ) );
}

/**
 * Los pares rótulo–contenido que cuelgan de un nodo: cada pestaña con su
 * panel, que Elementor casa por el puesto que ocupan en el menú y en el área
 * de contenido, y la cabecera de cada elemento de un acordeón con su cuerpo.
 * Las pestañas de la 3.33, que enlazaban cada una con su panel por un ajuste
 * y con otros nombres, no se emparejan: se quedan sin rótulo.
 *
 * @return array<int, array{0: string, 1: array, 2: array}> [clase, rótulo, contenido]
 */
function kaku_refresh_elementor_labelled( array $node ): array {
    $type = kaku_refresh_elementor_node_type( $node );

    if ( $type === 'e-tabs' ) {
        $menu = kaku_refresh_elementor_children( $node, [ 'e-tabs-menu' ] )[0] ?? null;
        $area = kaku_refresh_elementor_children( $node, [ 'e-tabs-content-area' ] )[0] ?? null;
        if ( $menu === null || $area === null ) {
            return [];
        }

        $panels = kaku_refresh_elementor_children( $area, [ 'e-tab-content' ] );
        $pairs  = [];
        foreach ( kaku_refresh_elementor_children( $menu, [ 'e-tab' ] ) as $index => $tab ) {
            if ( isset( $panels[ $index ] ) ) {
                $pairs[] = [ 'tab', $tab, $panels[ $index ] ];
            }
        }

        return $pairs;
    }

    if ( $type === 'e-accordion-item' ) {
        $header  = kaku_refresh_elementor_children( $node, [ 'e-accordion-item-header' ] )[0] ?? null;
        $content = kaku_refresh_elementor_children( $node, [ 'e-accordion-item-content' ] )[0] ?? null;

        return $header !== null && $content !== null ? [ [ 'accordion', $header, $content ] ] : [];
    }

    return [];
}

/**
 * El texto de un rótulo: el de los widgets de texto que lleva dentro, llano y
 * acotado. Cadena vacía si no lleva ninguno que se sepa leer.
 */
function kaku_refresh_elementor_label_text( array $node ): string {
    $parts = [];

    $visit = function ( array $nodes ) use ( &$visit, &$parts ) {
        foreach ( $nodes as $child ) {
            if ( ! is_array( $child ) ) {
                continue;
            }

            $atomic = kaku_refresh_atomic_field( $child );
            if ( $atomic !== null ) {
                $text = kaku_refresh_elementor_text( $child, $atomic['setting'] );
                if ( $text !== null ) {
                    $parts[] = kaku_refresh_elementor_is_plain( $child, $atomic['setting'] ) ? $text : kaku_refresh_plain_text( $text );
                }
            }

            if ( ! empty( $child['elements'] ) && is_array( $child['elements'] ) ) {
                $visit( $child['elements'] );
            }
        }
    };
    $visit( [ $node ] );

    return mb_substr( trim( (string) preg_replace( '/\s+/u', ' ', implode( ' ', $parts ) ) ), 0, KAKU_REFRESH_LABEL_MAX );
}

/**
 * Los rótulos de las pestañas y los acordeones de un layout, cada uno con la
 * clave del primer campo del contenido que titula. No son texto del artículo
 * —nadie los reescribe—, pero quien lo lee sin ellos ve respuestas sin su
 * pregunta y paneles sin su nombre: se sirven como contexto, aparte de los
 * campos. Un rótulo sin texto, o cuyo contenido no lleva ningún campo, no
 * tiene nada que titular y no sale.
 *
 * @return array<int, array{before: string, kind: string, text: string}>
 */
function kaku_refresh_elementor_labels( array $layout ): array {
    $served = array_flip( array_column( kaku_refresh_elementor_fields( $layout ), 'key' ) );
    $labels = [];

    $visit = function ( array $nodes ) use ( &$visit, &$labels, $served ) {
        foreach ( $nodes as $node ) {
            if ( ! is_array( $node ) ) {
                continue;
            }

            foreach ( kaku_refresh_elementor_labelled( $node ) as [ $kind, $label, $content ] ) {
                $text  = kaku_refresh_elementor_label_text( $label );
                $first = null;
                foreach ( kaku_refresh_elementor_fields( [ $content ] ) as $field ) {
                    if ( isset( $served[ $field['key'] ] ) ) {
                        $first = $field['key'];
                        break;
                    }
                }

                if ( $text !== '' && $first !== null ) {
                    $labels[] = [ 'before' => $first, 'kind' => $kind, 'text' => $text ];
                }
            }

            if ( ! kaku_refresh_elementor_is_interface( $node ) && ! empty( $node['elements'] ) && is_array( $node['elements'] ) ) {
                $visit( $node['elements'] );
            }
        }
    };
    $visit( $layout );

    return array_slice( $labels, 0, KAKU_REFRESH_MAX_LABELS );
}

/**
 * Huella de los campos de texto: lo que Kaku compara para saber si el texto
 * de la entrada cambió después de analizarla. Va sobre los campos y no sobre
 * el layout entero, para que mover una columna o cambiar un color en Elementor
 * no invalide un borrador cuyo texto sigue siendo el mismo. Kaku calcula la
 * misma huella de su lado, así que el formato es contrato.
 *
 * @param array<int, array{key: string, html: string}> $fields
 */
function kaku_refresh_elementor_hash( array $fields ): string {
    $lines = [];
    foreach ( $fields as $field ) {
        $lines[] = $field['key'] . ' ' . sha1( $field['html'] );
    }

    return sha1( implode( "\n", $lines ) );
}

/**
 * Lo que guarda el ajuste de un campo a partir de su HTML, o null si ese HTML
 * no cabe en él. Un encabezado y un párrafo guardan solo su texto: tienen que
 * llegar como un único elemento del suyo, sin bloques dentro, y su etiqueta
 * sigue siendo la del widget.
 */
function kaku_refresh_elementor_value( string $setting, string $html ): ?string {
    $html = trim( $html );
    if ( $html === '' ) {
        return null;
    }

    if ( $setting === 'editor' ) {
        return $html;
    }

    if ( ! preg_match( KAKU_REFRESH_ONE_ELEMENT, $html, $match ) || ( strtolower( $match[1] ) === 'p' ) !== ( $setting === 'paragraph' ) ) {
        return null;
    }

    $text = trim( $match[2] );

    return $text === '' || preg_match( KAKU_REFRESH_BLOCK_INSIDE, $text ) ? null : $text;
}

/**
 * El texto llano de un fragmento de HTML: sin etiquetas y con las entidades
 * resueltas. Es lo que guarda un widget atómico que no admite HTML.
 */
function kaku_refresh_plain_text( string $html ): string {
    $html = kaku_refresh_escape_loose_angles( $html );
    $html = (string) preg_replace( '/<br\s*\/?>/i', ' ', $html );

    return trim( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
}

/**
 * Escapa los `<` de un HTML que no abren ninguna etiqueta («si x <5»). Quien
 * quita etiquetas con `strip_tags` —WordPress, y Elementor antes de pintar el
 * texto de un widget atómico— los toma por el principio de una y se lleva el
 * texto que tengan detrás, hasta el siguiente `>` o hasta el final.
 */
function kaku_refresh_escape_loose_angles( string $html ): string {
    $tag = '\/?[a-zA-Z](?:"[^"]*"|\'[^\']*\'|[^<>"\'])*>';

    return (string) preg_replace( '/<(?!' . $tag . '|!--)/', '&lt;', $html );
}

/**
 * El HTML de un texto tal y como lo pinta un widget atómico. Elementor lo pasa
 * por un filtro de etiquetas antes de pintarlo, y dos cosas no lo sobreviven:
 * la cursiva escrita como <i> en un párrafo, que quita dejando el texto sin
 * formato —la de <em> sí la pinta—, y un `<` que no abre ninguna etiqueta.
 */
function kaku_refresh_atomic_html( string $setting, string $html ): string {
    if ( $setting === 'paragraph' ) {
        $html = (string) preg_replace( '/<(\/?)i(?=[\s>\/])/i', '<$1em', $html );
    }

    return kaku_refresh_escape_loose_angles( $html );
}

/**
 * Lo que se guarda en el ajuste de un nodo a partir del texto de su campo: tal
 * cual en un widget de los de siempre, texto llano en un widget atómico que lo
 * escapa al pintar, y en el resto el HTML tal y como el widget lo pinta.
 */
function kaku_refresh_elementor_storable( array $node, string $setting, string $text ): string {
    if ( kaku_refresh_atomic_field( $node ) === null ) {
        return $text;
    }

    return kaku_refresh_elementor_is_plain( $node, $setting )
        ? kaku_refresh_plain_text( $text )
        : trim( kaku_refresh_atomic_html( $setting, $text ) );
}

/**
 * Guarda en un nodo el texto nuevo de su campo, en la forma en que el widget
 * lo tenía. En las formas que llevan al lado el índice de los elementos en
 * línea del texto, ese índice deja de valer con el texto cambiado y se vacía:
 * Elementor lo rehace cuando alguien edita el texto en su editor, nada lo lee
 * al pintar, y así lo escribe él mismo cuando el valor no sale de su editor.
 */
function kaku_refresh_elementor_store( array &$node, string $setting, string $text ): void {
    if ( kaku_refresh_atomic_field( $node ) === null ) {
        $node['settings'][ $setting ] = $text;

        return;
    }

    $prop = $node['settings'][ $setting ];

    switch ( $prop['$$type'] ) {
        case 'html-v3':
            $prop['value']['content']['value'] = $text;
            $prop['value']['children']         = [];
            break;

        case 'html-v2':
            $prop['value']['content']  = $text;
            $prop['value']['children'] = [];
            break;

        default:
            $prop['value'] = $text;
    }

    $node['settings'][ $setting ] = $prop;
}

/**
 * Escribe en el layout el HTML nuevo de cada campo, por su clave. Un campo
 * cuyo texto no cambia se deja como estaba, byte a byte.
 *
 * @param array<string, string> $incoming Clave del campo => HTML.
 * @return array{missing: string[], invalid: string[], changed: int} Claves que
 *         ya no existen en el layout, claves cuyo HTML no cabe en su campo —con
 *         cualquiera de las dos el layout recibido no debe guardarse— y cuántos
 *         campos han cambiado de texto.
 */
function kaku_refresh_elementor_apply( array &$layout, array $incoming ): array {
    $known   = array_column( kaku_refresh_elementor_fields( $layout ), 'key' );
    $missing = array_values( array_diff( array_keys( $incoming ), $known ) );
    $invalid = [];
    $changed = 0;

    kaku_refresh_elementor_walk( $layout, function ( array &$node, string $setting ) use ( $incoming, $known, &$invalid, &$changed ) {
        $key = $node['id'] . ':' . $setting;
        if ( ! isset( $incoming[ $key ] ) || ! in_array( $key, $known, true ) ) {
            return;
        }

        // Lo que se compara con lo guardado es lo que se guardaría: así el
        // reintento de una escritura ya hecha no encuentra nada que cambiar.
        $value = kaku_refresh_elementor_value( $setting, (string) $incoming[ $key ] );
        if ( $value !== null ) {
            $value = kaku_refresh_elementor_storable( $node, $setting, $value );
        }

        if ( $value === null || $value === '' ) {
            $invalid[] = $key;
            return;
        }

        // Igual no es byte a byte: al guardar, Elementor pasa cada texto por
        // kses (ver kaku_save_elementor), que reescribe sin quitar nada —un `&`
        // como `&amp;`, el `;` final de un estilo—. El reintento de una
        // escritura hecha trae el texto de antes de ese saneado, y compararlo
        // por bytes lo tomaría por un cambio y lo rechazaría como deriva.
        $current = trim( (string) kaku_refresh_elementor_text( $node, $setting ) );
        if ( $value !== $current && ! kaku_markup_survives( $value, $current ) ) {
            kaku_refresh_elementor_store( $node, $setting, $value );
            $changed++;
        }
    } );

    return [ 'missing' => $missing, 'invalid' => $invalid, 'changed' => $changed ];
}

/**
 * Tras escribir el layout, guarda la entrada como lo haría Elementor: deja al
 * día la copia en texto que él mantiene en `post_content` —de donde salen el
 * extracto y el buscador—, mueve la fecha de modificación y avisa de que la
 * entrada ha cambiado, que es de lo que cuelgan las cachés de página del sitio
 * y las del propio Elementor. Si Elementor no deja hacer la copia, la entrada
 * se vuelve a guardar con lo que tiene para que el aviso salga, y solo si ese
 * guardado no le quita nada a esa copia, que WordPress filtra en cada guardado
 * (ver kaku_content_survives_filter); cuando se la quitaría, se vacía al menos
 * la caché de la entrada, donde también se enganchan las cachés de página.
 */
function kaku_refresh_elementor_sync_plain_text( int $post_id ): void {
    $synced  = false;
    $buffers = ob_get_level();

    try {
        if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->db )
             && method_exists( \Elementor\Plugin::$instance->db, 'save_plain_text' ) ) {
            \Elementor\Plugin::$instance->db->save_plain_text( $post_id );
            $synced = true;
        }
    } catch ( \Throwable $e ) {
        // Elementor pinta los widgets dentro de un búfer: si uno falla a
        // medias, lo que llevaba pintado saldría por delante de la respuesta.
        while ( ob_get_level() > $buffers ) {
            ob_end_clean();
        }

        kaku_debug_log( 'could not refresh the Elementor plain-text copy of post ' . $post_id . ': ' . $e->getMessage() );
    }

    if ( $synced ) {
        return;
    }

    $post = get_post( $post_id );

    if ( $post && kaku_content_survives_filter( (string) $post->post_content ) ) {
        wp_update_post( [ 'ID' => $post_id ] );

        return;
    }

    clean_post_cache( $post_id );
}
