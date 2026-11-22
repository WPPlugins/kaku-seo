<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * POST /kaku/v1/images/{id}/optimize
 *
 * Aplica alt text al attachment indicado siguiendo la operativa NATIVA de
 * Polylang/WPML. Para multi-idioma, Kaku auto-crea los attachments hermanos
 * que falten usando la API del plugin de idiomas — sin metas custom, sin
 * filters de render. Los siblings resultantes son indistinguibles de los
 * que crearía el usuario clickando "+ Add new translation" en su Media
 * Library: al desinstalar Kaku, todo sigue funcionando con Polylang/WPML.
 *
 * Modos:
 *
 *   1) Single-language (body: `alt`):
 *      Escribe `_wp_attachment_image_alt` en el attachment indicado.
 *
 *   2) Multi-language (body: `alts` = {lang_code: alt}):
 *      Flujo en 3 fases para evitar el caché interno de Polylang entre
 *      llamadas a `pll_get_post_translations`:
 *
 *        FASE A — resolver el attachment_id que se usará para cada lang.
 *                 Default → original. Otros → sibling existente o
 *                 attachment nuevo creado clonando el original (mismo
 *                 archivo en disco). Aquí NO se toca Polylang todavía.
 *        FASE B — `pll_set_post_language` para cada attachment del grupo
 *                 (non-default primero, default al final) + UNA SOLA
 *                 llamada a `pll_save_post_translations` con el grupo
 *                 completo (los miembros que ya tenía más los del map).
 *                 Así Polylang construye el grupo en una operación atómica.
 *        FASE C — escribir `_wp_attachment_image_alt` en cada attachment
 *                 del map.
 *
 * Solo se aceptan los idiomas activos del sitio. Soporte: Polylang con la
 * traducción de medios activa, WPML solo si el addon "WPML Media Translation"
 * está activo (las funciones que necesitamos vienen del addon). Sin ellos,
 * los idiomas no-default se descartan silenciosamente.
 */
add_action( 'rest_api_init', function () {
    register_rest_route( 'kaku/v1', '/images/(?P<id>\d+)/optimize', [
        'methods'             => 'POST',
        'callback'            => 'kaku_handle_optimize_image',
        'permission_callback' => 'kaku_rest_permission',
        'args'                => [
            'id' => [
                'validate_callback' => fn( $v ) => is_numeric( $v ),
            ],
        ],
    ] );
} );

function kaku_handle_optimize_image( WP_REST_Request $request ) {
    $attachment_id = (int) $request->get_param( 'id' );
    $post          = get_post( $attachment_id );

    // El listado de Kaku solo trae imágenes: un adjunto que ya no lo es responde
    // como uno que no existe.
    if ( ! $post || $post->post_type !== 'attachment' || ! wp_attachment_is_image( $attachment_id ) ) {
        return new WP_Error( 'not_found', 'Attachment not found', [ 'status' => 404 ] );
    }

    $alt        = $request->get_param( 'alt' );
    $alts_input = $request->get_param( 'alts' );

    if ( ! is_string( $alt ) && ! is_array( $alts_input ) ) {
        return new WP_Error( 'bad_request', 'Missing alt or alts field', [ 'status' => 400 ] );
    }

    $applied_default  = null;
    $applied_langs    = [];
    $created_siblings = []; // lang_code => new attachment ID
    $previous_alts    = []; // lang_code => alt que había antes de escribir

    // Alt previo del attachment principal, leído antes de cualquier escritura:
    // es el snapshot que permite deshacer la optimización más tarde.
    $previous_default = (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );

    // Modo single-language.
    if ( is_string( $alt ) ) {
        $applied_default = kaku_write_attachment_alt( $attachment_id, $alt );
    }

    // Modo multi-language.
    if ( is_array( $alts_input ) && ! empty( $alts_input ) ) {
        $plugin       = kaku_resolve_languages_plugin();
        $default_lang = kaku_resolve_default_language();

        // Solo los idiomas activos del sitio: con un código que no lo es se
        // clonaría en cada llamada un attachment que ningún grupo de traducción
        // recoge, y se reportaría como aplicado.
        $alts_input = kaku_filter_alt_languages( $alts_input, kaku_site_language_codes() );

        // ── FASE A: resolver target_map[lang] = att_id ──────────────────
        // Procesamos el default primero para garantizar su slot canónico.
        $ordered = $alts_input;
        if ( $default_lang && isset( $ordered[ $default_lang ] ) ) {
            $default_alt_val = $ordered[ $default_lang ];
            unset( $ordered[ $default_lang ] );
            $ordered = [ $default_lang => $default_alt_val ] + $ordered;
        }

        $target_map = []; // lang_code => attachment_id
        $alt_map    = []; // attachment_id => alt_text

        foreach ( $ordered as $lang_code => $lang_alt ) {
            if ( ! is_string( $lang_code ) || ! is_string( $lang_alt ) ) continue;

            // Default lang → original.
            if ( $default_lang && $lang_code === $default_lang ) {
                $target_map[ $lang_code ] = $attachment_id;
                $alt_map[ $attachment_id ] = $lang_alt;
                continue;
            }

            // Sin plugin compatible → no podemos crear sibling.
            if ( $plugin !== 'polylang' && $plugin !== 'wpml' ) {
                continue;
            }

            // Sibling existente (creado por el usuario o por una optimización
            // previa de Kaku, da igual — es nativo).
            $existing = kaku_resolve_existing_sibling( $attachment_id, $lang_code, $plugin );
            if ( $existing > 0 && $existing !== $attachment_id && ! in_array( $existing, $target_map, true ) ) {
                $target_map[ $lang_code ] = $existing;
                $alt_map[ $existing ] = $lang_alt;
                continue;
            }

            // Un alt vacío no justifica crear un sibling: es el caso del revert,
            // que solo tiene que limpiar los attachments que ya existen.
            if ( $lang_alt === '' ) {
                continue;
            }

            // Crear sibling nuevo clonando el post original (mismo archivo).
            $new_id = kaku_clone_attachment_post( $attachment_id, $lang_code );
            if ( $new_id > 0 ) {
                $target_map[ $lang_code ] = $new_id;
                $alt_map[ $new_id ] = $lang_alt;
                $created_siblings[ $lang_code ] = $new_id;
                continue;
            }
        }

        // ── FASE B: linkar con Polylang/WPML (una sola operación) ──────
        if ( $plugin === 'polylang' && ! empty( $target_map ) ) {
            kaku_polylang_link_translations( $attachment_id, $target_map, $default_lang );
        } elseif ( $plugin === 'wpml' && ! empty( $target_map ) ) {
            kaku_wpml_link_translations( $attachment_id, $target_map, $default_lang );
        }

        // Snapshot por idioma antes de escribir nada del map: los siblings que
        // Kaku acaba de clonar no traen alt, y los que ya existían pueden tener
        // uno puesto a mano por el usuario. Sin esto, deshacer la optimización
        // solo podía restaurar el idioma por defecto.
        foreach ( $target_map as $lang_code => $att_id ) {
            $previous_alts[ $lang_code ] = (int) $att_id === $attachment_id
                ? $previous_default
                : (string) get_post_meta( (int) $att_id, '_wp_attachment_image_alt', true );
        }

        // ── FASE C: escribir alts ───────────────────────────────────────
        foreach ( $alt_map as $att_id => $alt_text ) {
            $written = kaku_write_attachment_alt( (int) $att_id, $alt_text );
            if ( (int) $att_id === $attachment_id ) {
                $applied_default = $written;
            }
        }

        $applied_langs = array_keys( $target_map );
    }

    return rest_ensure_response( [
        'success'          => true,
        'attachment_id'    => $attachment_id,
        'alt'              => $applied_default,
        'applied_langs'    => array_values( array_unique( $applied_langs ) ),
        'created_siblings' => $created_siblings,
        // Snapshot para el revert: lo que había en cada attachment del grupo
        // antes de esta escritura.
        'previous_alt'     => $previous_default,
        'previous_alts'    => $previous_alts,
    ] );
}

/**
 * Devuelve 'polylang', 'wpml' o '' según qué plugin de idiomas está activo y
 * expone API utilizable para crear traducciones de attachment.
 */
function kaku_resolve_languages_plugin(): string {
    // Con la traducción de medios apagada, Polylang no trata los attachments
    // como traducibles: un hermano clonado no entraría en ningún grupo.
    if (
        function_exists( 'pll_set_post_language' )
        && function_exists( 'pll_save_post_translations' )
        && function_exists( 'pll_is_translated_post_type' )
        && pll_is_translated_post_type( 'attachment' )
    ) {
        return 'polylang';
    }
    // WPML necesita el addon Media Translation para que la duplicación tenga
    // sentido — si no, los attachments no se asocian por idioma.
    if ( defined( 'ICL_SITEPRESS_VERSION' ) && defined( 'WPML_MEDIA_VERSION' ) ) {
        return 'wpml';
    }
    return '';
}

/**
 * Códigos de los idiomas activos del sitio, en el formato en que el plugin se
 * los comunica a Kaku (slug de Polylang, código de WPML), o [] si no hay plugin.
 *
 * @return string[]
 */
function kaku_site_language_codes(): array {
    if ( function_exists( 'pll_languages_list' ) ) {
        $codes = pll_languages_list( [ 'fields' => 'slug' ] );
    } elseif ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
        $active = apply_filters( 'wpml_active_languages', null, [ 'skip_missing' => 0 ] );
        $codes  = is_array( $active ) ? array_keys( $active ) : [];
    } else {
        $codes = [];
    }

    return array_values( array_filter( array_map( 'strval', (array) $codes ), 'strlen' ) );
}

/**
 * Los alts de `$alts` cuyo idioma está entre `$allowed`, descartando lo que no
 * sea texto.
 *
 * @param  array<mixed, mixed> $alts
 * @param  string[]            $allowed
 * @return array<string, string>
 */
function kaku_filter_alt_languages( array $alts, array $allowed ): array {
    $filtered = [];
    foreach ( $alts as $lang_code => $alt ) {
        if ( is_string( $lang_code ) && is_string( $alt ) && in_array( $lang_code, $allowed, true ) ) {
            $filtered[ $lang_code ] = $alt;
        }
    }

    return $filtered;
}

/**
 * Devuelve el código del idioma default del sitio, o '' si no hay plugin.
 */
function kaku_resolve_default_language(): string {
    if ( function_exists( 'pll_default_language' ) ) {
        return (string) pll_default_language();
    }
    if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
        return (string) apply_filters( 'wpml_default_language', null );
    }
    return '';
}

/**
 * Resuelve el attachment hermano existente para `$lang_code` (creado
 * manualmente por el usuario o por una optimización anterior), o 0 si no
 * existe. No crea nada — solo consulta la API del plugin.
 */
function kaku_resolve_existing_sibling( int $attachment_id, string $lang_code, string $plugin ): int {
    if ( $plugin === 'polylang' && function_exists( 'pll_get_post' ) ) {
        $sib = (int) pll_get_post( $attachment_id, $lang_code );
        return ( $sib > 0 && $sib !== $attachment_id ) ? $sib : 0;
    }
    if ( $plugin === 'wpml' ) {
        $sib = (int) apply_filters( 'wpml_object_id', $attachment_id, 'attachment', false, $lang_code );
        return ( $sib > 0 && $sib !== $attachment_id ) ? $sib : 0;
    }
    return 0;
}

/**
 * Clona la fila wp_posts + el meta `_wp_attachment_metadata` del attachment
 * original. NO duplica el archivo en disco — el nuevo attachment apunta al
 * mismo `_wp_attached_file` que el original. NO se asigna idioma todavía
 * (eso se hace en FASE B).
 *
 * Devuelve el ID del nuevo attachment, o 0 si no se pudo crear.
 */
function kaku_clone_attachment_post( int $original_id, string $lang_code ): int {
    $original = get_post( $original_id );
    if ( ! $original || $original->post_type !== 'attachment' ) return 0;

    $file_relative = get_post_meta( $original_id, '_wp_attached_file', true );
    if ( ! is_string( $file_relative ) || $file_relative === '' ) return 0;

    // wp_slash: los campos salen de la base de datos ya sin barras y
    // wp_insert_attachment desliza el array antes de escribir, así que el
    // clon perdería un nivel respecto al original.
    $new_id = wp_insert_attachment(
        wp_slash( [
            'post_mime_type' => $original->post_mime_type,
            'post_title'     => $original->post_title,
            'post_content'   => $original->post_content,
            'post_excerpt'   => $original->post_excerpt,
            'post_status'    => 'inherit',
            'post_name'      => $original->post_name . '-' . $lang_code,
        ] ),
        $file_relative,
        0,
        true
    );

    if ( is_wp_error( $new_id ) || ! $new_id || $new_id === $original_id ) return 0;

    $meta = wp_get_attachment_metadata( $original_id );
    if ( is_array( $meta ) ) {
        wp_update_attachment_metadata( $new_id, $meta );
    }

    return (int) $new_id;
}

/**
 * Grupo de traducciones resultante de añadir `$target_map` al que ya existe:
 * `pll_save_post_translations` deja el grupo exactamente como el array que
 * recibe, así que un miembro que no viaje en él se desvincula. Lo que trae el
 * map manda, y un attachment solo puede ocupar un idioma.
 *
 * @param  array<mixed, mixed> $existing    lang_code => attachment_id
 * @param  array<string, int>  $target_map  lang_code => attachment_id
 * @return array<string, int>
 */
function kaku_merge_translation_group( array $existing, array $target_map ): array {
    $target = array_map( 'intval', $target_map );

    $group = [];
    foreach ( $existing as $lang_code => $att_id ) {
        $att_id = (int) $att_id;
        if ( ! is_string( $lang_code ) || $att_id <= 0 || isset( $target[ $lang_code ] ) ) {
            continue;
        }
        if ( in_array( $att_id, $target, true ) ) {
            continue;
        }
        $group[ $lang_code ] = $att_id;
    }

    return $group + $target;
}

/**
 * FASE B para Polylang. Asigna language a cada attachment del grupo
 * (non-default primero, default al final para que sobrescriba si Polylang
 * lo reasignó al linkar) y guarda el grupo de traducciones en UNA sola
 * llamada para evitar caché stale entre múltiples saves.
 *
 * @param array<string, int> $target_map  lang_code => attachment_id
 */
function kaku_polylang_link_translations( int $original_id, array $target_map, string $default_lang ): void {
    // El grupo actual se lee antes de tocar ningún idioma: los hermanos que el
    // map no trae (idiomas sin alt en esta llamada) tienen que seguir en él.
    $existing = function_exists( 'pll_get_post_translations' ) ? (array) pll_get_post_translations( $original_id ) : [];

    $non_default_first = [];
    $default_assign    = null;
    foreach ( $target_map as $lang_code => $att_id ) {
        if ( $default_lang && $lang_code === $default_lang ) {
            $default_assign = [ $att_id, $lang_code ];
        } else {
            $non_default_first[ $lang_code ] = $att_id;
        }
    }
    foreach ( $non_default_first as $lang_code => $att_id ) {
        pll_set_post_language( $att_id, $lang_code );
    }
    if ( $default_assign ) {
        pll_set_post_language( $default_assign[0], $default_assign[1] );
    }

    pll_save_post_translations( kaku_merge_translation_group( $existing, $target_map ) );
}

/**
 * FASE B para WPML. Asigna el language a cada attachment usando el trid del
 * original (o crea uno nuevo si el original no tenía).
 *
 * @param array<string, int> $target_map  lang_code => attachment_id
 */
function kaku_wpml_link_translations( int $original_id, array $target_map, string $default_lang ): void {
    $trid = apply_filters( 'wpml_element_trid', null, $original_id, 'post_attachment' );

    // Sin trid, el original todavía no está en ningún grupo: se registra él
    // primero, WPML le crea uno y los hermanos se unen a ese mismo. Pasarles el
    // trid vacío le haría crear uno distinto para cada uno.
    if ( ! $trid ) {
        $original_lang = array_search( $original_id, array_map( 'intval', $target_map ), true );
        $original_lang = is_string( $original_lang ) ? $original_lang : $default_lang;

        if ( $original_lang !== '' ) {
            do_action( 'wpml_set_element_language_details', [
                'element_id'           => $original_id,
                'element_type'         => 'post_attachment',
                'trid'                 => null,
                'language_code'        => $original_lang,
                'source_language_code' => null,
            ] );
            $trid = apply_filters( 'wpml_element_trid', null, $original_id, 'post_attachment' );
        }
    }

    foreach ( $target_map as $lang_code => $att_id ) {
        $source = ( $default_lang && $lang_code !== $default_lang ) ? $default_lang : null;
        do_action( 'wpml_set_element_language_details', [
            'element_id'           => $att_id,
            'element_type'         => 'post_attachment',
            'trid'                 => $trid,
            'language_code'        => $lang_code,
            'source_language_code' => $source,
        ] );
    }
}

/**
 * Escribe el alt sanitizado en el attachment indicado. Cadena vacía borra el
 * meta — útil para revert.
 */
function kaku_write_attachment_alt( int $attachment_id, string $alt ): string {
    $clean = sanitize_text_field( $alt );

    if ( $clean === '' ) {
        delete_post_meta( $attachment_id, '_wp_attachment_image_alt' );
    } else {
        update_post_meta( $attachment_id, '_wp_attachment_image_alt', $clean );
    }

    return $clean;
}
