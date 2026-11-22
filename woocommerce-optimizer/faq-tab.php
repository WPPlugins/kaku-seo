<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * FAQ por producto: tab nativa de WooCommerce + schema FAQPage en wp_head.
 * Las FAQ viven en el meta _kaku_faq, separado de post_content, para no romper
 * layouts hechos con page builders. Si el tema reemplaza single-product.php sin
 * renderizar las tabs nativas, la tab no aparece pero el schema sí.
 */

add_filter( 'woocommerce_product_tabs', 'kaku_register_product_faq_tab', 50 );

function kaku_register_product_faq_tab( array $tabs ): array {
    global $post;
    if ( ! $post ) return $tabs;

    $faq = get_post_meta( $post->ID, '_kaku_faq', true );
    if ( ! is_array( $faq ) || empty( $faq ) ) {
        return $tabs;
    }

    $tabs['kaku_faq'] = [
        'title'    => kaku_product_faq_title( kaku_product_faq_language( $post->ID ) ),
        'priority' => 25,
        'callback' => 'kaku_render_product_faq_tab',
    ];

    return $tabs;
}

/**
 * Idioma en que se rotula la pestaña: el de la ficha en una tienda multilingüe
 * (las FAQ se generan en ese idioma) y, si no, el del sitio.
 */
function kaku_product_faq_language( int $post_id ): string {
    $lang = function_exists( 'kaku_get_post_language' ) ? kaku_get_post_language( $post_id ) : null;

    return $lang ?: (string) get_locale();
}

/**
 * Rótulo de la pestaña FAQ en el idioma dado. El plugin no distribuye ficheros
 * de traducción, así que el rótulo va con el mapa de los idiomas que Kaku
 * reconoce; un idioma fuera de él lleva el rótulo traducible, que traducen los
 * paquetes de idioma de translate.wordpress.org y sin ellos sale en inglés. Acepta
 * códigos de multilingüe (`es`, `pt-br`, `zh-hans`) y locales de WordPress
 * (`es_ES`, `nb_NO`). El filtro `kaku_product_faq_tab_title` permite al sitio
 * fijar el suyo.
 */
function kaku_product_faq_title( string $language ): string {
    $titles = [
        'en' => 'Frequently asked questions',
        'es' => 'Preguntas frecuentes',
        'fr' => 'Questions fréquentes',
        'de' => 'Häufig gestellte Fragen',
        'it' => 'Domande frequenti',
        'pt' => 'Perguntas frequentes',
        'nl' => 'Veelgestelde vragen',
        'pl' => 'Najczęściej zadawane pytania',
        'ru' => 'Часто задаваемые вопросы',
        'ja' => 'よくある質問',
        'zh' => '常见问题',
        'ko' => '자주 묻는 질문',
        'ar' => 'الأسئلة الشائعة',
        'tr' => 'Sıkça sorulan sorular',
        'sv' => 'Vanliga frågor',
        'da' => 'Ofte stillede spørgsmål',
        'no' => 'Ofte stilte spørsmål',
        'nb' => 'Ofte stilte spørsmål',
        'nn' => 'Ofte stilte spørsmål',
        'fi' => 'Usein kysytyt kysymykset',
        'cs' => 'Často kladené otázky',
        'el' => 'Συχνές ερωτήσεις',
        'he' => 'שאלות נפוצות',
        'hu' => 'Gyakran ismételt kérdések',
        'ro' => 'Întrebări frecvente',
        'sk' => 'Často kladené otázky',
        'uk' => 'Поширені запитання',
        'vi' => 'Câu hỏi thường gặp',
        'th' => 'คำถามที่พบบ่อย',
        'id' => 'Pertanyaan yang sering diajukan',
        'hi' => 'अक्सर पूछे जाने वाले प्रश्न',
        'bg' => 'Често задавани въпроси',
        'hr' => 'Česta pitanja',
        'et' => 'Korduma kippuvad küsimused',
        'lt' => 'Dažnai užduodami klausimai',
        'lv' => 'Biežāk uzdotie jautājumi',
        'sl' => 'Pogosta vprašanja',
        'sr' => 'Често постављана питања',
        'ca' => 'Preguntes freqüents',
        'eu' => 'Ohiko galderak',
        'gl' => 'Preguntas frecuentes',
    ];

    $key   = strtolower( substr( $language, 0, 2 ) );
    $title = $titles[ $key ] ?? __( 'Frequently asked questions', 'kaku-seo' );

    return (string) apply_filters( 'kaku_product_faq_tab_title', $title, $language );
}

function kaku_render_product_faq_tab(): void {
    global $post;
    $faq = get_post_meta( $post->ID, '_kaku_faq', true );
    if ( ! is_array( $faq ) || empty( $faq ) ) return;

    echo '<div class="kaku-product-faq">';
    foreach ( $faq as $i => $item ) {
        $q = isset( $item['question'] ) ? (string) $item['question'] : '';
        $a = isset( $item['answer'] ) ? (string) $item['answer'] : '';
        if ( $q === '' || $a === '' ) continue;

        printf(
            '<details class="kaku-product-faq__item"%s><summary>%s</summary><div class="kaku-product-faq__answer">%s</div></details>',
            $i === 0 ? ' open' : '',
            esc_html( $q ),
            wp_kses_post( wpautop( $a ) )
        );
    }
    echo '</div>';
}

/**
 * Schema FAQPage en wp_head. Solo en single-product y si hay FAQ guardadas.
 * Si Yoast/Rank Math ya emiten su propio FAQPage para este post (no es lo
 * habitual en productos) habrá duplicado — Google los deduplica, pero lo
 * indicamos en logs por si el usuario reporta warnings en GSC.
 */
add_action( 'wp_head', 'kaku_render_product_faq_schema', 30 );

function kaku_render_product_faq_schema(): void {
    if ( ! function_exists( 'is_product' ) || ! is_product() ) return;

    $post_id = get_queried_object_id();
    if ( ! $post_id ) return;

    $faq = get_post_meta( $post_id, '_kaku_faq', true );
    if ( ! is_array( $faq ) || empty( $faq ) ) return;

    $entities = [];
    foreach ( $faq as $item ) {
        if ( ! is_array( $item ) ) continue;
        $q = isset( $item['question'] ) ? trim( (string) $item['question'] ) : '';
        $a = isset( $item['answer'] ) ? trim( (string) $item['answer'] ) : '';
        if ( $q === '' || $a === '' ) continue;

        $entities[] = [
            '@type'          => 'Question',
            'name'           => wp_strip_all_tags( $q ),
            'acceptedAnswer' => [
                '@type' => 'Answer',
                'text'  => wp_strip_all_tags( $a ),
            ],
        ];
    }

    if ( empty( $entities ) ) return;

    $schema = [
        '@context'   => 'https://schema.org',
        '@type'      => 'FAQPage',
        'mainEntity' => $entities,
    ];

    // Sin JSON_UNESCAPED_SLASHES: con él, un `</script>` dentro de un texto de
    // la FAQ se serializa literal y cierra este bloque, dejando ejecutable lo
    // que venga detrás en cada página de producto. JSON_HEX_TAG neutraliza
    // además cualquier `<`/`>` restante; los buscadores leen igual el escapado.
    wp_print_inline_script_tag(
        wp_json_encode( $schema, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP ),
        [ 'type' => 'application/ld+json' ]
    );
}

/**
 * CSS mínimo del acordeón FAQ, en línea y solo cuando hay FAQ que mostrar: tan
 * corto que no merece un fichero aparte.
 */
add_action( 'wp_enqueue_scripts', 'kaku_enqueue_product_faq_styles' );

function kaku_enqueue_product_faq_styles(): void {
    if ( ! function_exists( 'is_product' ) || ! is_product() ) return;

    $post_id = get_queried_object_id();
    if ( ! $post_id ) return;

    $faq = get_post_meta( $post_id, '_kaku_faq', true );
    if ( ! is_array( $faq ) || empty( $faq ) ) return;

    wp_register_style( 'kaku-product-faq', false, [], KAKU_PLUGIN_VERSION );
    wp_enqueue_style( 'kaku-product-faq' );
    wp_add_inline_style(
        'kaku-product-faq',
        '.kaku-product-faq__item{border-bottom:1px solid #e5e7eb;padding:.75rem 0}.kaku-product-faq__item summary{cursor:pointer;font-weight:600;list-style:none}.kaku-product-faq__item summary::-webkit-details-marker{display:none}.kaku-product-faq__answer{padding-top:.5rem;color:#374151}'
    );
}
