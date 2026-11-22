<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * POST /kaku/v1/images/{id}/compress
 *
 * Comprime en sitio el archivo que sirve un attachment. La operación combina
 * dos pasos, cada uno evaluado de forma independiente:
 *
 *   1) Width > max_width  → resize a max_width manteniendo aspect ratio.
 *   2) Size > max_bytes   → recodificar con quality menor (sin cambiar dims
 *      si el punto 1 no aplica). Reduce el peso de imágenes ya estrechas
 *      pero pesadas (p. ej. JPG con quality 100).
 *
 * Después regenera las subsizes desde el archivo nuevo, en su mismo formato.
 *
 * El formato se conserva —también frente a los filtros de otros plugins que
 * convierten las imágenes al subirlas— porque el contenido ya publicado enlaza
 * las imágenes por URL: un bloque de imagen guarda la de la subsize que se
 * insertó, y WordPress solo le añade el srcset si ese archivo sigue figurando
 * en los metadatos. Con el mismo formato, una subsize cuyas dimensiones no
 * cambian conserva su nombre, y lo publicado sigue apuntando a un archivo que
 * existe, comprimido. Solo cambian de formato las imágenes que los
 * navegadores no pintan (HEIC/HEIF), que WordPress convierte a JPEG.
 *
 * Si ni width ni bytes exceden los umbrales, o si recodificar no reduce el
 * peso, devolvemos skipped=true sin tocar nada.
 *
 * Body:
 *   max_width  (int)  Ancho máximo en píxeles (default 2000, bound [600, 4000])
 *   max_bytes  (int)  Peso máximo en bytes que dispara recompresión sin resize.
 *                     (default 500_000, opcional — sin él, solo se evalúa width)
 *   quality    (int)  Calidad para JPEG/WebP (default 85, bound [50, 95])
 *
 * Devuelve:
 *   {skipped: bool, width, height, size_bytes, original_size_bytes}
 *
 * Errores con códigos:
 *   - not_found          (404) el attachment no existe o no es una imagen
 *   - no_image_library   GD/Imagick no disponibles
 *   - unsupported_format SVG/GIF, o un formato que el editor no sabe volver a escribir
 *   - animated_image     WebP o PNG animados: comprimirlos perdería la animación
 *   - file_not_found     el archivo no existe en disco
 *   - editor_failed      el editor no puede abrir, girar o medir el archivo
 */

/** Chunks que se recorren buscando el `acTL` de un PNG antes de rendirse. */
define( 'KAKU_PNG_MAX_CHUNKS', 64 );

add_action( 'rest_api_init', function () {
    register_rest_route( 'kaku/v1', '/images/(?P<id>\d+)/compress', [
        'methods'             => 'POST',
        'callback'            => 'kaku_handle_compress_image',
        'permission_callback' => 'kaku_rest_permission',
        'args'                => [
            'id' => [ 'validate_callback' => fn( $v ) => is_numeric( $v ) ],
        ],
    ] );
} );

function kaku_handle_compress_image( WP_REST_Request $request ) {
    $attachment_id = (int) $request->get_param( 'id' );
    $post          = get_post( $attachment_id );

    // El listado de Kaku solo trae imágenes: un adjunto que ya no lo es (otro
    // plugin le sustituyó el archivo, por ejemplo) responde como uno que no existe.
    if ( ! $post || $post->post_type !== 'attachment' || ! wp_attachment_is_image( $attachment_id ) ) {
        return new WP_Error( 'not_found', 'Attachment not found', [ 'status' => 404 ] );
    }

    $max_width = (int) $request->get_param( 'max_width' );
    if ( $max_width < 600 || $max_width > 4000 ) {
        $max_width = 2000;
    }

    $quality = (int) $request->get_param( 'quality' );
    if ( $quality < 50 || $quality > 95 ) {
        $quality = 85;
    }

    $max_bytes_raw = $request->get_param( 'max_bytes' );
    $max_bytes     = is_numeric( $max_bytes_raw ) ? (int) $max_bytes_raw : 0;

    $mime = get_post_mime_type( $attachment_id );
    if ( in_array( $mime, [ 'image/svg+xml', 'image/gif' ], true ) ) {
        return new WP_Error( 'unsupported_format', 'Unsupported format for compression', [ 'status' => 422 ] );
    }

    if ( ! extension_loaded( 'gd' ) && ! class_exists( 'Imagick' ) ) {
        return new WP_Error( 'no_image_library', 'No image library available (GD/Imagick)', [ 'status' => 422 ] );
    }

    // El filtro acompaña a toda la operación —también a la elección del editor,
    // que ya consulta el formato de salida— y solo a ella: Kaku no altera el
    // editor de imágenes fuera de una compresión que ha pedido el usuario.
    add_filter( 'image_editor_output_format', 'kaku_keep_web_image_format', PHP_INT_MAX );
    try {
        return kaku_compress_attachment( $attachment_id, $max_width, $max_bytes, $quality );
    } finally {
        remove_filter( 'image_editor_output_format', 'kaku_keep_web_image_format', PHP_INT_MAX );
    }
}

/**
 * Comprime el archivo del attachment y deja sus metadatos, sus miniaturas y los
 * attachments hermanos de otros idiomas apuntando al resultado.
 *
 * @return WP_REST_Response|WP_Error
 */
function kaku_compress_attachment( int $attachment_id, int $max_width, int $max_bytes, int $quality ) {
    $attached = get_attached_file( $attachment_id );
    if ( ! $attached ) {
        return new WP_Error( 'file_not_found', 'Attached file not registered', [ 'status' => 422 ] );
    }

    $old_meta    = wp_get_attachment_metadata( $attachment_id, true );
    $served_mime = (string) ( wp_check_filetype( $attached )['type'] ?: get_post_mime_type( $attachment_id ) );

    // ── Resolver origen y destino ────────────────────────────────────────
    // Una imagen grande o girada por EXIF se sirve desde una copia que WordPress
    // generó al subirla (`nombre-scaled.jpg`, `nombre-rotated.jpg`) y conserva el
    // original en `metadata['original_image']`. Ese original es la mejor fuente:
    // se comprime él, se escribe con su nombre y la copia deja de hacer falta,
    // así que queda un solo archivo activo por imagen. Las miniaturas se nombran
    // por ese mismo original, de modo que conservan sus nombres.
    $raw_path    = kaku_compress_raw_path( $attachment_id, $attached, $old_meta );
    $target_path = $raw_path !== '' ? kaku_compress_raw_target( $raw_path, $attached ) : $attached;

    $opened = kaku_open_compress_source( $raw_path !== '' ? [ $raw_path, $attached ] : [ $attached ] );
    if ( is_wp_error( $opened ) ) {
        return $opened;
    }
    list( $source_path, $editor ) = $opened;

    // El editor no conserva el EXIF al guardar: sin aplicar antes la orientación
    // a los píxeles, una foto de móvil en vertical quedaría girada para siempre.
    $rotated = $editor->maybe_exif_rotate();
    if ( is_wp_error( $rotated ) ) {
        return new WP_Error( 'editor_failed', $rotated->get_error_message(), [ 'status' => 422 ] );
    }

    $size = $editor->get_size();
    if ( ! isset( $size['width'], $size['height'] ) ) {
        return new WP_Error( 'editor_failed', 'Could not read image dimensions', [ 'status' => 422 ] );
    }

    // Peso del origen antes de tocarlo: la UI lo usa como "tamaño original" para
    // calcular el % de ahorro.
    $original_bytes  = (int) filesize( $source_path );
    $original_width  = (int) $size['width'];
    $original_height = (int) $size['height'];

    $width_over_threshold = $original_width > $max_width;
    $bytes_over_threshold = $max_bytes > 0 && $original_bytes > $max_bytes;

    if ( ! $width_over_threshold && ! $bytes_over_threshold ) {
        return kaku_compress_skipped( $original_width, $original_height, $original_bytes );
    }

    $editor->set_quality( $quality );

    if ( $width_over_threshold ) {
        $ratio      = (float) $size['height'] / (float) $size['width'];
        $new_height = (int) round( $max_width * $ratio );

        $resized = $editor->resize( $max_width, $new_height, false );
        if ( is_wp_error( $resized ) ) {
            return new WP_Error( 'resize_failed', $resized->get_error_message(), [ 'status' => 500 ] );
        }
    }

    // ── Escritura en dos tiempos: temporal + swap ─────────────────────────
    // `WP_Image_Editor::save()` escribe directamente sobre el destino (imagejpeg
    // y compañía lo truncan al abrirlo). Guardar sobre el propio original
    // significa que un fallo a media escritura —disco o cuota llenos, permisos,
    // memoria agotada— deja el archivo del cliente truncado, y esta operación no
    // guarda copia a la que volver. Escribiendo en un temporal del mismo
    // directorio y cambiándolo solo al confirmar el guardado, un fallo deja el
    // original exactamente como estaba; lo único que puede quedar suelto es el
    // temporal, que se borra en todas las salidas de error.
    $dir         = trailingslashit( dirname( $target_path ) );
    $tmp_path    = $dir . 'kaku-tmp-' . wp_generate_password( 8, false ) . '-' . wp_basename( $target_path );
    $output_mime = kaku_is_web_image_format( $served_mime ) ? $served_mime : null;

    $saved = kaku_save_with_quality( $editor, $tmp_path, $output_mime, $quality );
    if ( is_wp_error( $saved ) ) {
        kaku_compress_discard( $tmp_path );
        return new WP_Error( 'save_failed', $saved->get_error_message(), [ 'status' => 500 ] );
    }

    $written      = ! empty( $saved['path'] ) ? $saved['path'] : $tmp_path;
    $written_mime = ! empty( $saved['mime-type'] ) ? (string) $saved['mime-type'] : (string) wp_check_filetype( $written )['type'];

    // Un formato web que el editor no sabe volver a escribir caería en el de por
    // defecto: otro nombre de archivo, y todo lo publicado apuntando al anterior.
    if ( $output_mime !== null && $written_mime !== $output_mime ) {
        kaku_compress_discard( $written );
        return new WP_Error( 'unsupported_format', 'The image cannot be saved in its own format', [ 'status' => 422 ] );
    }

    // Recodificar una imagen ya comprimida puede dar un archivo mayor, y
    // sustituirla no tiene vuelta atrás. Cuando además no se reducen las
    // dimensiones, no hay nada que ganar.
    clearstatcache( true, $written );
    if ( ! $width_over_threshold && (int) filesize( $written ) >= $original_bytes ) {
        kaku_compress_discard( $written );
        return kaku_compress_skipped( $original_width, $original_height, $original_bytes );
    }

    $format_changed = $written_mime !== $served_mime;
    if ( $format_changed ) {
        $target_path = $dir . wp_unique_filename( $dir, kaku_image_file_stem( $target_path ) . '.' . pathinfo( $written, PATHINFO_EXTENSION ) );
    } elseif ( ! in_array( wp_normalize_path( $target_path ), [ wp_normalize_path( $attached ), wp_normalize_path( $raw_path ) ], true ) && file_exists( $target_path ) ) {
        // El destino no es ningún archivo de esta imagen: no se pisa el de otra.
        $target_path = $dir . wp_unique_filename( $dir, wp_basename( $target_path ) );
    }

    if ( ! kaku_replace_file( $written, $target_path ) ) {
        kaku_compress_discard( $written );
        return new WP_Error( 'save_failed', 'Could not replace the original file', [ 'status' => 500 ] );
    }

    // ── Ficheros de antes y hermanos de otros idiomas ─────────────────────
    // Se leen antes de reescribir nada: las traducciones de la imagen
    // (Polylang, WPML Media) comparten `_wp_attached_file` y metadatos con ella.
    //
    // Normalizar AMBOS paths: en Windows `wp_upload_dir()['basedir']` puede
    // devolver el path con backslashes, y sin normalizar el str_replace que
    // calcula la ruta relativa fallaría y guardaría una absoluta en
    // `_wp_attached_file`, rompiendo todo el flujo de WP que asume rutas
    // relativas al uploads/.
    $uploads_basedir = trailingslashit( wp_normalize_path( wp_upload_dir()['basedir'] ) );
    $old_relative    = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
    $siblings        = kaku_attachment_file_siblings( $attachment_id, $old_relative );
    $old_files       = kaku_attachment_image_files( $attached, $old_meta );

    // Las copias que guarda el editor de imágenes de WordPress siguen siendo
    // de la imagen ("Restaurar imagen original").
    $kept_files = kaku_attachment_backup_files( $attachment_id, $attached );

    // El original sin escalar solo se consume cuando ha sido el origen; si no,
    // sigue siendo el original de la imagen y se conserva como tal.
    $old_original = is_array( $old_meta ) && ! empty( $old_meta['original_image'] ) && is_string( $old_meta['original_image'] )
        ? trailingslashit( dirname( $attached ) ) . wp_basename( $old_meta['original_image'] )
        : '';
    $keeps_original = $old_original !== ''
        && file_exists( $old_original )
        && ! in_array( wp_normalize_path( $old_original ), [ wp_normalize_path( $source_path ), wp_normalize_path( $target_path ) ], true );
    if ( $keeps_original ) {
        $kept_files[] = $old_original;
    }

    update_post_meta( $attachment_id, '_wp_attached_file', kaku_image_upload_relative_path( $target_path, $uploads_basedir ) );

    // ── Regenerar subsizes desde el archivo nuevo ─────────────────────────
    // Reescribe `_wp_attachment_metadata` y refresca el srcset. Las miniaturas se
    // escriben encima de las anteriores con el mismo nombre; las que ya no
    // existen se borran después, cuando los metadatos nuevos están guardados:
    // si la regeneración se corta a medias, los metadatos solo anuncian archivos
    // que existen y los de antes siguen en su sitio.
    //
    // `wp_create_image_subsizes` vive en las includes de administración, que
    // una petición REST no carga.
    require_once ABSPATH . 'wp-admin/includes/image.php';

    $regenerated = wp_create_image_subsizes( $target_path, $attachment_id );
    if ( ! is_array( $regenerated ) || empty( $regenerated['file'] ) ) {
        return new WP_Error( 'save_failed', 'Could not regenerate the image sizes', [ 'status' => 500 ] );
    }

    $new_meta = wp_get_attachment_metadata( $attachment_id, true );
    if ( ! is_array( $new_meta ) ) {
        $new_meta = $regenerated;
    }

    if ( $keeps_original && empty( $new_meta['original_image'] ) ) {
        $new_meta['original_image'] = wp_basename( $old_original );
        wp_update_attachment_metadata( $attachment_id, $new_meta );
    }

    if ( $format_changed ) {
        kaku_set_attachment_mime( $attachment_id, $written_mime );
    }

    // Los hermanos pasan a servir el archivo nuevo. Si no, con el guardián de
    // borrado de Polylang los archivos de antes no se borrarían nunca (siguen
    // registrados en los hermanos) y estos seguirían sirviendo la versión sin
    // comprimir; sin él, apuntarían a archivos borrados.
    $new_relative = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
    foreach ( $siblings as $sibling_id ) {
        update_post_meta( $sibling_id, '_wp_attached_file', $new_relative );
        wp_update_attachment_metadata( $sibling_id, $new_meta );
        if ( $format_changed ) {
            kaku_set_attachment_mime( $sibling_id, $written_mime );
        }
    }

    $final_path = (string) get_attached_file( $attachment_id );

    kaku_delete_replaced_files(
        $old_files,
        array_merge( kaku_attachment_image_files( $final_path, $new_meta ), $kept_files ),
        $uploads_basedir
    );

    clearstatcache();
    $final_bytes = $final_path !== '' && file_exists( $final_path ) ? (int) filesize( $final_path ) : null;

    // Las URLs viajan de vuelta porque la compresión puede invalidarlas: el
    // archivo activo cambia de nombre al consumir el original sin escalar, y las
    // miniaturas de las dimensiones que ya no caben se borran. Sin devolverlas,
    // el catálogo se queda apuntando a ficheros que ya no existen hasta el
    // siguiente análisis completo.
    $final_url = wp_get_attachment_url( $attachment_id );

    return rest_ensure_response( [
        'skipped'             => false,
        'width'               => isset( $new_meta['width'] ) ? (int) $new_meta['width'] : (int) $saved['width'],
        'height'              => isset( $new_meta['height'] ) ? (int) $new_meta['height'] : (int) $saved['height'],
        'size_bytes'          => $final_bytes,
        'original_size_bytes' => $original_bytes,
        'url'                 => $final_url ?: null,
        'preview_url'         => wp_get_attachment_image_url( $attachment_id, KAKU_IMAGE_PREVIEW_SIZE ) ?: ( $final_url ?: null ),
    ] );
}

/** Respuesta de una compresión que no ha tocado nada. */
function kaku_compress_skipped( int $width, int $height, int $bytes ): WP_REST_Response {
    return rest_ensure_response( [
        'skipped'             => true,
        'width'               => $width,
        'height'              => $height,
        'size_bytes'          => $bytes ?: null,
        'original_size_bytes' => $bytes ?: null,
    ] );
}

/**
 * Original sin escalar del que sale el archivo que se sirve, o '' si ese archivo
 * no es una copia derivada de él. Solo lo es la copia que WordPress genera al
 * subir (`{original}-scaled.*`, `{original}-rotated.*`) mientras nadie haya
 * editado la imagen: tras un recorte o un giro con el editor de WordPress, que
 * guarda sus versiones en `_wp_attachment_backup_sizes`, el archivo que se sirve
 * ya no sale del original, y volver a él desharía la edición.
 *
 * @param mixed $meta
 */
function kaku_compress_raw_path( int $attachment_id, string $attached, $meta ): string {
    if ( ! is_array( $meta ) || empty( $meta['original_image'] ) || ! is_string( $meta['original_image'] ) ) {
        return '';
    }

    if ( ! empty( get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true ) ) ) {
        return '';
    }

    $raw_name      = wp_basename( $meta['original_image'] );
    $raw_stem      = kaku_image_file_stem( $raw_name );
    $attached_stem = kaku_image_file_stem( $attached );

    if ( $attached_stem !== $raw_stem . '-scaled' && $attached_stem !== $raw_stem . '-rotated' ) {
        return '';
    }

    $raw_path = trailingslashit( dirname( $attached ) ) . $raw_name;

    return file_exists( $raw_path ) ? $raw_path : '';
}

/**
 * Dónde se escribe el resultado cuando el archivo que se sirve es una copia del
 * original sin escalar: en el sitio del original si comparte formato con la
 * copia (conservando las mayúsculas de su extensión), y si no, con su nombre y
 * la extensión de la copia, que es el formato que se conserva.
 */
function kaku_compress_raw_target( string $raw_path, string $attached ): string {
    $raw_ext      = pathinfo( $raw_path, PATHINFO_EXTENSION );
    $attached_ext = pathinfo( $attached, PATHINFO_EXTENSION );

    if ( strtolower( $raw_ext ) === strtolower( $attached_ext ) ) {
        return $raw_path;
    }

    return trailingslashit( dirname( $raw_path ) ) . kaku_image_file_stem( $raw_path ) . '.' . $attached_ext;
}

/**
 * Abre el primer origen posible de la lista. Si cualquiera de ellos es una
 * imagen animada no se abre ninguno: la copia escalada de una animación ya es
 * una imagen fija, y comprimirla consumiría el original animado.
 *
 * @param  string[] $candidates
 * @return array{0: string, 1: WP_Image_Editor}|WP_Error
 */
function kaku_open_compress_source( array $candidates ) {
    // Un WebP o PNG animado pasa el filtro de mime —son el reemplazo moderno del
    // GIF, que sí está vetado— pero ningún editor de WordPress conserva la
    // animación: GD no tiene API de frames e Imagick selecciona el primero
    // explícitamente. Comprimirlo dejaría el archivo convertido en una imagen
    // fija, sin copia a la que volver. Se comprueba sobre los bytes del archivo,
    // no sobre el mime registrado, que puede no corresponder con el contenido real.
    foreach ( $candidates as $candidate ) {
        if ( file_exists( $candidate ) && kaku_is_animated_image( $candidate ) ) {
            return new WP_Error( 'animated_image', 'Animated images are not compressed: only the first frame would survive', [ 'status' => 422 ] );
        }
    }

    $failure = null;
    foreach ( $candidates as $candidate ) {
        if ( ! file_exists( $candidate ) ) {
            continue;
        }

        // El original sin escalar puede estar en un formato que este servidor no
        // abre (un HEIC sin soporte en Imagick): entonces se comprime la copia.
        $editor = wp_get_image_editor( $candidate );
        if ( ! is_wp_error( $editor ) ) {
            return [ $candidate, $editor ];
        }

        $failure = $failure ?: $editor;
    }

    if ( $failure ) {
        return new WP_Error( 'editor_failed', $failure->get_error_message(), [ 'status' => 422 ] );
    }

    return new WP_Error( 'file_not_found', 'Source file not found on disk', [ 'status' => 422 ] );
}

/**
 * Guarda el editor con la calidad pedida. Cuando el formato de salida no es el
 * del archivo abierto, el editor recalcula la calidad con la de por defecto del
 * formato nuevo y descarta la que se le fijó; los filtros la mantienen mientras
 * dura el guardado.
 *
 * @param  WP_Image_Editor $editor
 * @param  string|null     $mime
 * @return array|WP_Error
 */
function kaku_save_with_quality( $editor, string $path, $mime, int $quality ) {
    $requested = static function () use ( $quality ) {
        return $quality;
    };

    add_filter( 'wp_editor_set_quality', $requested, PHP_INT_MAX );
    add_filter( 'jpeg_quality', $requested, PHP_INT_MAX );
    try {
        return $editor->save( $path, $mime );
    } finally {
        remove_filter( 'wp_editor_set_quality', $requested, PHP_INT_MAX );
        remove_filter( 'jpeg_quality', $requested, PHP_INT_MAX );
    }
}

/** Formatos que los navegadores pintan, y que una compresión no cambia por otro. */
function kaku_is_web_image_format( string $mime ): bool {
    return in_array( $mime, [ 'image/jpeg', 'image/png', 'image/webp', 'image/avif', 'image/gif' ], true );
}

/**
 * Callback de `image_editor_output_format` durante una compresión: cada formato
 * web se guarda en el suyo, aunque un filtro de otro plugin lo convierta al
 * subir las imágenes. Convertir una imagen ya publicada cambiaría el nombre de
 * todos sus archivos (ver la cabecera de este fichero). Los formatos que los
 * navegadores no pintan conservan la conversión que les asigne WordPress.
 *
 * @param  mixed $formats
 * @return mixed
 */
function kaku_keep_web_image_format( $formats ) {
    if ( ! is_array( $formats ) ) {
        return $formats;
    }

    foreach ( array_keys( $formats ) as $source_mime ) {
        if ( kaku_is_web_image_format( (string) $source_mime ) ) {
            unset( $formats[ $source_mime ] );
        }
    }

    return $formats;
}

/** ¿El archivo es un WebP o un PNG con animación? */
function kaku_is_animated_image( string $path ): bool {
    return kaku_is_animated_webp( $path ) || kaku_is_animated_png( $path );
}

/**
 * ¿El archivo es un WebP con animación? El helper de core `wp_get_webp_info()`
 * no sirve para decidirlo: informa del chunk extendido `VP8X` como
 * `animated-alpha`, que cubre tanto la animación como el simple canal alfa, así
 * que rechazaría también los WebP estáticos con transparencia —la mitad de los
 * logos de cualquier sitio—. La animación es un bit concreto de la cabecera.
 *
 * Contenedor RIFF: 'RIFF' (4) + tamaño (4) + 'WEBP' (4) + fourCC del chunk (4) +
 * tamaño del chunk (4) + byte de flags, donde 0x02 marca animación.
 * https://developers.google.com/speed/webp/docs/riff_container
 */
function kaku_is_animated_webp( string $path ): bool {
    $header = @file_get_contents( $path, false, null, 0, 21 );

    if ( ! is_string( $header ) || strlen( $header ) < 21 ) {
        return false;
    }

    if ( substr( $header, 0, 4 ) !== 'RIFF' || substr( $header, 8, 4 ) !== 'WEBP' ) {
        return false;
    }

    // Solo el formato extendido puede declarar animación.
    if ( substr( $header, 12, 4 ) !== 'VP8X' ) {
        return false;
    }

    return (bool) ( ord( $header[20] ) & 0x02 );
}

/**
 * ¿El archivo es un PNG animado (APNG)? Un APNG es un PNG válido —los editores
 * lo abren como uno cualquiera y se quedan con el primer fotograma— que declara
 * la animación con un chunk `acTL` antes del primer `IDAT`. Se recorren solo las
 * cabeceras de los chunks: longitud (4) + tipo (4), y el salto a la siguiente
 * es longitud + 12 (cabecera y CRC).
 * https://wiki.mozilla.org/APNG_Specification
 */
function kaku_is_animated_png( string $path ): bool {
    if ( @file_get_contents( $path, false, null, 0, 8 ) !== "\x89PNG\r\n\x1a\n" ) {
        return false;
    }

    $offset = 8;
    for ( $i = 0; $i < KAKU_PNG_MAX_CHUNKS; $i++ ) {
        $header = @file_get_contents( $path, false, null, $offset, 8 );
        if ( ! is_string( $header ) || strlen( $header ) < 8 ) {
            return false;
        }

        $type = substr( $header, 4, 4 );
        if ( $type === 'acTL' ) {
            return true;
        }
        if ( $type === 'IDAT' || $type === 'IEND' ) {
            return false;
        }

        $length  = unpack( 'N', substr( $header, 0, 4 ) );
        $offset += 12 + (int) $length[1];
    }

    return false;
}

/**
 * Sustituye `$target` por `$source` sin dejar nunca la imagen sin original: el
 * original se aparta con otro nombre, la copia nueva ocupa su sitio y solo entonces
 * se borra el apartado; si la copia no entra, el original vuelve a su nombre. Mover
 * sobre el destino directamente lo borraría antes de saber si la copia entra.
 */
function kaku_replace_file( string $source, string $target ): bool {
    $fs = kaku_direct_filesystem();

    if ( ! $fs->exists( $target ) ) {
        return $fs->move( $source, $target );
    }

    $aside = $target . '.kaku-' . wp_generate_password( 8, false );

    if ( ! $fs->move( $target, $aside ) ) {
        return false;
    }

    if ( $fs->move( $source, $target ) ) {
        $fs->delete( $aside );

        return true;
    }

    $fs->move( $aside, $target );

    return false;
}

/** Borra un archivo de trabajo de la compresión, si llegó a escribirse. */
function kaku_compress_discard( string $path ): void {
    if ( file_exists( $path ) ) {
        wp_delete_file( $path );
    }
}

/** Nombre del archivo sin su extensión. */
function kaku_image_file_stem( string $path ): string {
    $ext = pathinfo( $path, PATHINFO_EXTENSION );

    return $ext === '' ? wp_basename( $path ) : wp_basename( $path, '.' . $ext );
}

/** Ruta relativa al directorio de subidas, como la guarda `_wp_attached_file`. */
function kaku_image_upload_relative_path( string $path, string $uploads_basedir ): string {
    return ltrim( str_replace( $uploads_basedir, '', wp_normalize_path( $path ) ), '/' );
}

/**
 * Archivos que los metadatos atribuyen a la imagen: el activo, sus tamaños
 * intermedios y el original sin escalar, en el directorio del activo.
 *
 * @param  mixed $meta
 * @return string[]
 */
function kaku_attachment_image_files( string $main_path, $meta ): array {
    $dir   = trailingslashit( dirname( $main_path ) );
    $files = [ $main_path ];

    if ( ! is_array( $meta ) ) {
        return $files;
    }

    if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
        foreach ( $meta['sizes'] as $size_data ) {
            if ( is_array( $size_data ) && ! empty( $size_data['file'] ) && is_string( $size_data['file'] ) ) {
                $files[] = $dir . wp_basename( $size_data['file'] );
            }
        }
    }

    if ( ! empty( $meta['original_image'] ) && is_string( $meta['original_image'] ) ) {
        $files[] = $dir . wp_basename( $meta['original_image'] );
    }

    return $files;
}

/**
 * Archivos de las versiones que guarda el editor de imágenes de WordPress al
 * editar una imagen (`_wp_attachment_backup_sizes`), en el directorio del activo.
 *
 * @return string[]
 */
function kaku_attachment_backup_files( int $attachment_id, string $main_path ): array {
    $backup = get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true );
    if ( ! is_array( $backup ) ) {
        return [];
    }

    $dir   = trailingslashit( dirname( $main_path ) );
    $files = [];
    foreach ( $backup as $size_data ) {
        if ( is_array( $size_data ) && ! empty( $size_data['file'] ) && is_string( $size_data['file'] ) ) {
            $files[] = $dir . wp_basename( $size_data['file'] );
        }
    }

    return $files;
}

/**
 * Borra los archivos de antes que ya no forman parte de la imagen. Va por
 * `wp_delete_file_from_directory`, que se niega a borrar fuera del directorio
 * de subidas: las rutas salen de los metadatos, que cualquier plugin escribe.
 *
 * @param string[] $old_files
 * @param string[] $kept_files
 */
function kaku_delete_replaced_files( array $old_files, array $kept_files, string $uploads_basedir ): void {
    // La comparación ignora mayúsculas: en los sistemas de archivos que tampoco
    // las distinguen (Windows, macOS) `foto.JPG` y `foto.jpg` son el mismo
    // archivo, y borrar el de antes se llevaría el nuevo.
    $kept = [];
    foreach ( $kept_files as $file ) {
        $kept[ strtolower( wp_normalize_path( $file ) ) ] = true;
    }

    foreach ( array_unique( $old_files ) as $file ) {
        if ( isset( $kept[ strtolower( wp_normalize_path( $file ) ) ] ) ) {
            continue;
        }
        if ( file_exists( $file ) ) {
            wp_delete_file_from_directory( $file, $uploads_basedir );
        }
    }
}

/**
 * Attachments que comparten el archivo con el indicado: sus traducciones de
 * Polylang o WPML Media, que se crean apuntando al mismo `_wp_attached_file`.
 *
 * @return int[]
 */
function kaku_attachment_file_siblings( int $attachment_id, string $relative_file ): array {
    global $wpdb;

    if ( $relative_file === '' ) {
        return [];
    }

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- busca por el valor de la meta en todos los idiomas: WP_Query se acotaría al idioma de la petición con Polylang o WPML.
    $ids = $wpdb->get_col( $wpdb->prepare(
        "SELECT post_id FROM {$wpdb->postmeta}
         WHERE meta_key = '_wp_attached_file'
           AND meta_value = %s
           AND post_id <> %d",
        $relative_file,
        $attachment_id
    ) );

    return array_values( array_unique( array_map( 'intval', (array) $ids ) ) );
}

/**
 * Cambia el tipo MIME del attachment. Va directo a la columna: wp_update_post
 * volvería a guardar título, leyenda y descripción, y en una petición sin
 * usuario de WordPress pasarían por el saneado de kses.
 */
function kaku_set_attachment_mime( int $attachment_id, string $mime ): void {
    global $wpdb;

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- ver el docblock; la caché del post se limpia justo después.
    $wpdb->update( $wpdb->posts, [ 'post_mime_type' => $mime ], [ 'ID' => $attachment_id ] );
    clean_post_cache( $attachment_id );
}
