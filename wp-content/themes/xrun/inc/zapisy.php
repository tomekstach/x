<?php

/**
 * Zapisy na jednej stronie.
 *
 * Wybór biegów i dystansów, dane zawodnika i płatność są na jednej stronie /zapisy/.
 * Pod spodem działa standardowy checkout WooCommerce (Checkout Field Editor Pro, Tpay, Woo Discount Rules,
 * custom_update_order() z functions.php), a wybór biegów jest na bieżąco synchronizowany z koszykiem (wc-ajax).
 *
 * Włączenie: strona o slugu "zapisy" (lub dowolna z shortcodem [xrun_zapisy]) jest podmieniana automatycznie.
 * Wyłączenie: add_filter('xrun_zapisy_enabled', '__return_false');
 *
 * @package XRUN
 */

defined('ABSPATH') || exit;

/**
 * Kolejność wyświetlania dystansów.
 */
function xrun_zapisy_distance_order(): array
{
    return apply_filters('xrun_zapisy_distance_order', ['Start', 'Intro', 'Classic', 'Long', 'Vertical', 'Kids']);
}

function xrun_zapisy_enabled(): bool
{
    return (bool) apply_filters('xrun_zapisy_enabled', true);
}

/**
 * Czy bieżąca strona to strona zapisów (strona o slugu "zapisy" w dowolnym języku WPML albo strona z shortcodem).
 */
function xrun_zapisy_is_page(): bool
{
    static $result = null;

    if ($result !== null) {
        return $result;
    }

    if (!did_action('wp')) {
        return false;
    }

    $result = false;

    if (!xrun_zapisy_enabled() || !is_page()) {
        return $result;
    }

    $current = get_queried_object();
    if (!$current instanceof WP_Post) {
        return $result;
    }

    if (has_shortcode($current->post_content, 'xrun_zapisy')) {
        $result = true;

        return $result;
    }

    $zapisy = get_page_by_path('zapisy', OBJECT, 'page');
    if (!$zapisy instanceof WP_Post) {
        return $result;
    }

    $default_language = apply_filters('wpml_default_language', null);
    $original_id = $default_language
        ? apply_filters('wpml_object_id', $current->ID, 'page', false, $default_language)
        : $current->ID;

    $result = (int) $original_id === (int) $zapisy->ID;

    return $result;
}

/**
 * Czy trwa żądanie AJAX checkoutu wysłane z formularza zapisów (aktualizacja podsumowania / złożenie zamówienia).
 */
function xrun_zapisy_is_checkout_ajax(): bool
{
    if (!wp_doing_ajax()) {
        return false;
    }

    if (!empty($_POST['xrun_zapisy'])) {
        return true;
    }

    if (!empty($_POST['post_data']) && is_string($_POST['post_data'])) {
        wp_parse_str(wp_unslash($_POST['post_data']), $post_data);

        return !empty($post_data['xrun_zapisy']);
    }

    return false;
}

/**
 * Wpis (produkt, wariant) w języku domyślnym WPML - przetłumaczone kategorie i atrybuty nie zawsze mają skopiowane pola (flaga biegu, "typ", "dystans").
 */
function xrun_zapisy_original_id(int $id, string $type = 'product'): int
{
    $default_language = apply_filters('wpml_default_language', null);
    if (!$default_language) {
        return $id;
    }

    return (int) apply_filters('wpml_object_id', $id, $type, true, $default_language) ?: $id;
}

/**
 * Wykonuje funkcję w domyślnym języku WPML (np. żeby pobrać kategorie biegów razem z ich polami).
 */
function xrun_zapisy_in_default_language(callable $callback)
{
    $default_language = apply_filters('wpml_default_language', null);
    $current_language = apply_filters('wpml_current_language', null);

    if (!$default_language || $default_language === $current_language) {
        return $callback();
    }

    do_action('wpml_switch_language', $default_language);
    try {
        return $callback();
    } finally {
        do_action('wpml_switch_language', $current_language);
    }
}

/**
 * Czy produkt należy do kategorii biegów (term meta is_running_category = 1).
 * Sprawdzamy oryginał produktu (język domyślny), bo przetłumaczona kategoria może nie mieć tego pola.
 */
function xrun_zapisy_is_run_product($product_id): bool
{
    static $cache = [];

    $product_id = (int) $product_id;

    if (!isset($cache[$product_id])) {
        $is_run = false;
        $terms = xrun_zapisy_in_default_language(function () use ($product_id) {
            return get_the_terms(xrun_zapisy_original_id($product_id), 'product_cat');
        });

        if ($terms && !is_wp_error($terms)) {
            foreach ($terms as $term) {
                if (get_term_meta($term->term_id, 'is_running_category', true) === '1') {
                    $is_run = true;
                    break;
                }
            }
        }

        $cache[$product_id] = $is_run;
    }

    return $cache[$product_id];
}

function xrun_zapisy_currency_symbol(): string
{
    return html_entity_decode(get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8');
}

function xrun_zapisy_money(float $amount): string
{
    return number_format_i18n($amount, 2) . "\u{00a0}" . xrun_zapisy_currency_symbol();
}

function xrun_zapisy_distance_label(string $name): string
{
    $label = in_array($name, ['Vertical', 'Kids'], true) ? $name : $name . ' Trail';

    return apply_filters('xrun_zapisy_distance_label', $label, $name);
}

/**
 * Parsuje datę biegu z pola ACF "data" (Ymd albo d/m/Y).
 */
function xrun_zapisy_run_date(int $product_id): ?DateTime
{
    $raw = trim((string) get_post_meta($product_id, 'data', true));

    if ($raw === '') {
        $raw = trim((string) get_post_meta(xrun_zapisy_original_id($product_id), 'data', true));
    }

    if ($raw === '') {
        return null;
    }

    $formats = preg_match('/^\d{8}$/', $raw) ? ['Ymd'] : ['d/m/Y', 'Y-m-d'];
    foreach ($formats as $format) {
        $date = DateTime::createFromFormat($format, $raw, wp_timezone());
        if ($date instanceof DateTime) {
            $date->setTime(12, 0);

            return $date;
        }
    }

    return null;
}

/**
 * Miejscowość biegu: pole ACF (jeśli istnieje) albo domyślna mapa po slugu produktu w języku domyślnym.
 */
function xrun_zapisy_run_location(int $product_id): string
{
    foreach ([$product_id, xrun_zapisy_original_id($product_id)] as $source_id) {
        foreach (['miejsce', 'miejscowosc', 'lokalizacja', 'miasto'] as $meta_key) {
            $value = trim((string) get_post_meta($source_id, $meta_key, true));
            if ($value !== '') {
                return $value;
            }
        }
    }

    $original_id = xrun_zapisy_original_id($product_id);
    $slug = (string) get_post_field('post_name', $original_id);

    $map = apply_filters('xrun_zapisy_default_locations', [
        'kopce' => 'Dobczyce',
        'muszyna' => 'Muszyna',
        'wyspow' => 'Limanowa',
        'szczyrk' => 'Szczyrk',
        'kingi' => 'Krościenko nad Dunajcem',
        'vistula' => 'Wisła',
    ]);

    $location = '';
    foreach ($map as $fragment => $place) {
        if (strpos($slug, $fragment) !== false) {
            $location = $place;
            break;
        }
    }

    return (string) apply_filters('xrun_zapisy_run_location', $location, $product_id);
}

/**
 * Lista biegów (produkty z kategorii biegów) wraz z dostępnymi dystansami (wariantami).
 */
function xrun_zapisy_get_runs(): array
{
    // Biegi wybieramy w języku domyślnym (tam są pola kategorii, atrybuty "typ" i "dystans"), a potem podmieniamy na tłumaczenia z bieżącego języka
    $original_posts = xrun_zapisy_in_default_language(function () {
        // Flagę sprawdzamy osobno dla każdej kategorii (jak w reszcie motywu) - filtr meta w get_terms bywa zawodny z WPML/ACF
        $terms = get_terms([
            'taxonomy' => 'product_cat',
            'hide_empty' => false,
        ]);

        $term_ids = [];
        if (!is_wp_error($terms)) {
            foreach ($terms as $term) {
                if (get_term_meta($term->term_id, 'is_running_category', true) === '1') {
                    $term_ids[] = $term->term_id;
                }
            }
        }

        $GLOBALS['xrun_zapisy_debug'] = ['run_categories' => $term_ids, 'products' => 0, 'skipped' => []];

        if (empty($term_ids)) {
            return [];
        }

        $query = new WP_Query([
            'post_type' => 'product',
            'post_status' => 'publish',
            'posts_per_page' => -1,
            'orderby' => 'menu_order title',
            'order' => 'ASC',
            'no_found_rows' => true,
            'tax_query' => [
                [
                    'taxonomy' => 'product_cat',
                    'field' => 'term_id',
                    'terms' => $term_ids,
                ],
            ],
        ]);

        return $query->posts;
    });

    $current_language = apply_filters('wpml_current_language', null);
    $order = xrun_zapisy_distance_order();
    $runs = [];

    foreach ($original_posts as $original_post) {
        $GLOBALS['xrun_zapisy_debug']['products']++;
        $product_id = $current_language
            ? (int) apply_filters('wpml_object_id', $original_post->ID, 'product', true, $current_language)
            : $original_post->ID;
        $product = wc_get_product($product_id ?: $original_post->ID);
        if (!$product || !$product->is_type('variable') || $product->get_status() !== 'publish') {
            $GLOBALS['xrun_zapisy_debug']['skipped'][$original_post->ID] = 'nie jest opublikowanym produktem zmiennym';
            continue;
        }

        $distances = [];
        $hidden = 0;
        foreach ($product->get_children() as $variation_id) {
            $variation = wc_get_product($variation_id);
            if (!$variation instanceof WC_Product_Variation || !$variation->variation_is_visible()) {
                $hidden++;
                continue;
            }

            // "typ" i "dystans" czytamy z wariantu oryginalnego - w tłumaczeniu wartości atrybutów mogą być przetłumaczone
            $original_variation = wc_get_product(xrun_zapisy_original_id($variation_id, 'product_variation'));
            $attributes = ($original_variation instanceof WC_Product_Variation ? $original_variation : $variation)->get_variation_attributes(false);
            $name = (string) ($attributes['dystans'] ?? '');
            if ($name === '' || (isset($attributes['typ']) && $attributes['typ'] !== 'Bieg')) {
                continue;
            }

            $is_kids = strcasecmp($name, 'Kids') === 0;
            $details = trim(wp_strip_all_tags($variation->get_description()));
            if ($details === '' && $is_kids) {
                $details = __('dzieci 3–15 lat', 'xrun');
            }

            $distances[] = [
                'variation_id' => $variation->get_id(),
                'name' => $name,
                'label' => xrun_zapisy_distance_label($name),
                'details' => apply_filters('xrun_zapisy_distance_details', $details, $variation),
                'price' => (float) $variation->get_price(),
                'regular_price' => (float) $variation->get_regular_price(),
                'in_stock' => $variation->is_in_stock(),
                'is_kids' => $is_kids,
            ];
        }

        if (empty($distances)) {
            $GLOBALS['xrun_zapisy_debug']['skipped'][$original_post->ID] = sprintf('brak widocznych dystansów (ukryte warianty: %d)', $hidden);
            continue;
        }

        usort($distances, function ($a, $b) use ($order) {
            $pos_a = array_search($a['name'], $order, true);
            $pos_b = array_search($b['name'], $order, true);

            return ($pos_a === false ? 99 : $pos_a) <=> ($pos_b === false ? 99 : $pos_b);
        });

        $available_prices = array_column(array_filter($distances, function ($distance) {
            return $distance['in_stock'];
        }), 'price');

        $date = xrun_zapisy_run_date($product->get_id());
        $location = xrun_zapisy_run_location($product->get_id());
        $meta = [];
        if ($date) {
            $meta[] = wp_date('j F Y', $date->getTimestamp());
        }
        if ($location !== '') {
            $meta[] = $location;
        }

        $runs[] = [
            'product_id' => $product->get_id(),
            'name' => $product->get_name(),
            'meta' => implode(' · ', $meta),
            'min_price' => $available_prices ? min($available_prices) : 0.0,
            'distances' => $distances,
        ];
    }

    return $runs;
}

/**
 * Klucz wariantu produktu ze sklepu w koszyku: id wariantu + wybrane wartości atrybutów (dla wariantów "dowolna wartość" jeden wariant to kilka opcji).
 * Atrybuty w formacie attribute_{nazwa} => wartość, tak jak w $cart_item['variation'].
 */
function xrun_zapisy_addon_key(int $variation_id, array $attributes): string
{
    if (!$variation_id) {
        return '0';
    }

    $normalized = [];
    foreach ($attributes as $name => $value) {
        $normalized[strtolower((string) $name)] = strtolower(trim((string) $value));
    }
    ksort($normalized);

    return $variation_id . ':' . substr(md5(wp_json_encode($normalized)), 0, 10);
}

/**
 * Nazwa wartości atrybutu do przycisku wyboru (dla atrybutów globalnych nazwa terminu zamiast sluga).
 */
function xrun_zapisy_attribute_value_label(string $name, string $value): string
{
    foreach ([$name, 'pa_' . $name] as $taxonomy) {
        if (taxonomy_exists($taxonomy)) {
            $term = get_term_by('slug', $value, $taxonomy);

            return $term ? $term->name : $value;
        }
    }

    return $value;
}

/**
 * Opcje do wyboru dla produktu ze sklepu: [['variation_id', 'attributes', 'key', 'label', 'in_stock', 'default', 'price', 'regular_price'], ...].
 * Takie same opcje (np. zdublowane warianty o tym samym rozmiarze) łączymy w jedną, a warianty z atrybutem "dowolna wartość"
 * rozwijamy do wartości dostępnych w produkcie.
 */
function xrun_zapisy_addon_options(WC_Product $product): array
{
    if ($product->is_type('simple')) {
        return [array_merge([
            'variation_id' => 0,
            'attributes' => [],
            'key' => '0',
            'label' => '',
            'in_stock' => $product->is_in_stock(),
            'default' => true,
        ], xrun_zapisy_addon_prices($product))];
    }

    if (!$product->is_type('variable')) {
        return [];
    }

    $allowed = [];
    foreach ($product->get_variation_attributes() as $name => $values) {
        $allowed[sanitize_title($name)] = array_values((array) $values);
    }

    $defaults = $product->get_default_attributes();
    $options = [];

    foreach ($product->get_children() as $variation_id) {
        $variation = wc_get_product($variation_id);
        if (!$variation instanceof WC_Product_Variation || !$variation->variation_is_visible()) {
            continue;
        }

        $combinations = [[]];
        foreach ($variation->get_variation_attributes(false) as $name => $value) {
            $values = $value !== '' ? [$value] : ($allowed[$name] ?? []);
            $next = [];
            foreach ($combinations as $combination) {
                foreach ($values as $option_value) {
                    $next[] = $combination + ['attribute_' . $name => (string) $option_value];
                }
            }
            $combinations = $next;
        }

        $prices = xrun_zapisy_addon_prices($variation);

        foreach ($combinations as $attributes) {
            $label = [];
            $is_default = !empty($defaults);
            foreach ($attributes as $attribute => $value) {
                $name = substr($attribute, 10);
                $label[] = xrun_zapisy_attribute_value_label($name, $value);
                $is_default = $is_default && isset($defaults[$name]) && strtolower((string) $defaults[$name]) === strtolower($value);
            }
            $label = implode(' / ', $label);

            $option = array_merge([
                'variation_id' => $variation->get_id(),
                'attributes' => $attributes,
                'key' => xrun_zapisy_addon_key($variation->get_id(), $attributes),
                'label' => $label,
                'in_stock' => $variation->is_in_stock(),
                'default' => $is_default,
            ], $prices);

            // Powtórzone opcje (ten sam rozmiar w kilku wariantach) - zostaje pierwsza, chyba że jest niedostępna
            $existing = $options[strtolower($label)] ?? null;
            if (!$existing || (!$existing['in_stock'] && $option['in_stock'])) {
                $options[strtolower($label)] = $option;
            }
        }
    }

    return array_values($options);
}

/**
 * Cena wyświetlana i cena regularna produktu. Rabaty Woo Discount Rules (np. -30% na produkty ze sklepu) nie są zapisane
 * w produkcie, tylko liczone przez wtyczkę, więc pytamy ją o cenę po rabacie.
 *
 * @return array{price: float, regular_price: float}
 */
function xrun_zapisy_addon_prices(WC_Product $product): array
{
    $price = (float) wc_get_price_to_display($product);
    $regular = (float) wc_get_price_to_display($product, ['price' => $product->get_regular_price()]);

    if (has_filter('advanced_woo_discount_rules_get_product_discount_price_from_custom_price')) {
        $discounted = apply_filters('advanced_woo_discount_rules_get_product_discount_price_from_custom_price', $product->get_price(), $product, 1, 0, 'discounted_price', true, false);

        if (is_numeric($discounted) && (float) $discounted > 0 && (float) $discounted < (float) $product->get_price()) {
            $price = (float) wc_get_price_to_display($product, ['price' => (float) $discounted]);
        }
    }

    return ['price' => $price, 'regular_price' => max($regular, $price)];
}

/**
 * Produkty ze sklepu oznaczone w WooCommerce jako wyróżnione (gwiazdka), które można dodać do zapisu:
 * [['product_id', 'name', 'image', 'variable', 'options' => xrun_zapisy_addon_options()], ...]
 * Filtr xrun_zapisy_addons_args pozwala zmienić zapytanie (np. limit albo kolejność).
 */
function xrun_zapisy_get_addons(): array
{
    $query = new WP_Query(apply_filters('xrun_zapisy_addons_args', [
        'post_type' => 'product',
        'post_status' => 'publish',
        'posts_per_page' => 12,
        'orderby' => 'menu_order title',
        'order' => 'ASC',
        'no_found_rows' => true,
        'tax_query' => [
            [
                'taxonomy' => 'product_visibility',
                'field' => 'name',
                'terms' => 'featured',
            ],
        ],
    ]));

    $addons = [];

    foreach ($query->posts as $post) {
        $product = wc_get_product($post->ID);
        if (!$product || xrun_zapisy_is_run_product($post->ID) || !$product->is_purchasable()) {
            continue;
        }

        $options = xrun_zapisy_addon_options($product);

        if (!array_filter(array_column($options, 'in_stock'))) {
            continue;
        }

        $image_id = $product->get_image_id();

        $addons[] = [
            'product_id' => $product->get_id(),
            'name' => $product->get_name(),
            'image' => $image_id
                ? wp_get_attachment_image($image_id, 'woocommerce_thumbnail', false, ['class' => 'xrun-addon__img', 'loading' => 'lazy'])
                : wc_placeholder_img('woocommerce_thumbnail', ['class' => 'xrun-addon__img']),
            'variable' => $product->is_type('variable'),
            'options' => $options,
        ];
    }

    return $addons;
}

/**
 * Tryb pól zawodnika w checkoucie: "kids" (w koszyku wyłącznie biegi dzieci - dane opiekuna) albo "adult".
 * Odpowiada logice filtra woocommerce_checkout_fields w functions.php.
 */
function xrun_zapisy_cart_mode(): string
{
    $kids = false;
    $adult = false;

    if (WC()->cart) {
        foreach (WC()->cart->get_cart() as $item) {
            if (!xrun_zapisy_is_run_product($item['product_id'])) {
                continue;
            }

            if (xrun_is_kids_variation($item['variation_id'])) {
                $kids = true;
            } else {
                $adult = true;
            }
        }
    }

    return $kids && !$adult ? 'kids' : 'adult';
}

/**
 * Biegi znajdujące się w koszyku: [product_id => [variation_id => ['kids' => [row_id, ...]]]]
 */
function xrun_zapisy_cart_selection(): array
{
    $selection = [];

    if (!WC()->cart) {
        return $selection;
    }

    foreach (WC()->cart->get_cart() as $cart_key => $item) {
        $product_id = (int) $item['product_id'];
        if (!xrun_zapisy_is_run_product($product_id)) {
            continue;
        }

        $variation_id = (int) $item['variation_id'];
        if (!isset($selection[$product_id][$variation_id])) {
            $selection[$product_id][$variation_id] = ['kids' => []];
        }

        if (xrun_is_kids_variation($variation_id)) {
            $selection[$product_id][$variation_id]['kids'][] = $item['xrun_zk_id'] ?? 'c' . substr(md5($cart_key), 0, 10);
        }
    }

    return $selection;
}

function xrun_zapisy_cart_has_other_items(): bool
{
    if (!WC()->cart) {
        return false;
    }

    foreach (WC()->cart->get_cart() as $item) {
        if (!xrun_zapisy_is_run_product($item['product_id'])) {
            return true;
        }
    }

    return false;
}

function xrun_zapisy_races_label(int $count): string
{
    if ($count === 1) {
        return __('bieg', 'xrun');
    }

    $last = $count % 10;
    $last_two = $count % 100;

    return $last >= 2 && $last <= 4 && ($last_two < 12 || $last_two > 14) ? __('biegi', 'xrun') : __('biegów', 'xrun');
}

/**
 * Ceny biegów z koszyka po rabatach (Woo Discount Rules zmienia ceny pozycji, np. -10% za 3 biegi na tym samym dystansie)
 * oraz podsumowanie rabatów: jedna pozycja na dystans, np. "Rabat karnetu 10% za 3 biegi Intro".
 *
 * @return array{lines: array<int, array<int, array{paid: float, base: float}>>, discounts: array<int, array{label: string, amount: float}>, others: array}
 */
function xrun_zapisy_cart_summary(): array
{
    $summary = ['lines' => [], 'discounts' => [], 'others' => []];

    if (!WC()->cart) {
        return $summary;
    }

    WC()->cart->calculate_totals();

    $groups = [];
    foreach (WC()->cart->get_cart() as $cart_key => $item) {
        $product_id = (int) $item['product_id'];
        if (!xrun_zapisy_is_run_product($product_id)) {
            // Produkty ze sklepu pokazujemy w podsumowaniu razem z biegami (można je tam usunąć)
            $details = array_filter(array_map('strval', array_values((array) ($item['variation'] ?? []))));
            $details[] = sprintf(_n('%d szt.', '%d szt.', (int) $item['quantity'], 'xrun'), (int) $item['quantity']);

            $summary['others'][] = [
                'key' => $cart_key,
                'product_id' => $product_id,
                'variation_id' => (int) $item['variation_id'],
                'variant' => xrun_zapisy_addon_key((int) $item['variation_id'], (array) ($item['variation'] ?? [])),
                'name' => get_the_title($product_id),
                'detail' => implode(' · ', $details),
                'price' => round((float) wc_get_price_to_display($item['data'], ['qty' => (int) $item['quantity']]), 2),
            ];
            continue;
        }

        $paid = (float) $item['data']->get_price();
        // Świeży obiekt wariantu zawiera cenę sprzed rabatów koszykowych
        $variation = wc_get_product($item['variation_id']);
        $base = $variation ? (float) $variation->get_price() : $paid;

        $variation_id = (int) $item['variation_id'];
        $summary['lines'][$product_id][$variation_id]['paid'] = ($summary['lines'][$product_id][$variation_id]['paid'] ?? 0.0) + $paid;
        $summary['lines'][$product_id][$variation_id]['base'] = ($summary['lines'][$product_id][$variation_id]['base'] ?? 0.0) + $base;

        if ($base > $paid) {
            $distance = (string) ($item['variation']['attribute_dystans'] ?? '');
            $groups[$distance]['count'] = ($groups[$distance]['count'] ?? 0) + 1;
            $groups[$distance]['amount'] = ($groups[$distance]['amount'] ?? 0.0) + ($base - $paid);
            $groups[$distance]['base'] = ($groups[$distance]['base'] ?? 0.0) + $base;
        }
    }

    foreach ($groups as $distance => $group) {
        $percent = round($group['amount'] / $group['base'] * 100, 1);
        $summary['discounts'][] = [
            'label' => sprintf(
                /* translators: 1: percent, 2: number of runs, 3: runs noun, 4: distance */
                __('Rabat karnetu %1$s%% za %2$d %3$s %4$s', 'xrun'),
                wc_format_localized_decimal($percent),
                $group['count'],
                xrun_zapisy_races_label($group['count']),
                $distance
            ),
            'amount' => round($group['amount'], 2),
        ];
    }

    return $summary;
}

function xrun_zapisy_clean_row_id($id): string
{
    return substr(preg_replace('/[^a-zA-Z0-9]/', '', (string) $id), 0, 20);
}

/**
 * Formularz jednego dziecka (bieg Kids). Pola odpowiadają polom APF, z których korzysta custom_update_order().
 */
function xrun_zapisy_kid_row_html(string $id): string
{
    $id_attr = esc_attr($id);
    $name = 'xrun_kid[' . $id_attr . ']';
    $field = function (string $key) use ($id_attr) {
        return esc_attr('xk-' . $id_attr . '-' . $key);
    };

    ob_start();
?>
    <div class="xrun-kid" data-id="<?php echo $id_attr; ?>">
        <div class="xrun-kid__head">
            <strong class="xrun-kid__title"><?php esc_html_e('Dziecko', 'xrun'); ?> <span class="xrun-kid__no"></span></strong>
            <button type="button" class="xrun-kid__remove"><?php esc_html_e('Usuń', 'xrun'); ?></button>
        </div>
        <div class="xrun-fields">
            <p class="xrun-field xrun-field--required">
                <label for="<?php echo $field('first'); ?>"><?php esc_html_e('Imię dziecka', 'xrun'); ?> <abbr class="required" title="<?php esc_attr_e('wymagane', 'xrun'); ?>">*</abbr></label>
                <input type="text" id="<?php echo $field('first'); ?>" name="<?php echo $name; ?>[first_name]" autocomplete="off">
            </p>
            <p class="xrun-field xrun-field--required">
                <label for="<?php echo $field('last'); ?>"><?php esc_html_e('Nazwisko dziecka', 'xrun'); ?> <abbr class="required" title="<?php esc_attr_e('wymagane', 'xrun'); ?>">*</abbr></label>
                <input type="text" id="<?php echo $field('last'); ?>" name="<?php echo $name; ?>[last_name]" autocomplete="off">
            </p>
            <p class="xrun-field xrun-field--required">
                <label for="<?php echo $field('birth'); ?>"><?php esc_html_e('Data urodzenia', 'xrun'); ?> <abbr class="required" title="<?php esc_attr_e('wymagane', 'xrun'); ?>">*</abbr></label>
                <input type="date" id="<?php echo $field('birth'); ?>" name="<?php echo $name; ?>[birth_date]" max="<?php echo esc_attr(wp_date('Y-m-d')); ?>">
            </p>
            <p class="xrun-field">
                <label for="<?php echo $field('club'); ?>"><?php esc_html_e('Klub', 'xrun'); ?> <span class="xrun-optional">(<?php esc_html_e('opcjonalnie', 'xrun'); ?>)</span></label>
                <input type="text" id="<?php echo $field('club'); ?>" name="<?php echo $name; ?>[club]" autocomplete="off">
            </p>
            <p class="xrun-field xrun-field--required">
                <label for="<?php echo $field('city'); ?>"><?php esc_html_e('Miejscowość', 'xrun'); ?> <abbr class="required" title="<?php esc_attr_e('wymagane', 'xrun'); ?>">*</abbr></label>
                <input type="text" id="<?php echo $field('city'); ?>" name="<?php echo $name; ?>[city]" autocomplete="off">
            </p>
            <p class="xrun-field">
                <label for="<?php echo $field('country'); ?>"><?php esc_html_e('Kraj', 'xrun'); ?></label>
                <input type="text" id="<?php echo $field('country'); ?>" name="<?php echo $name; ?>[country]" value="<?php echo esc_attr__('Polska', 'xrun'); ?>" autocomplete="off">
            </p>
            <fieldset class="xrun-field xrun-field--choice">
                <legend><?php esc_html_e('Płeć', 'xrun'); ?> <abbr class="required" title="<?php esc_attr_e('wymagane', 'xrun'); ?>">*</abbr></legend>
                <label><input type="radio" name="<?php echo $name; ?>[sex]" value="kobieta"> <?php esc_html_e('Kobieta', 'xrun'); ?></label>
                <label><input type="radio" name="<?php echo $name; ?>[sex]" value="mezczyzna"> <?php esc_html_e('Mężczyzna', 'xrun'); ?></label>
            </fieldset>
            <fieldset class="xrun-field xrun-field--choice">
                <legend><?php esc_html_e('Posiłek', 'xrun'); ?> <span class="xrun-optional">(<?php esc_html_e('opcjonalnie', 'xrun'); ?>)</span></legend>
                <label><input type="radio" name="<?php echo $name; ?>[meal]" value="miesny"> <?php esc_html_e('Mięsny', 'xrun'); ?></label>
                <label><input type="radio" name="<?php echo $name; ?>[meal]" value="wegetarianski"> <?php esc_html_e('Wegetariański', 'xrun'); ?></label>
            </fieldset>
        </div>
    </div>
<?php

    return ob_get_clean();
}

function xrun_zapisy_billing_html(): string
{
    ob_start();
    do_action('woocommerce_checkout_billing');

    return ob_get_clean();
}

/**
 * Renderuje całą stronę zapisów.
 */
function xrun_zapisy_render(): string
{
    static $rendered = false;

    if ($rendered || !function_exists('WC') || !WC()->cart) {
        return '';
    }
    $rendered = true;

    $runs = xrun_zapisy_get_runs();
    $addons = xrun_zapisy_get_addons();
    $selection = xrun_zapisy_cart_selection();
    $mode = xrun_zapisy_cart_mode();
    $preselect = xrun_zapisy_preselected_run();

    ob_start();
    include get_stylesheet_directory() . '/inc/zapisy-template.php';

    return ob_get_clean();
}

/**
 * Bieg wskazany w adresie (?bieg=ID produktu), np. po przekierowaniu ze strony produktu - zaznaczamy go na liście.
 */
function xrun_zapisy_preselected_run(): int
{
    $product_id = isset($_GET['bieg']) ? absint($_GET['bieg']) : 0;
    if (!$product_id) {
        return 0;
    }

    $language = apply_filters('wpml_current_language', null);
    if ($language) {
        $product_id = (int) apply_filters('wpml_object_id', $product_id, 'product', true, $language);
    }

    return xrun_zapisy_is_run_product($product_id) ? $product_id : 0;
}

/**
 * Adres strony zapisów w bieżącym języku.
 */
function xrun_zapisy_url(): string
{
    return (string) wpml_url_by_slug('zapisy', 'page');
}

/**
 * Stare ścieżki (strona produktu biegu, zamówienie z biegami w koszyku) prowadzą teraz do jednej strony zapisów.
 * Strony "dziękujemy" i płatności (endpointy zamówienia) oraz zamówienia samych produktów ze sklepu zostają bez zmian.
 * Zalogowani administratorzy mogą wejść na strony produktów biegów (przekierowanie z zamówienia obowiązuje ich tak samo jak innych).
 * Wyłączenie: add_filter('xrun_zapisy_redirects', '__return_false');
 */
add_action('template_redirect', function () {
    if (is_admin() || wp_doing_ajax() || !xrun_zapisy_enabled() || !apply_filters('xrun_zapisy_redirects', true)) {
        return;
    }

    $target = xrun_zapisy_url();
    if ($target === '' || xrun_zapisy_is_page()) {
        return;
    }

    // Administratorzy mogą wejść na stronę produktu biegu (np. żeby ją edytować lub podejrzeć)
    if (is_singular('product') && !current_user_can('manage_options') && xrun_zapisy_is_run_product(get_queried_object_id())) {
        wp_safe_redirect(add_query_arg('bieg', get_queried_object_id(), $target), 302);
        exit;
    }

    if (function_exists('is_checkout') && is_checkout() && !is_wc_endpoint_url() && WC()->cart) {
        foreach (WC()->cart->get_cart() as $item) {
            if (xrun_zapisy_is_run_product($item['product_id'])) {
                wp_safe_redirect($target, 302);
                exit;
            }
        }
    }
}, 20);

add_shortcode('xrun_zapisy', 'xrun_zapisy_render');

/**
 * Strona zapisów bez shortcodu: podmieniamy jej treść na formularz (shortcode zostanie wykonany standardowo).
 */
add_filter('the_content', function ($content) {
    if (!in_the_loop() || !is_main_query() || !xrun_zapisy_is_page() || has_shortcode($content, 'xrun_zapisy')) {
        return $content;
    }

    return '[xrun_zapisy]';
}, 5);

/**
 * Checkout WooCommerce na stronie zapisów (skrypty checkoutu, Tpay, Checkout Field Editor Pro).
 */
add_filter('woocommerce_is_checkout', function ($is_checkout) {
    return $is_checkout || xrun_zapisy_is_page() || !empty($GLOBALS['xrun_zapisy_sync']);
});

add_action('wp_enqueue_scripts', function () {
    if (!xrun_zapisy_is_page()) {
        return;
    }

    $dir = get_stylesheet_directory();
    $uri = get_stylesheet_directory_uri();

    wp_enqueue_style('xrun-zapisy', $uri . '/assets/zapisy.css', ['xrun-theme-css'], filemtime($dir . '/assets/zapisy.css'));
    wp_enqueue_script('xrun-zapisy', $uri . '/assets/zapisy.js', ['jquery'], filemtime($dir . '/assets/zapisy.js'), true);
    wp_localize_script('xrun-zapisy', 'xrunZapisy', [
        'ajaxUrl' => WC_AJAX::get_endpoint('xrun_zapisy_sync'),
        'summaryUrl' => WC_AJAX::get_endpoint('xrun_zapisy_summary'),
        'addonUrl' => WC_AJAX::get_endpoint('xrun_zapisy_addon'),
        'nonce' => wp_create_nonce('xrun_zapisy'),
        'mode' => xrun_zapisy_cart_mode(),
        'currency' => xrun_zapisy_currency_symbol(),
        'summary' => xrun_zapisy_cart_summary(),
        'i18n' => [
            'selected' => __('Wybrane biegi: %1$d · z dystansem: %2$d', 'xrun'),
            'selectAll' => __('Zaznacz wszystkie %d biegów', 'xrun'),
            'clearAll' => __('Odznacz wszystkie biegi', 'xrun'),
            'chooseDistance' => __('wybierz dystans', 'xrun'),
            'remove' => __('Usuń z koszyka', 'xrun'),
            'addonAdd' => __('Dodaj do zapisu', 'xrun'),
            'addonAdded' => __('Dodano ✓ · Zmień', 'xrun'),
            'addonRemove' => __('Dodano ✓ · Usuń', 'xrun'),
            'addonBusy' => __('Chwileczkę…', 'xrun'),
            'from' => __('od', 'xrun'),
            'children' => __('dzieci: %d', 'xrun'),
            'noRuns' => __('Wybierz co najmniej jeden bieg wraz z dystansem.', 'xrun'),
            'missingDistance' => __('Wybierz dystans dla biegu: %s.', 'xrun'),
            'error' => __('Nie udało się zaktualizować zapisów. Odśwież stronę i spróbuj ponownie.', 'xrun'),
        ],
    ]);
}, 20);

/**
 * Multi-Step Checkout (wpmc) przebudowuje formularz checkoutu na zakładki - tutaj nie jest potrzebny.
 */
add_action('wp_enqueue_scripts', function () {
    if (xrun_zapisy_is_page()) {
        wp_dequeue_script('wpmc');
        wp_dequeue_style('wpmc');
    }
}, 100);

/**
 * Pusty koszyk na stronie zapisów to normalny stan (przed wyborem biegu) - nie pokazujemy komunikatu o wygasłej sesji.
 */
add_filter('woocommerce_checkout_update_order_review_expired', function ($expired) {
    return xrun_zapisy_is_checkout_ajax() ? false : $expired;
});

add_filter('woocommerce_order_button_text', function ($text) {
    return xrun_zapisy_is_page() || xrun_zapisy_is_checkout_ajax() ? __('Przejdź do płatności', 'xrun') : $text;
}, 99);

/**
 * Komunikaty walidacji: "Imię jest wymaganym polem." zamiast "Imię rozliczeniowy jest wymaganym polem."
 * (WooCommerce dokłada do nazwy pola przedrostek Billing/Shipping), a etykiety z linkiem (np. regulamin) pokazujemy jako zwykły tekst.
 */
add_filter('gettext_with_context', function ($translation, $text, $context, $domain) {
    if ($domain === 'woocommerce' && $context === 'checkout-validation' && in_array($text, ['Billing %s', 'Shipping %s'], true)) {
        return '%s';
    }

    return $translation;
}, 10, 4);

add_filter('woocommerce_checkout_required_field_notice', function ($notice, $field_label) {
    return sprintf(
        __('%s is a required field.', 'woocommerce'),
        '<strong>' . esc_html(trim(wp_strip_all_tags($field_label))) . '</strong>'
    );
}, 10, 2);

/**
 * Synchronizacja wyboru biegów z koszykiem: [{product_id, variation_id, kids: [row_id, ...]}, ...]
 * Pozycje biegów w koszyku są zawsze zastępowane aktualnym wyborem, pozostałe produkty (sklep) zostają.
 */
add_action('wc_ajax_xrun_zapisy_sync', function () {
    if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['security'] ?? '')), 'xrun_zapisy')) {
        wp_send_json_error(['message' => __('Sesja wygasła. Odśwież stronę.', 'xrun')], 403);
    }

    $GLOBALS['xrun_zapisy_sync'] = true;

    $items = json_decode(wp_unslash($_POST['items'] ?? '[]'), true);
    $errors = [];
    $cart = WC()->cart;
    $validated = [];
    $groups = [];

    if (!is_array($items)) {
        wp_send_json_error(['message' => __('Nieprawidłowy wybór dystansów.', 'xrun')], 400);
    }

    foreach ($items as $item) {
        $product_id = is_array($item) ? (int) ($item['product_id'] ?? 0) : 0;
        $variation_id = is_array($item) ? (int) ($item['variation_id'] ?? 0) : 0;
        $variation = $variation_id ? wc_get_product($variation_id) : null;
        $original = $variation_id ? wc_get_product(xrun_zapisy_original_id($variation_id, 'product_variation')) : null;
        $source = $original instanceof WC_Product_Variation ? $original : $variation;
        $attrs = $source instanceof WC_Product_Variation ? $source->get_variation_attributes(false) : [];

        if (
            !xrun_zapisy_is_run_product($product_id)
            || !$variation instanceof WC_Product_Variation
            || $variation->get_parent_id() !== $product_id
            || !$variation->is_purchasable()
            || empty($attrs['dystans'])
            || (isset($attrs['typ']) && $attrs['typ'] !== 'Bieg')
            || (isset($item['kids']) && !is_array($item['kids']))
        ) {
            wp_send_json_error(['message' => __('Wybrany dystans jest niedostępny. Odśwież stronę i spróbuj ponownie.', 'xrun')], 400);
        }

        foreach ($item['kids'] ?? [] as $kid_id) {
            if (!is_scalar($kid_id)) {
                wp_send_json_error(['message' => __('Nieprawidłowe dane dziecka. Odśwież stronę i spróbuj ponownie.', 'xrun')], 400);
            }
        }

        $group = xrun_distance_variation_group($variation_id);
        if (isset($groups[$product_id][$group])) {
            wp_send_json_error(['message' => __('Wybierz najwyżej jeden zwykły dystans, Kids i Vertical dla jednego biegu.', 'xrun')], 400);
        }
        $groups[$product_id][$group] = true;
        $validated[] = ['product_id' => $product_id, 'variation' => $variation, 'group' => $group, 'kids' => $item['kids'] ?? []];
    }

    // Usunięcie produktu ze sklepu z poziomu podsumowania (biegami zarządza wybór po lewej stronie)
    $remove_key = sanitize_text_field(wp_unslash($_POST['remove'] ?? ''));
    $remove_item = $remove_key !== '' ? $cart->get_cart_item($remove_key) : [];
    if ($remove_item && !xrun_zapisy_is_run_product($remove_item['product_id'])) {
        $cart->remove_cart_item($remove_key);
    }

    foreach ($cart->get_cart() as $cart_key => $cart_item) {
        if (xrun_zapisy_is_run_product($cart_item['product_id'])) {
            $cart->remove_cart_item($cart_key);
        }
    }

    // Walidację pól APF robi strona produktu, tu dane zawodnika zbiera checkout
    add_filter('wapf/skip_cart_validation', '__return_true');

    foreach ($validated as $item) {
        $product_id = $item['product_id'];
        $variation = $item['variation'];
        $variation_id = $variation->get_id();
        $attributes = $variation->get_variation_attributes();

        if ($item['group'] === 'kids') {
            $kid_ids = [];
            foreach ((array) $item['kids'] as $kid_id) {
                $kid_id = xrun_zapisy_clean_row_id($kid_id);
                if ($kid_id !== '') {
                    $kid_ids[$kid_id] = true;
                }
            }

            foreach (array_keys($kid_ids ?: ['k' . wp_generate_password(8, false, false) => true]) as $kid_id) {
                if (!$cart->add_to_cart($product_id, 1, $variation_id, $attributes, ['xrun_zk_id' => $kid_id])) {
                    $errors[] = get_the_title($product_id);
                }
            }
        } elseif (!$cart->add_to_cart($product_id, 1, $variation_id, $attributes)) {
            $errors[] = get_the_title($product_id);
        }
    }

    remove_filter('wapf/skip_cart_validation', '__return_true');

    foreach (wc_get_notices('error') as $notice) {
        $errors[] = wp_strip_all_tags(is_array($notice) ? $notice['notice'] : $notice);
    }
    wc_clear_notices();

    $mode = xrun_zapisy_cart_mode();

    // Pola zawodnika zależą od zawartości koszyka (dane opiekuna dla biegów dzieci, a także data urodzenia, zgody itd. dla każdego biegu),
    // więc formularz wysyłamy zawsze, a przeglądarka podmienia go tylko gdy zmienił się zestaw pól
    wp_send_json_success([
        'mode' => $mode,
        'errors' => array_values(array_unique($errors)),
        'billing' => xrun_zapisy_billing_html(),
    ]);
});

/**
 * Dodanie / zmiana wariantu / usunięcie produktu ze sklepu (sekcja "Dodaj do zapisu"): product_id, variation_id, op = add|remove.
 * Produkt trafia do koszyka w jednej sztuce, ponowne dodanie zastępuje poprzedni wariant.
 */
add_action('wc_ajax_xrun_zapisy_addon', function () {
    if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['security'] ?? '')), 'xrun_zapisy')) {
        wp_send_json_error(['message' => __('Sesja wygasła. Odśwież stronę.', 'xrun')], 403);
    }

    $GLOBALS['xrun_zapisy_sync'] = true;

    $product_id = absint($_POST['product_id'] ?? 0);
    $variation_id = absint($_POST['variation_id'] ?? 0);
    $posted_attributes = json_decode(wp_unslash($_POST['attributes'] ?? '{}'), true);
    $posted_attributes = is_array($posted_attributes) ? array_map('wc_clean', $posted_attributes) : [];
    $add = sanitize_key($_POST['op'] ?? '') === 'add';
    $errors = [];
    $cart = WC()->cart;
    $product = wc_get_product($product_id);

    if (!$product || xrun_zapisy_is_run_product($product_id)) {
        wp_send_json_error(['message' => __('Nie udało się zaktualizować zapisów. Odśwież stronę i spróbuj ponownie.', 'xrun')]);
    }

    foreach ($cart->get_cart() as $cart_key => $cart_item) {
        if ((int) $cart_item['product_id'] === $product_id) {
            $cart->remove_cart_item($cart_key);
        }
    }

    if ($add) {
        // Wybrana opcja musi być jedną z oferowanych na stronie (wyróżniony, dostępny produkt i jego wariant)
        $chosen = null;
        $key = xrun_zapisy_addon_key($variation_id, $posted_attributes);
        if ($product->get_status() === 'publish' && $product->is_featured() && $product->is_purchasable()) {
            foreach (xrun_zapisy_addon_options($product) as $option) {
                if ($option['key'] === $key && $option['in_stock']) {
                    $chosen = $option;
                    break;
                }
            }
        }

        add_filter('wapf/skip_cart_validation', '__return_true');
        if (!$chosen || !$cart->add_to_cart($product_id, 1, $chosen['variation_id'], $chosen['attributes'])) {
            $errors[] = $product->get_name();
        }
        remove_filter('wapf/skip_cart_validation', '__return_true');
    }

    foreach (wc_get_notices('error') as $notice) {
        $errors[] = wp_strip_all_tags(is_array($notice) ? $notice['notice'] : $notice);
    }
    wc_clear_notices();

    wp_send_json_success([
        'mode' => xrun_zapisy_cart_mode(),
        'errors' => array_values(array_unique($errors)),
        'billing' => xrun_zapisy_billing_html(),
    ]);
});

/**
 * Ceny i rabaty z koszyka. Osobne żądanie (świeże wczytanie koszyka z sesji), bo rabaty Woo Discount Rules
 * w żądaniu, które właśnie dodawało pozycje, nie zawsze są jeszcze policzone dla pełnego koszyka.
 */
add_action('wc_ajax_xrun_zapisy_summary', function () {
    if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['security'] ?? '')), 'xrun_zapisy')) {
        wp_send_json_error(['message' => __('Sesja wygasła. Odśwież stronę.', 'xrun')], 403);
    }

    $GLOBALS['xrun_zapisy_sync'] = true;

    wp_send_json_success(['summary' => xrun_zapisy_cart_summary()]);
});

/**
 * Dane dziecka przesłane w formularzu zamówienia.
 */
function xrun_zapisy_posted_kid(string $row_id): array
{
    $raw = isset($_POST['xrun_kid'][$row_id]) && is_array($_POST['xrun_kid'][$row_id])
        ? wp_unslash($_POST['xrun_kid'][$row_id])
        : [];

    $text = function (string $key) use ($raw) {
        return isset($raw[$key]) && is_scalar($raw[$key]) ? sanitize_text_field((string) $raw[$key]) : '';
    };

    $birth = $text('birth_date');
    $birth_date = DateTime::createFromFormat('!Y-m-d', $birth);
    $valid_birth = $birth_date instanceof DateTime
        && $birth_date->format('Y-m-d') === $birth
        && $birth_date <= new DateTime('today')
        && (int) $birth_date->format('Y') >= 1900;

    return [
        'first_name' => $text('first_name'),
        'last_name' => $text('last_name'),
        // custom_update_order() oczekuje daty w formacie DD-MM-YYYY (jak z pola daty APF)
        'birth_date' => $valid_birth ? $birth_date->format('d-m-Y') : '',
        'club' => $text('club'),
        'city' => $text('city'),
        'country' => $text('country'),
        'sex' => ['kobieta' => 'Kobieta', 'mezczyzna' => 'Mężczyzna'][$text('sex')] ?? '',
        'meal' => ['miesny' => 'Mięsny', 'wegetarianski' => 'Wegetariański'][$text('meal')] ?? '',
    ];
}

add_action('woocommerce_after_checkout_validation', function ($data, $errors) {
    if (!WC()->cart) {
        return;
    }

    $counters = [];
    foreach (WC()->cart->get_cart() as $item) {
        if (empty($item['xrun_zk_id'])) {
            continue;
        }

        $product_id = (int) $item['product_id'];
        $counters[$product_id] = ($counters[$product_id] ?? 0) + 1;
        $kid = xrun_zapisy_posted_kid($item['xrun_zk_id']);
        $label = sprintf('%s, %s %d', get_the_title($product_id), __('dziecko', 'xrun'), $counters[$product_id]);

        if ($kid['first_name'] === '' || $kid['last_name'] === '') {
            $errors->add('xrun_kid_name', sprintf(__('%s: podaj imię i nazwisko dziecka.', 'xrun'), $label));
        }
        if ($kid['birth_date'] === '') {
            $errors->add('xrun_kid_birth', sprintf(__('%s: podaj poprawną datę urodzenia dziecka.', 'xrun'), $label));
        }
        if ($kid['sex'] === '') {
            $errors->add('xrun_kid_sex', sprintf(__('%s: wybierz płeć dziecka.', 'xrun'), $label));
        }
        if ($kid['city'] === '') {
            $errors->add('xrun_kid_city', sprintf(__('%s: podaj miejscowość dziecka.', 'xrun'), $label));
        }
    }
}, 10, 2);

/**
 * Dane dziecka trafiają do pozycji zamówienia pod tymi samymi nazwami, co pola APF
 * (custom_update_order() odczytuje je po nazwie przez searchForKeyValue()).
 */
add_action('woocommerce_checkout_create_order_line_item', function ($item, $cart_item_key, $values) {
    if (empty($values['xrun_zk_id'])) {
        return;
    }

    $kid = xrun_zapisy_posted_kid($values['xrun_zk_id']);
    $meta = [
        'Imię dziecka' => $kid['first_name'],
        'Nazwisko dziecka' => $kid['last_name'],
        'Data urodzenia' => $kid['birth_date'],
        'Klub' => $kid['club'],
        'Miejscowość' => $kid['city'],
        'Kraj' => $kid['country'],
        'Płeć' => $kid['sex'],
        'Posiłek' => $kid['meal'],
    ];

    foreach ($meta as $key => $value) {
        if ($value !== '') {
            $item->add_meta_data($key, $value);
        }
    }
}, 10, 3);
