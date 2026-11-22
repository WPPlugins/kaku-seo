<?php
/**
 * Plugin Name:       Kaku SEO
 * Plugin URI:        https://kaku-app.site
 * Description:       Connects your WordPress site to Kaku, an AI SEO service that publishes new articles and keeps your posts, meta tags, links and images in shape.
 * Version:           2.52.0
 * Requires at least: 6.6
 * Requires PHP:      7.4
 * Author:            Axis Software
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       kaku-seo
 */

// El plugin se publica en el directorio de wordpress.org y es el mismo código en
// todas las vías de instalación. Las actualizaciones llegan por ese directorio,
// también a las copias instaladas con el ZIP que se descarga desde Kaku: lo único
// que ese ZIP añade es `kaku-connect.php`, con los datos para conectarse solo.

// Los dos mínimos de la cabecera los hace cumplir WordPress al activar el plugin,
// y ninguno es arbitrario. WordPress 6.6 es la primera versión cuyo bloque de
// lista lleva la clase `wp-block-list`: el conversor de artículos la emite
// siempre, y en un editor anterior esos bloques se marcan como inválidos. PHP 7.4
// es el suelo del propio WordPress y el de la sintaxis del plugin (funciones
// flecha); el CI lo sostiene pasando el lint de PHP 7.4 a cada fichero.

// Si este archivo es llamado directamente, abortar.
if ( ! defined( 'WPINC' ) ) {
	die;
}

// Ruta absoluta al archivo principal del plugin — usada para activar/desactivar
define( 'KAKU_PLUGIN_FILE', __FILE__ );
define( 'KAKU_PLUGIN_VERSION', '2.52.0' );

// Conexión con Kaku: la activación del ZIP y la del botón «Connect to Kaku»
require_once plugin_dir_path( __FILE__ ) . 'validate/validate.php';

// Dirección de Kaku con la que habla el plugin. Se puede fijar antes en
// `wp-config.php`, que es como un WordPress de pruebas habla con un Kaku local; el
// ZIP que se descarga desde la cuenta trae la del Kaku que lo generó en su fichero
// de conexión. La copia del directorio no lo trae y usa la de producción.
if ( ! defined( 'KAKU_BACKEND_URL' ) ) {
	define( 'KAKU_BACKEND_URL', kaku_bundled_connection()['backend_url'] ?? 'https://kaku-app.pro' );
}

// Página «Kaku» del escritorio, el botón de conectar y el aviso mientras no lo está
require_once plugin_dir_path( __FILE__ ) . 'admin/connect.php';
require_once plugin_dir_path( __FILE__ ) . 'admin/showcase.php';

// Funciones generales
require_once plugin_dir_path( __FILE__ ) . 'lib/functions.php';

// Conexión de un clic: Kaku entrega el código del sitio tras instalar el plugin
require_once plugin_dir_path( __FILE__ ) . 'validate/pair.php';

// La clave propia de este sitio, que Kaku entrega a los conectados con la de la cuenta
require_once plugin_dir_path( __FILE__ ) . 'validate/connection-key.php';

// System Info — snapshot del entorno (PHP/WP/MySQL/límites) para el health check
require_once plugin_dir_path( __FILE__ ) . 'system-info/system-info.php';

// Actualizaciones: el aviso a Kaku de la versión instalada tras actualizarse.
// El plugin lo actualiza WordPress desde el directorio, como cualquier otro.
require_once plugin_dir_path( __FILE__ ) . 'lib/update.php';

// Marcado legible por máquina del contenido que escribe la IA (art. 50.2 del
// Reglamento europeo de IA): postmeta en cada entrada y declaración en el <head>,
// más el marcado retroactivo de lo que escribieron las versiones anteriores
require_once plugin_dir_path( __FILE__ ) . 'ai-content/marking.php';
require_once plugin_dir_path( __FILE__ ) . 'ai-content/backfill.php';

// Creación de posts. Kaku publica siempre bloques Gutenberg core: el theme del
// cliente los estila por su plantilla de single, también en sites con Elementor/
// Divi/WPBakery, así que no se serializan formatos propietarios por builder.
require_once plugin_dir_path( __FILE__ ) . 'create-post/article-blocks.php';
require_once plugin_dir_path( __FILE__ ) . 'create-post/gutenberg.php';
require_once plugin_dir_path( __FILE__ ) . 'create-post/schema.php';
require_once plugin_dir_path( __FILE__ ) . 'create-post/content-styles.php';

// Borrado de posts (mover a papelera)
require_once plugin_dir_path( __FILE__ ) . 'delete-post/trash.php';

// Meta Optimizer — lectura de páginas y escritura de metas
require_once plugin_dir_path( __FILE__ ) . 'read-pages/pages.php';
require_once plugin_dir_path( __FILE__ ) . 'read-pages/page-content.php';
require_once plugin_dir_path( __FILE__ ) . 'meta-tags/write.php';
require_once plugin_dir_path( __FILE__ ) . 'meta-tags/delete-hook.php';

// Link Optimizer — leer el contenido de todos los idiomas y aplicar sugerencias
// de enlazado y mejoras de anchor en WordPress
require_once plugin_dir_path( __FILE__ ) . 'link-optimizer/rest-languages.php';
require_once plugin_dir_path( __FILE__ ) . 'link-optimizer/apply-link.php';
require_once plugin_dir_path( __FILE__ ) . 'link-optimizer/apply-anchor.php';
require_once plugin_dir_path( __FILE__ ) . 'link-optimizer/fix-link.php';
require_once plugin_dir_path( __FILE__ ) . 'link-optimizer/rewrite-fragment.php';

// Content Refresh — lectura del HTML crudo y escritura del HTML refrescado por IA
require_once plugin_dir_path( __FILE__ ) . 'refresh-content/elementor.php';
require_once plugin_dir_path( __FILE__ ) . 'refresh-content/elementor-create.php';
require_once plugin_dir_path( __FILE__ ) . 'refresh-content/read-html.php';
require_once plugin_dir_path( __FILE__ ) . 'refresh-content/write-html.php';

// WooCommerce Optimizer — lectura de productos, escritura de cambios SEO y tab FAQ
require_once plugin_dir_path( __FILE__ ) . 'woocommerce-optimizer/read-products.php';
require_once plugin_dir_path( __FILE__ ) . 'woocommerce-optimizer/optimize-product.php';
require_once plugin_dir_path( __FILE__ ) . 'woocommerce-optimizer/faq-tab.php';

// Image Optimizer — Media Library, alt multi-idioma (escritura en siblings nativos) y compresión de originales
require_once plugin_dir_path( __FILE__ ) . 'image-optimizer/read-images.php';
require_once plugin_dir_path( __FILE__ ) . 'image-optimizer/apply-image-optimizer.php';
require_once plugin_dir_path( __FILE__ ) . 'image-optimizer/compress-image.php';

// Category Sync — envío a Kaku de las categorías del sitio
require_once plugin_dir_path( __FILE__ ) . 'category-sync/sync.php';

// Tag Sync — envío a Kaku de las etiquetas (post_tag) del sitio
require_once plugin_dir_path( __FILE__ ) . 'tag-sync/sync.php';

// Registramos los hooks
register_activation_hook( __FILE__, 'kaku_activate_plugin' );
register_deactivation_hook( __FILE__, 'kaku_deactivate_plugin' );

