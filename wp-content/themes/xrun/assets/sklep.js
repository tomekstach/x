/* Zamówienie sklepu: kupon rabatowy trafia do panelu z podsumowaniem (wtyczka Multi-Step Checkout trzyma go poza krokami) */
(function ($) {
	'use strict';

	function moveCoupon() {
		var $coupon = $('#checkout_coupon');
		var $review = $('.wpmc-step-review').first();

		if (!$coupon.length || !$review.length || $review.find('#checkout_coupon').length) {
			return;
		}

		// Przed #order_review, który WooCommerce podmienia po każdej zmianie - sam kupon zostaje nietknięty
		$review.prepend($coupon);
	}

	$(moveCoupon);
	$(document.body).on('updated_checkout', moveCoupon);
}(jQuery));
