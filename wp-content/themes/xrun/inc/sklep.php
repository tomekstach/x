<?php

/**
 * Koszyk i zamówienie produktów ze sklepu - dopasowanie do wyglądu strony Zapisów.
 *
 * Styl ładuje się tylko na stronie koszyka i zamówienia (poza stroną /zapisy/) i dotyczy wyłącznie tych stron.
 * Wyłączenie: add_filter('xrun_shop_style', '__return_false');
 *
 * @package XRUN
 */

defined('ABSPATH') || exit;

function xrun_shop_style_enabled(): bool
{
    if (!apply_filters('xrun_shop_style', true) || !function_exists('is_cart')) {
        return false;
    }

    if (function_exists('xrun_zapisy_is_page') && xrun_zapisy_is_page()) {
        return false;
    }

    return is_cart() || is_checkout();
}

/**
 * Czy w koszyku jest choć jeden bieg (wtedy dane podajemy jako zawodnik, a nie jako zamawiający).
 */
function xrun_shop_cart_has_runs(): bool
{
    if (!function_exists('WC') || !WC()->cart) {
        return false;
    }

    foreach (WC()->cart->get_cart() as $item) {
        if (function_exists('xrun_zapisy_is_run_product') && xrun_zapisy_is_run_product($item['product_id'])) {
            return true;
        }
    }

    return false;
}

add_filter('body_class', function ($classes) {
    if (xrun_shop_style_enabled()) {
        $classes[] = 'xrun-shop';
    }

    return $classes;
});

add_action('wp_enqueue_scripts', function () {
    if (!xrun_shop_style_enabled()) {
        return;
    }

    $path = get_stylesheet_directory() . '/assets/sklep.css';
    wp_enqueue_style('xrun-sklep', get_stylesheet_directory_uri() . '/assets/sklep.css', ['xrun-theme-css'], filemtime($path));

    if (is_checkout()) {
        $js = get_stylesheet_directory() . '/assets/sklep.js';
        wp_enqueue_script('xrun-sklep', get_stylesheet_directory_uri() . '/assets/sklep.js', ['jquery'], filemtime($js), true);
    }
}, 20);

/**
 * Zamówienie samych produktów ze sklepu: krok z danymi to "Dane zamawiającego" (a nie "Dane zawodnika").
 */
add_filter('wpmc_modify_steps', function (array $steps): array {
    if (isset($steps['billing']) && !xrun_shop_cart_has_runs()) {
        $steps['billing']['title'] = __('Dane zamawiającego', 'xrun');
    }

    return $steps;
}, 20);

/**
 * Nagłówek nad polami ("Rozliczenia i wysyłka") w zamówieniu sklepu to również "Dane zamawiającego".
 */
add_filter('gettext', function ($translation, $text, $domain) {
    if (
        $domain === 'woocommerce'
        && in_array($text, ['Billing &amp; Shipping', 'Billing details'], true)
        && xrun_shop_style_enabled()
        && !xrun_shop_cart_has_runs()
    ) {
        return __('Dane zamawiającego', 'xrun');
    }

    return $translation;
}, 10, 3);
