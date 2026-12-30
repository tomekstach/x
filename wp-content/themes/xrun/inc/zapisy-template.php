<?php

/**
 * Szablon strony zapisów (jedna strona zamiast kroków).
 *
 * @var array  $runs      Biegi z dystansami (xrun_zapisy_get_runs()).
 * @var array  $selection Biegi już dodane do koszyka (xrun_zapisy_cart_selection()).
 * @var string $mode      Tryb pól zawodnika (adult|kids).
 *
 * @package XRUN
 */

defined('ABSPATH') || exit;

$runs_count = count($runs);
$separator = '<img class="checkout-step-separator" src="/wp-content/uploads/2024/11/checkout-separator.png" alt="" />';
$intro = apply_filters(
    'xrun_zapisy_intro',
    __('Zaznacz bieg – pod nim od razu pojawią się dostępne dystanse. Od 3 biegów na jednym dystansie (Intro, Classic, Long albo Kids) rabat karnetu nalicza się sam.', 'xrun')
);
$refund_note = apply_filters('xrun_zapisy_refund_note', '');

// Nagłówek "Wybrałeś biegi" z miniaturami (functions.php) nie jest tu potrzebny - mamy własne podsumowanie
remove_action('woocommerce_checkout_before_order_review', 'custom_before_order_review_heading', 10);
?>
<div class="xrun-zapisy" id="xrun-zapisy" data-mode="<?php echo esc_attr($mode); ?>">

    <div class="checkout-steps xrun-zapisy__steps">
        <a class="checkout-step active" href="#xrun-runs" data-target="xrun-runs">
            <button type="button" tabindex="-1">1</button>
            <span><?php esc_html_e('wybierz bieg i dystans', 'xrun'); ?></span>
        </a>
        <?php echo $separator; ?>
        <a class="checkout-step" href="#xrun-billing" data-target="xrun-billing">
            <button type="button" tabindex="-1">2</button>
            <span><?php esc_html_e('dane zawodnika', 'xrun'); ?></span>
        </a>
        <?php echo $separator; ?>
        <a class="checkout-step" href="#xrun-summary" data-target="xrun-summary">
            <button type="button" tabindex="-1">3</button>
            <span><?php esc_html_e('podsumowanie', 'xrun'); ?></span>
        </a>
    </div>

    <?php if ($intro !== '') : ?>
        <p class="xrun-zapisy__intro"><?php echo esc_html($intro); ?></p>
    <?php endif; ?>

    <div class="xrun-zapisy__notices" role="alert" aria-live="polite"></div>

    <form name="checkout" method="post" class="checkout woocommerce-checkout xrun-zapisy__form" action="<?php echo esc_url(wc_get_checkout_url()); ?>" enctype="multipart/form-data" novalidate>
        <input type="hidden" name="xrun_zapisy" value="1" />

        <div class="xrun-zapisy__layout">
            <div class="xrun-zapisy__main">

                <section class="xrun-section xrun-section--runs" id="xrun-runs">
                    <header class="xrun-section__head">
                        <h2><span class="xrun-section__num">1</span> <?php esc_html_e('Wybierz bieg i dystans', 'xrun'); ?></h2>
                        <p class="xrun-section__counter" aria-live="polite"></p>
                    </header>

                    <?php if (empty($runs)) : ?>
                        <p class="xrun-zapisy__empty"><?php esc_html_e('Aktualnie nie ma biegów dostępnych do zapisów.', 'xrun'); ?></p>
                        <?php if (current_user_can('manage_options') && !empty($GLOBALS['xrun_zapisy_debug'])) : ?>
                            <pre class="xrun-zapisy__debug"><?php echo esc_html('Diagnostyka (widoczna tylko dla administratora): ' . wp_json_encode($GLOBALS['xrun_zapisy_debug'], JSON_UNESCAPED_UNICODE)); ?></pre>
                        <?php endif; ?>
                    <?php endif; ?>

                    <div class="xrun-runs">
                        <?php foreach ($runs as $index => $run) :
                            $product_id = (int) $run['product_id'];
                            $selected = $selection[$product_id] ?? [];
                            $selected_kids = [];
                            $selected_price = 0.0;
                            foreach ($run['distances'] as $distance) {
                                $variation_id = $distance['variation_id'];
                                if (isset($selected[$variation_id])) {
                                    $selected_price += $distance['price'] * max(1, count($selected[$variation_id]['kids']));
                                    if ($distance['is_kids']) {
                                        $selected_kids = $selected[$variation_id]['kids'];
                                    }
                                }
                            }
                            $is_checked = !empty($selected) || $product_id === $preselect;
                        ?>
                            <div class="xrun-run<?php echo $is_checked ? ' is-checked' : ''; ?>" data-product="<?php echo esc_attr($product_id); ?>" data-name="<?php echo esc_attr($run['name']); ?>" data-min-price="<?php echo esc_attr($run['min_price']); ?>">
                                <label class="xrun-run__head">
                                    <input type="checkbox" class="xrun-run__check" name="xrun_run[]" value="<?php echo esc_attr($product_id); ?>" <?php checked($is_checked); ?> />
                                    <span class="xrun-run__box" aria-hidden="true"></span>
                                    <span class="xrun-run__no"><?php echo esc_html(str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT)); ?></span>
                                    <span class="xrun-run__title">
                                        <strong><?php echo esc_html($run['name']); ?></strong>
                                        <?php if ($run['meta'] !== '') : ?>
                                            <small><?php echo esc_html($run['meta']); ?></small>
                                        <?php endif; ?>
                                    </span>
                                    <span class="xrun-run__price">
                                        <?php
                                        if ($selected) {
                                            echo esc_html(xrun_zapisy_money($selected_price));
                                        } else {
                                            echo esc_html(__('od', 'xrun') . ' ' . xrun_zapisy_money($run['min_price']));
                                        }
                                        ?>
                                    </span>
                                </label>

                                <div class="xrun-run__body" <?php echo $is_checked ? '' : 'hidden'; ?>>
                                    <p class="xrun-run__label"><?php echo esc_html(sprintf(__('Wybierz dystanse – %s', 'xrun'), $run['name'])); ?></p>
                                    <p class="xrun-run__hint"><?php esc_html_e('Możesz wybrać jeden zwykły dystans oraz Kids i Vertical, jeśli są dostępne.', 'xrun'); ?></p>

                                    <div class="xrun-distances" role="group" aria-label="<?php echo esc_attr(sprintf(__('Dystanse – %s', 'xrun'), $run['name'])); ?>">
                                        <?php foreach ($run['distances'] as $distance) : ?>
                                            <label class="xrun-distance<?php echo $distance['in_stock'] ? '' : ' is-disabled'; ?>">
                                                <input
                                                    type="checkbox"
                                                    name="xrun_distance[<?php echo esc_attr($product_id); ?>][]"
                                                    value="<?php echo esc_attr($distance['variation_id']); ?>"
                                                    data-price="<?php echo esc_attr($distance['price']); ?>"
                                                    data-regular-price="<?php echo esc_attr($distance['regular_price']); ?>"
                                                    data-label="<?php echo esc_attr($distance['label']); ?>"
                                                    data-kids="<?php echo $distance['is_kids'] ? '1' : '0'; ?>"
                                                    data-group="<?php echo esc_attr(xrun_distance_variation_group($distance['variation_id'])); ?>"
                                                    <?php checked(isset($selected[$distance['variation_id']])); ?>
                                                    <?php disabled(!$distance['in_stock']); ?> />
                                                <span class="xrun-distance__name"><?php echo esc_html($distance['label']); ?></span>
                                                <?php if ($distance['details'] !== '') : ?>
                                                    <span class="xrun-distance__meta"><?php echo esc_html($distance['details']); ?></span>
                                                <?php endif; ?>
                                                <span class="xrun-distance__price">
                                                    <?php if ($distance['in_stock']) : ?>
                                                        <?php echo esc_html(xrun_zapisy_money($distance['price'])); ?>
                                                    <?php else : ?>
                                                        <?php esc_html_e('brak miejsc', 'xrun'); ?>
                                                    <?php endif; ?>
                                                </span>
                                            </label>
                                        <?php endforeach; ?>
                                    </div>

                                    <div class="xrun-kids" <?php echo !empty($selected_kids) ? '' : 'hidden'; ?>>
                                        <p class="xrun-kids__title"><?php echo esc_html(sprintf(__('Dane dzieci – %s', 'xrun'), $run['name'])); ?></p>
                                        <div class="xrun-kids__list">
                                            <?php
                                            foreach ($selected_kids as $kid_id) {
                                                echo xrun_zapisy_kid_row_html($kid_id); // phpcs:ignore WordPress.Security.EscapeOutput
                                            }
                                            ?>
                                        </div>
                                        <button type="button" class="xrun-kids__add"><?php esc_html_e('+ Dodaj kolejne dziecko', 'xrun'); ?></button>
                                    </div>

                                    <p class="xrun-run__hint xrun-run__hint--missing" <?php echo $selected ? 'hidden' : ''; ?>>
                                        <?php esc_html_e('Wybierz dystans, aby dodać ten bieg do koszyka.', 'xrun'); ?>
                                    </p>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <?php if ($runs_count > 1) : ?>
                        <button type="button" class="xrun-runs__toggle" data-total="<?php echo esc_attr($runs_count); ?>">
                            <?php echo esc_html(sprintf(__('Zaznacz wszystkie %d biegów', 'xrun'), $runs_count)); ?>
                        </button>
                    <?php endif; ?>
                </section>

                <?php if (!empty($addons)) : ?>
                    <section class="xrun-section xrun-section--addons" id="xrun-addons">
                        <header class="xrun-section__head">
                            <h2>
                                <span class="xrun-section__num">+</span> <?php esc_html_e('Dodaj do zapisu', 'xrun'); ?>
                                <?php $addons_badge = apply_filters('xrun_zapisy_addons_badge', __('Nowe', 'xrun')); ?>
                                <?php if ($addons_badge !== '') : ?>
                                    <span class="xrun-section__badge"><?php echo esc_html($addons_badge); ?></span>
                                <?php endif; ?>
                            </h2>
                        </header>
                        <p class="xrun-addons__intro"><?php echo esc_html(apply_filters('xrun_zapisy_addons_intro', __('Dodatki trafiają do tego samego koszyka i płatności. Odbierzesz je z pakietem startowym albo wybierzesz przesyłkę.', 'xrun'))); ?></p>

                        <div class="xrun-addons">
                            <?php foreach ($addons as $addon) :
                                $default_found = false;
                                foreach ($addon['options'] as $option) {
                                    $default_found = $default_found || ($option['default'] && $option['in_stock']);
                                }
                                $first_free = true;
                            ?>
                                <div class="xrun-addon" data-product="<?php echo esc_attr($addon['product_id']); ?>">
                                    <div class="xrun-addon__photo"><?php echo $addon['image']; // phpcs:ignore WordPress.Security.EscapeOutput ?></div>
                                    <div class="xrun-addon__info">
                                        <strong class="xrun-addon__name"><?php echo esc_html($addon['name']); ?></strong>
                                        <span class="xrun-addon__price"></span>

                                        <?php if ($addon['variable']) : ?>
                                            <div class="xrun-addon__options" role="radiogroup">
                                                <?php foreach ($addon['options'] as $option) :
                                                    $checked = $option['in_stock'] && ($default_found ? $option['default'] : $first_free);
                                                    if ($checked) {
                                                        $first_free = false;
                                                        $default_found = true;
                                                    }
                                                ?>
                                                    <label class="xrun-addon__opt<?php echo $option['in_stock'] ? '' : ' is-disabled'; ?>">
                                                        <input
                                                            type="radio"
                                                            name="xrun_addon[<?php echo esc_attr($addon['product_id']); ?>]"
                                                            value="<?php echo esc_attr($option['key']); ?>"
                                                            data-variation="<?php echo esc_attr($option['variation_id']); ?>"
                                                            data-attributes="<?php echo esc_attr(wp_json_encode($option['attributes'])); ?>"
                                                            data-price="<?php echo esc_attr($option['price']); ?>"
                                                            data-regular-price="<?php echo esc_attr($option['regular_price']); ?>"
                                                            <?php checked($checked); ?>
                                                            <?php disabled(!$option['in_stock']); ?> />
                                                        <span><?php echo esc_html($option['label']); ?></span>
                                                    </label>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php else : ?>
                                            <input type="hidden" class="xrun-addon__single" value="0" data-variation="0" data-attributes="{}" data-price="<?php echo esc_attr($addon['options'][0]['price']); ?>" data-regular-price="<?php echo esc_attr($addon['options'][0]['regular_price']); ?>" />
                                        <?php endif; ?>
                                    </div>
                                    <button type="button" class="xrun-addon__btn"><?php esc_html_e('Dodaj do zapisu', 'xrun'); ?></button>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </section>
                <?php endif; ?>

                <section class="xrun-section xrun-section--billing" id="xrun-billing">
                    <header class="xrun-section__head">
                        <h2><span class="xrun-section__num">2</span> <?php esc_html_e('Dane zawodnika', 'xrun'); ?></h2>
                    </header>
                    <?php do_action('woocommerce_checkout_before_customer_details'); ?>
                    <div class="xrun-billing" id="xrun-billing-fields">
                        <?php do_action('woocommerce_checkout_billing'); ?>
                    </div>
                    <?php do_action('woocommerce_checkout_after_customer_details'); ?>
                </section>

            </div>

            <aside class="xrun-summary" id="xrun-summary">
                <h2><span class="xrun-section__num">3</span> <?php esc_html_e('Podsumowanie', 'xrun'); ?></h2>

                <ul class="xrun-summary__list" aria-live="polite"></ul>

                <?php if (function_exists('wc_coupons_enabled') && wc_coupons_enabled()) : ?>
                    <?php /* Poza #order_review (WooCommerce go podmienia) i bez <form> (jesteśmy wewnątrz formularza zamówienia) */ ?>
                    <div class="xrun-coupon">
                        <label class="xrun-coupon__label" for="xrun-coupon-code"><?php esc_html_e('Masz kod rabatowy?', 'xrun'); ?></label>
                        <div class="xrun-coupon__row">
                            <input type="text" id="xrun-coupon-code" class="xrun-coupon__input" autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="<?php esc_attr_e('Kod rabatowy', 'xrun'); ?>" />
                            <button type="button" class="xrun-coupon__apply"><?php esc_html_e('Zastosuj', 'xrun'); ?></button>
                        </div>
                        <div class="xrun-coupon__msg" role="status" aria-live="polite"></div>
                    </div>
                <?php endif; ?>

                <div id="order_review" class="woocommerce-checkout-review-order xrun-summary__review">
                    <?php
                    do_action('woocommerce_checkout_before_order_review');
                    woocommerce_order_review();
                    woocommerce_checkout_payment();
                    do_action('woocommerce_checkout_after_order_review');
                    ?>
                </div>

                <?php if ($refund_note !== '') : ?>
                    <p class="xrun-summary__note"><?php echo wp_kses_post($refund_note); ?></p>
                <?php endif; ?>
            </aside>
        </div>
    </form>

    <template id="xrun-kid-template"><?php echo xrun_zapisy_kid_row_html('__ID__'); // phpcs:ignore WordPress.Security.EscapeOutput ?></template>
</div>
