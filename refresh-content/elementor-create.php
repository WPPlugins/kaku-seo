<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Widgets nuevos en una entrada de Elementor.
 *
 * Lo que un refresh añade a una entrada cuyo texto va en piezas sueltas —un
 * encabezado en su widget, cada párrafo en el suyo— no cabe en ninguno de los
 * widgets que hay. Llega como «campos nuevos»: con una clave que no es la de
 * ningún elemento (`new-1:title`) y en el sitio que ocupan en la lectura,
 * detrás de un campo que ya existe. Aquí se convierten en widgets.
 *
 * Cada uno se copia del widget de su clase que tiene más cerca —mismo tipo,
 * mismos ajustes y estilos, y el texto nuevo—, que es lo que hace que se pinte
 * como el resto de la entrada: un encabezado escrito dentro de un widget de
 * texto no lleva el estilo de los encabezados de la página. Y se coloca como
 * está hecha la entrada: si cada sección tiene su contenedor, la sección nueva
 * estrena uno igual, vacío de todo lo demás; si los widgets van seguidos en
 * uno solo, entra a continuación.
 *
 * El id de cada widget sale de lo que se escribe, no del azar: repetir una
 * escritura cuya respuesta se perdió encuentra los widgets ya creados y no los
 * duplica.
 */

/** Clave de un campo nuevo: (1) el ajuste que guardará su texto. */
const KAKU_REFRESH_NEW_FIELD = '/^new-[0-9]{1,3}:(editor|title|paragraph)$/';

/** Widgets que una escritura puede crear. Un refresh da para una fracción. */
const KAKU_REFRESH_MAX_NEW_FIELDS = 100;

/**
 * Elementos que solo agrupan a otros: los únicos que se copian, vacíos, para
 * envolver un widget nuevo.
 */
const KAKU_REFRESH_WRAPPERS = [ 'container', 'section', 'column', 'e-div-block', 'e-flexbox', 'e-grid' ];

/**
 * De ellos, los que admiten cualquier elemento como hijo. Una sección solo
 * admite columnas, así que junto a una columna no se puede poner otra cosa.
 */
const KAKU_REFRESH_OPEN_WRAPPERS = [ 'container', 'column', 'e-div-block', 'e-flexbox', 'e-grid' ];

/**
 * El layout visto como hace falta para colocar algo en él: sus campos de texto
 * en orden de lectura, cada uno con el camino hasta su elemento —la posición
 * de cada antepasado entre sus hermanos— y el nivel de los encabezados, y el
 * camino de cada id que aparece en él.
 *
 * @return array{fields: array<int, array{key: string, setting: string, path: int[], level: ?int}>, ids: array<string, int[]>}
 */
function kaku_refresh_elementor_map( array $layout ): array {
    $fields = [];
    $ids    = [];
    $seen   = [];

    $visit = function ( array $nodes, array $path, bool $readable ) use ( &$visit, &$fields, &$ids, &$seen ) {
        $position = -1;

        foreach ( $nodes as $node ) {
            $position++;
            if ( ! is_array( $node ) ) {
                continue;
            }

            $here = array_merge( $path, [ $position ] );
            if ( isset( $node['id'] ) && is_string( $node['id'] ) && ! isset( $ids[ $node['id'] ] ) ) {
                $ids[ $node['id'] ] = $here;
            }

            // Lo que hay dentro de un elemento de interfaz no es texto del
            // artículo, pero sus ids siguen ocupados.
            $inside  = $readable && ! kaku_refresh_elementor_is_interface( $node );
            $setting = $inside ? kaku_refresh_elementor_field( $node ) : null;

            if ( $setting !== null ) {
                $key          = $node['id'] . ':' . $setting;
                $tag          = $setting === 'title' ? kaku_refresh_elementor_tag( $node, 'title' ) : null;
                $seen[ $key ] = ( $seen[ $key ] ?? 0 ) + 1;
                $fields[]     = [
                    'key'     => $key,
                    'setting' => $setting,
                    'path'    => $here,
                    'level'   => $tag === null ? null : (int) substr( $tag, 1 ),
                ];
            }

            if ( ! empty( $node['elements'] ) && is_array( $node['elements'] ) ) {
                $visit( $node['elements'], $here, $inside );
            }
        }
    };
    $visit( $layout, [], true );

    // Una clave repetida no identifica a ningún campo (ver kaku_refresh_elementor_fields).
    $fields = array_values( array_filter( $fields, function ( array $field ) use ( $seen ) {
        return $seen[ $field['key'] ] === 1;
    } ) );

    return [ 'fields' => $fields, 'ids' => $ids ];
}

/** El elemento que hay al final de un camino, o null si el camino no lleva a ninguno. */
function kaku_refresh_elementor_node_at( array $layout, array $path ): ?array {
    $nodes = $layout;
    $node  = null;

    foreach ( $path as $position ) {
        $nodes = array_values( $nodes );
        if ( ! isset( $nodes[ $position ] ) || ! is_array( $nodes[ $position ] ) ) {
            return null;
        }

        $node  = $nodes[ $position ];
        $nodes = isset( $node['elements'] ) && is_array( $node['elements'] ) ? $node['elements'] : [];
    }

    return $node;
}

/** ¿Es el elemento de alguno de esos tipos? */
function kaku_refresh_elementor_is_type( ?array $node, array $types ): bool {
    return $node !== null && isset( $node['elType'] ) && is_string( $node['elType'] ) && in_array( $node['elType'], $types, true );
}

/** ¿Empieza un camino por otro? */
function kaku_refresh_elementor_is_under( array $path, array $ancestor ): bool {
    return array_slice( $path, 0, count( $ancestor ) ) === $ancestor;
}

/** Cuántos campos de texto hay dentro del elemento de ese camino. */
function kaku_refresh_elementor_fields_under( array $fields, array $path ): int {
    $count = 0;
    foreach ( $fields as $field ) {
        $count += kaku_refresh_elementor_is_under( $field['path'], $path ) ? 1 : 0;
    }

    return $count;
}

/**
 * El campo más cercano a una posición que cumple una condición, mirando
 * primero hacia atrás —el que se lee justo antes es el que más se le parece—
 * y después hacia delante.
 */
function kaku_refresh_elementor_nearest( array $fields, int $from, callable $matches ): ?int {
    for ( $i = $from; $i >= 0; $i-- ) {
        if ( $matches( $fields[ $i ] ) ) {
            return $i;
        }
    }

    for ( $i = $from + 1; $i < count( $fields ); $i++ ) {
        if ( $matches( $fields[ $i ] ) ) {
            return $i;
        }
    }

    return null;
}

/**
 * Un id que no está en uso, derivado de una semilla: la misma semilla sobre el
 * mismo layout da siempre el mismo.
 *
 * @param array<string, bool> $taken Ids en uso; el nuevo queda apuntado.
 */
function kaku_refresh_elementor_fresh_id( string $seed, array &$taken ): string {
    for ( $salt = 0; ; $salt++ ) {
        $id = substr( md5( $seed . '|' . $salt ), 0, 7 );

        if ( ! isset( $taken[ $id ] ) ) {
            $taken[ $id ] = true;

            return $id;
        }
    }
}

/**
 * ¿Es el elemento un campo de esa clase con ese mismo texto? Es como se
 * reconoce el widget que una escritura anterior ya creó.
 */
function kaku_refresh_elementor_holds( ?array $node, string $setting, string $value, ?string $tag ): bool {
    if ( $node === null || kaku_refresh_elementor_field( $node ) !== $setting ) {
        return false;
    }

    if ( $setting === 'title' && kaku_refresh_elementor_tag( $node, 'title' ) !== $tag ) {
        return false;
    }

    return trim( (string) kaku_refresh_elementor_text( $node, $setting ) ) === kaku_refresh_elementor_storable( $node, $setting, $value );
}

/**
 * El id de un widget nuevo, y si ya existe: sale de la entrada, del campo que
 * lo precede, de su puesto detrás de él y de su texto, así que la misma
 * escritura repetida vuelve a dar con el widget que creó la primera vez.
 *
 * @return array{id: string, exists: bool}
 */
function kaku_refresh_elementor_widget_id( array $layout, array $ids, string $seed, string $setting, string $value, ?string $tag, array &$taken ): array {
    for ( $salt = 0; ; $salt++ ) {
        $id = substr( md5( $seed . '|' . $salt ), 0, 7 );

        if ( ! isset( $taken[ $id ] ) ) {
            $taken[ $id ] = true;

            return [ 'id' => $id, 'exists' => false ];
        }

        if ( isset( $ids[ $id ] ) && kaku_refresh_elementor_holds( kaku_refresh_elementor_node_at( $layout, $ids[ $id ] ), $setting, $value, $tag ) ) {
            return [ 'id' => $id, 'exists' => true ];
        }
    }
}

/**
 * Copia de un elemento, vacía de hijos y con otro id: mismo tipo, mismos
 * ajustes y mismos estilos. Lo que identifica al original no se copia —su id
 * de CSS, las animaciones atadas a su id—, y los estilos propios de un elemento
 * atómico, que llevan el id del elemento en el suyo, estrenan uno.
 */
function kaku_refresh_elementor_clone( array $source, string $id ): array {
    $node             = $source;
    $node['id']       = $id;
    $node['elements'] = [];
    unset( $node['interactions'] );

    if ( ! isset( $node['settings'] ) || ! is_array( $node['settings'] ) ) {
        $node['settings'] = [];
    }
    unset( $node['settings']['_element_id'], $node['settings']['_cssid'] );

    if ( empty( $node['styles'] ) || ! is_array( $node['styles'] ) ) {
        return $node;
    }

    $renamed = [];
    $styles  = [];
    foreach ( $node['styles'] as $style_id => $style ) {
        $new_id                         = 'e-' . $id . '-' . substr( md5( $id . '|' . $style_id ), 0, 7 );
        $renamed[ (string) $style_id ] = $new_id;

        if ( is_array( $style ) ) {
            $style['id'] = $new_id;
        }
        $styles[ $new_id ] = $style;
    }
    $node['styles'] = $styles;

    foreach ( $node['settings'] as $name => $setting ) {
        if ( ! is_array( $setting ) || ( $setting['$$type'] ?? '' ) !== 'classes' || ! isset( $setting['value'] ) || ! is_array( $setting['value'] ) ) {
            continue;
        }

        $node['settings'][ $name ]['value'] = array_map( function ( $class ) use ( $renamed ) {
            return is_string( $class ) && isset( $renamed[ $class ] ) ? $renamed[ $class ] : $class;
        }, $setting['value'] );
    }

    return $node;
}

/**
 * Un widget de texto nuevo, copiado de otro: su aspecto es el del original y
 * su texto, el que llega. El enlace del original no se copia —un encabezado
 * nuevo no lleva a donde llevaba otro—, y un encabezado toma su nivel de su
 * propio HTML.
 */
function kaku_refresh_elementor_new_widget( array $template, string $id, string $setting, string $value, ?string $tag ): array {
    $node = kaku_refresh_elementor_clone( $template, $id );
    unset( $node['settings']['link'] );

    if ( isset( $node['settings']['__dynamic__'] ) && is_array( $node['settings']['__dynamic__'] ) ) {
        unset( $node['settings']['__dynamic__']['link'] );
    }

    if ( $setting === 'title' && $tag !== null && kaku_refresh_elementor_tag( $node, 'title' ) !== $tag ) {
        if ( kaku_refresh_atomic_field( $node ) === null ) {
            $node['settings']['header_size'] = $tag;
        } else {
            // Elementor la admite envuelta en su tipo o como texto a secas: se
            // deja como la tenía el original.
            $node['settings']['tag'] = isset( $node['settings']['tag'] ) && is_string( $node['settings']['tag'] )
                ? $tag
                : [ '$$type' => 'string', 'value' => $tag ];
        }
    }

    kaku_refresh_elementor_store( $node, $setting, kaku_refresh_elementor_storable( $node, $setting, $value ) );

    return $node;
}

/**
 * La unidad junto a la que se coloca lo nuevo: el elemento del campo que lo
 * precede o, si está envuelto en elementos que son solo suyos, el más alto de
 * ellos. Lo nuevo entra detrás de la unidad, como hermano suyo.
 *
 * «Solo suyos» depende de lo que se añade. Una sección nueva sube mientras el
 * elemento no lleve texto de otra sección —los campos desde `$from`, donde
 * empieza la sección en curso, hasta el que precede a lo nuevo—: así, donde
 * cada sección tiene su contenedor, la nueva va detrás de él y no dentro. Sube
 * también por lo que no es un simple contenedor —el panel de unas pestañas, el
 * cuerpo de un acordeón—: la sección que sigue a unas pestañas enteras va
 * detrás de ellas, no dentro de la última, donde solo se vería al abrirla. Un
 * texto suelto (`$lone`) sube solo por contenedores, y mientras no lleven nada
 * más que el campo, que es el caso de los layouts con un contenedor por
 * widget: el párrafo que se añade tras otro de una pestaña es de esa pestaña.
 * Y ninguno sube a un elemento que lleva todo el texto de la entrada: ese
 * envuelve el artículo, no una parte, y lo nuevo va dentro de él.
 *
 * @return int[] Camino de la unidad.
 */
function kaku_refresh_elementor_unit( array $layout, array $fields, int $anchor, int $from, bool $lone ): array {
    $path = $fields[ $anchor ]['path'];
    $unit = $path;

    while ( count( $unit ) > 1 ) {
        $parent = array_slice( $unit, 0, -1 );
        $node   = kaku_refresh_elementor_node_at( $layout, $parent );

        if ( $node === null || ( $lone && ! kaku_refresh_elementor_is_type( $node, KAKU_REFRESH_WRAPPERS ) ) ) {
            break;
        }

        if ( $lone && count( $node['elements'] ) !== 1 ) {
            break;
        }

        if ( kaku_refresh_elementor_fields_under( $fields, $parent ) === count( $fields ) ) {
            break;
        }

        foreach ( $fields as $i => $field ) {
            if ( ( $i < $from || $i > $anchor ) && kaku_refresh_elementor_is_under( $field['path'], $parent ) ) {
                break 2;
            }
        }

        $unit = $parent;
    }

    // Quien recibe lo nuevo tiene que admitirlo: si no, se baja un nivel.
    while ( count( $unit ) < count( $path ) && ! kaku_refresh_elementor_admits_after( $layout, $unit ) ) {
        $unit = array_slice( $path, 0, count( $unit ) + 1 );
    }

    return $unit;
}

/**
 * ¿Se puede poner algo detrás de este elemento, como hermano suyo? Dentro de
 * un contenedor que admite cualquier hijo, sí: junto a una columna o al panel
 * de unas pestañas sería una columna o una pestaña más. En el primer nivel del
 * layout solo junto a un contenedor, que es lo único que cabe ahí.
 */
function kaku_refresh_elementor_admits_after( array $layout, array $unit ): bool {
    if ( count( $unit ) === 1 ) {
        return kaku_refresh_elementor_is_type( kaku_refresh_elementor_node_at( $layout, $unit ), KAKU_REFRESH_WRAPPERS );
    }

    return kaku_refresh_elementor_is_type( kaku_refresh_elementor_node_at( $layout, array_slice( $unit, 0, -1 ) ), KAKU_REFRESH_OPEN_WRAPPERS );
}

/**
 * Los contenedores que envuelven a un elemento por debajo de otro, de fuera a
 * dentro: los que hay que copiar para que un widget nuevo quede envuelto como
 * su original. Null si el elemento no cuelga de ahí, o si entre medias hay
 * algo que no es un simple contenedor —unas pestañas, un acordeón—, que no se
 * puede copiar vacío.
 *
 * @return array<int, int[]>|null Caminos de los contenedores.
 */
function kaku_refresh_elementor_wrappers( array $layout, array $path, array $below ): ?array {
    if ( ! kaku_refresh_elementor_is_under( $path, $below ) ) {
        return null;
    }

    $wrappers = [];
    for ( $depth = count( $below ) + 1; $depth < count( $path ); $depth++ ) {
        $wrapper = array_slice( $path, 0, $depth );

        if ( ! kaku_refresh_elementor_is_type( kaku_refresh_elementor_node_at( $layout, $wrapper ), KAKU_REFRESH_WRAPPERS ) ) {
            return null;
        }
        $wrappers[] = $wrapper;
    }

    return $wrappers;
}

/**
 * Monta los widgets nuevos de un grupo dentro de copias de los contenedores de
 * sus originales. Dos seguidos comparten la copia si sus originales comparten
 * el contenedor —el encabezado y el texto de una sección—; el contenedor que
 * envuelve un solo campo se copia una vez por widget, que es como está hecho.
 *
 * @param array<int, array{node: array, wrappers: array<int, int[]>}> $widgets
 * @return array<int, array> Elementos de primer nivel, listos para insertar.
 */
function kaku_refresh_elementor_assemble( array $layout, array $fields, array $widgets, array &$taken ): array {
    $top  = [];
    $open = [];

    foreach ( $widgets as $widget ) {
        $kept = 0;
        while ( $kept < count( $open ) && $kept < count( $widget['wrappers'] )
                && $open[ $kept ]->source === implode( '/', $widget['wrappers'][ $kept ] ) && $open[ $kept ]->shared ) {
            $kept++;
        }
        $open = array_slice( $open, 0, $kept );

        for ( $depth = $kept; $depth < count( $widget['wrappers'] ); $depth++ ) {
            $source  = $widget['wrappers'][ $depth ];
            $wrapper = (object) [
                'source'   => implode( '/', $source ),
                'shared'   => kaku_refresh_elementor_fields_under( $fields, $source ) > 1,
                'node'     => kaku_refresh_elementor_clone(
                    (array) kaku_refresh_elementor_node_at( $layout, $source ),
                    kaku_refresh_elementor_fresh_id( $widget['node']['id'] . '|wrapper|' . $depth, $taken )
                ),
                'children' => [],
            ];

            if ( $open === [] ) {
                $top[] = $wrapper;
            } else {
                $open[ count( $open ) - 1 ]->children[] = $wrapper;
            }
            $open[] = $wrapper;
        }

        $leaf = (object) [ 'node' => $widget['node'], 'children' => [] ];
        if ( $open === [] ) {
            $top[] = $leaf;
        } else {
            $open[ count( $open ) - 1 ]->children[] = $leaf;
        }
    }

    return array_map( 'kaku_refresh_elementor_assembled', $top );
}

/** El elemento de un nodo del montaje, con sus hijos dentro. */
function kaku_refresh_elementor_assembled( $entry ): array {
    $node = $entry->node;

    if ( $entry->children !== [] ) {
        $node['elements'] = array_map( 'kaku_refresh_elementor_assembled', $entry->children );
    }

    return $node;
}

/** Inserta elementos en el layout, en la posición que indica un camino. */
function kaku_refresh_elementor_insert_at( array &$nodes, array $path, array $new ): void {
    $position = array_shift( $path );

    if ( $path === [] ) {
        array_splice( $nodes, $position, 0, $new );

        return;
    }

    $keys = array_keys( $nodes );
    if ( ! isset( $keys[ $position ] ) || ! is_array( $nodes[ $keys[ $position ] ] ) ) {
        return;
    }

    $key = $keys[ $position ];
    if ( ! isset( $nodes[ $key ]['elements'] ) || ! is_array( $nodes[ $key ]['elements'] ) ) {
        $nodes[ $key ]['elements'] = [];
    }

    kaku_refresh_elementor_insert_at( $nodes[ $key ]['elements'], $path, $new );
}

/** Orden de dos caminos en la lectura del layout. */
function kaku_refresh_elementor_compare_paths( array $a, array $b ): int {
    foreach ( $a as $depth => $position ) {
        if ( ! isset( $b[ $depth ] ) ) {
            return 1;
        }
        if ( $position !== $b[ $depth ] ) {
            return $position <=> $b[ $depth ];
        }
    }

    return count( $a ) <=> count( $b );
}

/**
 * Crea en el layout los widgets de los campos nuevos.
 *
 * Todo o nada: si algún campo no se puede crear, el layout no se toca. Los
 * widgets que una escritura anterior ya creó se dan por hechos; si de los que
 * van detrás de un mismo campo existen unos sí y otros no, el layout no es el
 * que dejó esa escritura y tampoco el que se analizó.
 *
 * @param array<string, array<int, array{key: string, setting: string, html: string}>> $runs
 *        Clave del campo que los precede => campos nuevos, en orden.
 * @return array{missing: string[], invalid: string[], conflict: bool, created: int}
 *         Campos de referencia que ya no existen, campos nuevos que no se
 *         pueden crear, si lo creado antes está a medias y cuántos widgets se
 *         han creado.
 */
function kaku_refresh_elementor_create( array &$layout, array $runs, int $post_id ): array {
    $outcome = [ 'missing' => [], 'invalid' => [], 'conflict' => false, 'created' => 0 ];
    if ( $runs === [] ) {
        return $outcome;
    }

    $map      = kaku_refresh_elementor_map( $layout );
    $fields   = $map['fields'];
    $position = array_flip( array_column( $fields, 'key' ) );
    $taken    = array_fill_keys( array_map( 'strval', array_keys( $map['ids'] ) ), true );

    $insertions = [];

    foreach ( $runs as $anchor_key => $new_fields ) {
        if ( ! isset( $position[ $anchor_key ] ) ) {
            $outcome['missing'][] = (string) $anchor_key;
            continue;
        }

        $anchor = $position[ $anchor_key ];
        $items  = [];
        $exist  = 0;

        // El encabezado bajo el que cae cada campo nuevo y de qué widget se copia.
        $heading_template = null;
        $group            = 0;

        foreach ( array_values( $new_fields ) as $order => $field ) {
            $setting = $field['setting'];
            $value   = kaku_refresh_elementor_value( $setting, $field['html'] );
            $tag     = $setting === 'title' && preg_match( KAKU_REFRESH_ONE_ELEMENT, trim( $field['html'] ), $match ) ? strtolower( $match[1] ) : null;

            if ( $value === null || ( $setting === 'title' && ! in_array( $tag, KAKU_REFRESH_HEADING_TAGS, true ) ) ) {
                $outcome['invalid'][] = $field['key'];
                continue;
            }

            if ( $setting === 'title' ) {
                $level    = (int) substr( $tag, 1 );
                $template = kaku_refresh_elementor_nearest( $fields, $anchor, function ( array $candidate ) use ( $level ) {
                    return $candidate['setting'] === 'title' && $candidate['level'] === $level;
                } );

                if ( $template === null ) {
                    $template = kaku_refresh_elementor_nearest( $fields, $anchor, function ( array $candidate ) {
                        return $candidate['setting'] === 'title';
                    } );
                }

                $heading_template = $template;
                $group++;
            } else {
                // El texto de una sección nueva se copia del que lleva la
                // sección de la que se copió su encabezado: van juntos.
                $template = null;
                for ( $i = $heading_template === null ? count( $fields ) : $heading_template + 1; $i < count( $fields ) && $fields[ $i ]['setting'] !== 'title'; $i++ ) {
                    if ( $fields[ $i ]['setting'] === $setting ) {
                        $template = $i;
                        break;
                    }
                }

                if ( $template === null ) {
                    $template = kaku_refresh_elementor_nearest( $fields, $anchor, function ( array $candidate ) use ( $setting ) {
                        return $candidate['setting'] === $setting;
                    } );
                }
            }

            if ( $template === null ) {
                $outcome['invalid'][] = $field['key'];
                continue;
            }

            $seed  = implode( '|', [ $post_id, $anchor_key, $order, $setting, $field['html'] ] );
            $id    = kaku_refresh_elementor_widget_id( $layout, $map['ids'], $seed, $setting, $value, $tag, $taken );
            $exist += $id['exists'] ? 1 : 0;

            $items[] = [
                'id'       => $id['id'],
                'setting'  => $setting,
                'value'    => $value,
                'tag'      => $tag,
                'template' => $template,
                'group'    => $group,
                'level'    => $setting === 'title' ? (int) substr( $tag, 1 ) : null,
            ];
        }

        if ( $exist === count( $items ) || $items === [] ) {
            continue;
        }

        if ( $exist > 0 ) {
            $outcome['conflict'] = true;
            continue;
        }

        // Cada grupo —lo que precede al primer encabezado, y cada encabezado
        // con su texto— se coloca junto a su unidad. Los grupos se leen en
        // orden, así que ninguno puede quedar más adentro que el anterior.
        $from = $anchor;
        $unit = null;

        foreach ( array_unique( array_column( $items, 'group' ) ) as $group ) {
            $members = array_values( array_filter( $items, function ( array $item ) use ( $group ) {
                return $item['group'] === $group;
            } ) );
            $level   = $members[0]['level'];

            if ( $level !== null ) {
                $start = null;
                for ( $i = $anchor; $i >= 0; $i-- ) {
                    if ( $fields[ $i ]['setting'] === 'title' && $fields[ $i ]['level'] <= $level ) {
                        $start = $i;
                        break;
                    }
                }
                $from = min( $from, $start === null ? 0 : $start );
            }

            $found = kaku_refresh_elementor_unit( $layout, $fields, $anchor, $from, $level === null );
            $unit  = $unit !== null && ! kaku_refresh_elementor_is_under( $unit, $found ) ? $unit : $found;
            $below = array_slice( $unit, 0, -1 );

            $widgets = [];
            foreach ( $members as $member ) {
                $source   = $fields[ $member['template'] ]['path'];
                $wrappers = kaku_refresh_elementor_wrappers( $layout, $source, $below );

                if ( $wrappers === null ) {
                    $wrappers = (array) kaku_refresh_elementor_wrappers( $layout, $fields[ $anchor ]['path'], $below );
                }

                $widgets[] = [
                    'node'     => kaku_refresh_elementor_new_widget( (array) kaku_refresh_elementor_node_at( $layout, $source ), $member['id'], $member['setting'], $member['value'], $member['tag'] ),
                    'wrappers' => $wrappers,
                ];
            }

            $at                 = array_merge( $below, [ $unit[ count( $unit ) - 1 ] + 1 ] );
            $slot               = implode( '/', $at );
            $insertions[ $slot ] = [
                'at'    => $at,
                'nodes' => array_merge( $insertions[ $slot ]['nodes'] ?? [], kaku_refresh_elementor_assemble( $layout, $fields, $widgets, $taken ) ),
            ];
            $outcome['created'] += count( $members );
        }
    }

    if ( $outcome['missing'] !== [] || $outcome['invalid'] !== [] || $outcome['conflict'] ) {
        $outcome['created'] = 0;

        return $outcome;
    }

    // De la última posición a la primera: insertar en una no mueve las anteriores.
    usort( $insertions, function ( array $a, array $b ) {
        return kaku_refresh_elementor_compare_paths( $b['at'], $a['at'] );
    } );

    foreach ( $insertions as $insertion ) {
        kaku_refresh_elementor_insert_at( $layout, $insertion['at'], $insertion['nodes'] );
    }

    return $outcome;
}

/**
 * Tira el CSS que Elementor guarda ya calculado de los estilos propios de los
 * elementos atómicos de una entrada. Los widgets nuevos estrenan estilos, y
 * con ese CSS en caché se pintarían sin ellos. Elementor lo rehace en la
 * siguiente visita.
 */
function kaku_refresh_elementor_forget_styles( int $post_id ): void {
    try {
        if ( has_action( 'elementor/atomic-widgets/styles/clear' ) ) {
            do_action( 'elementor/atomic-widgets/styles/clear', [ 'local', $post_id ] );
        } elseif ( class_exists( '\Elementor\Modules\AtomicWidgets\Cache_Validity' ) ) {
            ( new \Elementor\Modules\AtomicWidgets\Cache_Validity() )->invalidate( [ 'local', $post_id ] );
        }
    } catch ( \Throwable $e ) {
        kaku_debug_log( 'could not clear the Elementor atomic styles of post ' . $post_id . ': ' . $e->getMessage() );
    }
}
