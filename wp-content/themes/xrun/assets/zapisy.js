/* global xrunZapisy, jQuery */
(function ($) {
	'use strict';

	var cfg = window.xrunZapisy;
	var $root = $('#xrun-zapisy');

	if (!cfg || !$root.length) {
		return;
	}

	var $form = $root.find('form.checkout');
	var $runs = $root.find('.xrun-run');
	var $notices = $root.find('.xrun-zapisy__notices');
	var $summaryList = $root.find('.xrun-summary__list');
	var $counter = $root.find('.xrun-section__counter');
	var $toggleAll = $root.find('.xrun-runs__toggle');
	var $addons = $root.find('.xrun-addon');
	var kidTemplate = $root.find('#xrun-kid-template').html();
	var mode = cfg.mode;
	var summary = cfg.summary || null;
	var summarySignature = null;
	var pendingRemove = '';
	var syncTimer = null;
	var chain = $.Deferred().resolve();
	var dirty = false;
	var inflight = 0;
	var resubmitting = false;

	function format(template) {
		var args = Array.prototype.slice.call(arguments, 1);
		var index = 0;

		return template.replace(/%(\d+\$)?[ds]/g, function (match, position) {
			var value = position ? args[parseInt(position, 10) - 1] : args[index++];

			return value;
		});
	}

	function money(value) {
		return value.toLocaleString('pl-PL', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + '\u00a0' + cfg.currency;
	}

	function runState($run) {
		var $distance = $run.find('.xrun-distance input:checked');
		var state = {
			$run: $run,
			productId: parseInt($run.data('product'), 10),
			name: String($run.data('name')),
			minPrice: parseFloat($run.data('min-price')) || 0,
			checked: $run.find('.xrun-run__check').prop('checked'),
			variationId: 0,
			label: '',
			price: 0,
			isKids: false,
			kids: []
		};

		if ($distance.length) {
			state.variationId = parseInt($distance.val(), 10);
			state.label = String($distance.data('label'));
			state.price = parseFloat($distance.data('price')) || 0;
			state.isKids = String($distance.data('kids')) === '1';
		}

		if (state.isKids) {
			$run.find('.xrun-kid').each(function () {
				state.kids.push(String($(this).data('id')));
			});
		}

		return state;
	}

	function newKidId() {
		return 'k' + Math.random().toString(36).slice(2, 10);
	}

	function addKid($run) {
		var $list = $run.find('.xrun-kids__list');

		$list.append(kidTemplate.replace(/__ID__/g, newKidId()));
		numberKids($run);
	}

	function numberKids($run) {
		$run.find('.xrun-kid').each(function (index) {
			$(this).find('.xrun-kid__no').text(index + 1);
		});
	}

	// Ceny i rabaty z koszyka są aktualne tylko wtedy, gdy dotyczą bieżącego wyboru
	function signature() {
		return JSON.stringify(payload());
	}

	function setPrice($el, paid, base) {
		$el.text(money(paid));

		if (base > paid) {
			$('<s class="xrun-was">').text(money(base)).prependTo($el);
		}
	}

	// Produkty ze sklepu ("Dodaj do zapisu"): stan kart wynika z koszyka (summary.others) i aktualnie wybranego wariantu
	function refreshAddons() {
		$addons.each(function () {
			var $addon = $(this);
			var productId = parseInt($addon.data('product'), 10);
			var $selected = $addon.find('.xrun-addon__options input:checked');
			var $source = $selected.length ? $selected : $addon.find('.xrun-addon__single');
			var selectedId = String($source.val());
			var cartId = '';
			var $price = $addon.find('.xrun-addon__price');
			var price = parseFloat($source.data('price')) || 0;
			var regular = parseFloat($source.data('regular-price')) || 0;
			var label;

			$.each((summary && summary.others) || [], function (index, other) {
				if (other.product_id === productId) {
					cartId = String(other.variant);
				}
			});

			$addon.attr('data-cart', cartId).toggleClass('is-added', cartId !== '');

			$price.text(money(price));
			if (regular > price) {
				$('<s class="xrun-was">').text(money(regular)).appendTo($price);
			}

			if ($addon.hasClass('is-busy')) {
				label = cfg.i18n.addonBusy;
			} else if (cartId === '') {
				label = cfg.i18n.addonAdd;
			} else {
				label = cartId === selectedId ? cfg.i18n.addonRemove : cfg.i18n.addonAdded;
			}

			$addon.find('.xrun-addon__btn').text(label).prop('disabled', $addon.hasClass('is-busy'));
		});
	}

	function refresh() {
		var selected = 0;
		var withDistance = 0;
		var lines = [];
		var fresh;

		$runs.each(function () {
			var $run = $(this);
			var state = runState($run);

			if (state.checked && state.isKids && !$run.find('.xrun-kid').length) {
				addKid($run);
			}
		});

		fresh = !!summary && summarySignature === signature();

		$runs.each(function () {
			var $run = $(this);
			var state = runState($run);
			var $kids = $run.find('.xrun-kids');
			var server = fresh && summary.lines ? summary.lines[state.productId] : null;
			var paid;
			var base;

			$run.toggleClass('is-checked', state.checked);
			$run.find('.xrun-run__body').prop('hidden', !state.checked);
			$run.find('.xrun-run__hint').prop('hidden', !state.checked || !!state.variationId);
			$kids.prop('hidden', !(state.checked && state.isKids));

			if (state.checked && state.variationId) {
				base = state.price * Math.max(1, state.kids.length);
				paid = server ? server.paid : base;
				setPrice($run.find('.xrun-run__price'), paid, server ? Math.max(base, server.base) : base);
			} else {
				$run.find('.xrun-run__price').text(cfg.i18n.from + ' ' + money(state.minPrice));
			}

			if (!state.checked) {
				return;
			}

			selected++;

			if (state.variationId) {
				withDistance++;
				lines.push({ name: state.name, detail: state.label + (state.isKids ? ' · ' + format(cfg.i18n.children, state.kids.length) : ''), paid: paid, base: server ? Math.max(base, server.base) : paid });
			} else {
				lines.push({ name: state.name, detail: cfg.i18n.chooseDistance, pending: true });
			}
		});

		$counter.text(format(cfg.i18n.selected, selected, withDistance));

		$summaryList.empty();
		$.each(lines, function (index, line) {
			var $item = $('<li>').toggleClass('is-pending', !!line.pending);
			var $price = $('<b class="xrun-summary__price">');

			$('<span class="xrun-summary__name">').text(line.name).appendTo($item);
			if (line.pending) {
				$price.text('–');
			} else {
				setPrice($price, line.paid, line.base);
			}
			$price.appendTo($item);
			$('<small class="xrun-summary__detail">').text(line.detail).appendTo($item);
			$summaryList.append($item);
		});

		// Produkty ze sklepu z koszyka (ceny i lista pochodzą z serwera, nie zależą od wyboru biegów)
		if (summary && summary.others) {
			$.each(summary.others, function (index, other) {
				var $item = $('<li class="xrun-summary__other">');

				$('<span class="xrun-summary__name">').text(other.name).appendTo($item);
				$('<b class="xrun-summary__price">').text(money(other.price)).appendTo($item);
				$('<button type="button" class="xrun-summary__remove">').attr({ 'data-key': other.key, 'aria-label': cfg.i18n.remove }).text('\u00d7').appendTo($item);
				if (other.detail) {
					$('<small class="xrun-summary__detail">').text(other.detail).appendTo($item);
				}
				$summaryList.append($item);
			});
		}

		if (fresh) {
			$.each(summary.discounts || [], function (index, discount) {
				var $item = $('<li class="xrun-summary__discount">');

				$('<span class="xrun-summary__name">').text(discount.label).appendTo($item);
				$('<b class="xrun-summary__price">').text('\u2212' + money(discount.amount)).appendTo($item);
				$summaryList.append($item);
			});
		}

		if ($toggleAll.length) {
			$toggleAll.text(selected === $runs.length ? cfg.i18n.clearAll : format(cfg.i18n.selectAll, $toggleAll.data('total')));
		}

		refreshAddons();
	}

	function showNotice(messages) {
		var $list = $('<ul class="woocommerce-error" role="alert">');

		$.each(messages, function (index, message) {
			$('<li>').text(message).appendTo($list);
		});

		$notices.empty().append($list);
		$('html, body').animate({ scrollTop: Math.max(0, $notices.offset().top - 120) }, 250);
	}

	function clearNotice() {
		$notices.empty();
	}

	function payload() {
		var items = [];

		$runs.each(function () {
			var state = runState($(this));

			if (state.checked && state.variationId) {
				items.push({ product_id: state.productId, variation_id: state.variationId, kids: state.kids });
			}
		});

		return items;
	}

	// Pola zawodnika zależą od zawartości koszyka, więc przy zmianie trybu podmieniamy je zachowując wpisane wartości
	function fieldNames($root) {
		var names = {};

		$root.find(':input[name]').each(function () {
			names[this.name] = true;
		});

		return Object.keys(names).sort().join('|');
	}

	function swapBilling(html) {
		var $wrap = $('#xrun-billing-fields');
		var saved = {};

		// Zestaw pól (np. data urodzenia, numer alarmowy, zgody) zależy od biegów w koszyku - bez zmiany zestawu nie ruszamy formularza
		if (fieldNames($('<div>').html(html)) === fieldNames($wrap)) {
			return;
		}

		$wrap.find(':input[name]').each(function () {
			if (this.type === 'radio' || this.type === 'checkbox') {
				if (this.checked) {
					(saved[this.name] = saved[this.name] || []).push(this.value);
				}
			} else {
				saved[this.name] = [$(this).val()];
			}
		});

		$wrap.html(html);

		$wrap.find(':input[name]').each(function () {
			var value = saved[this.name];

			if (!value) {
				return;
			}

			if (this.type === 'radio' || this.type === 'checkbox') {
				this.checked = value.indexOf(this.value) !== -1;
			} else {
				$(this).val(value[0]);
			}
		});

		$(document.body).trigger('country_to_state_changed');
		$wrap.find(':input').first().trigger('change');
	}

	// Odświeżenie zamówienia WooCommerce zapisuje koszyk w sesji - nie wolno go nakładać na kolejną synchronizację, więc czekamy na jego koniec
	function refreshCheckout() {
		var done = $.Deferred();
		var timer;

		function finish() {
			clearTimeout(timer);
			$(document.body).off('updated_checkout.xrunSync');
			// Licznik koszyka w nagłówku
			$(document.body).trigger('wc_fragment_refresh');
			done.resolve();
		}

		$(document.body).on('updated_checkout.xrunSync', finish);
		timer = setTimeout(finish, 8000);
		$(document.body).trigger('update_checkout');

		return done.promise();
	}

	// Ceny i rabaty z koszyka pobieramy osobnym żądaniem, żeby były policzone dla kompletnego koszyka
	function loadSummary(sent) {
		return $.ajax({
			url: cfg.summaryUrl,
			method: 'POST',
			dataType: 'json',
			data: { security: cfg.nonce }
		}).done(function (response) {
			if (response && response.success && response.data) {
				summary = response.data.summary;
				summarySignature = sent;
				refresh();
			}
		});
	}

	function handleResponse(response, sent) {
		var data = response && response.data;
		var done = $.Deferred();

		if (!response || !response.success || !data) {
			showNotice([(data && data.message) || cfg.i18n.error]);

			return done.resolve().promise();
		}

		if (data.errors && data.errors.length) {
			showNotice(data.errors);
		} else {
			clearNotice();
		}

		if (data.billing) {
			swapBilling(data.billing);
		}

		mode = data.mode;

		loadSummary(sent).always(function () {
			refreshCheckout().always(function () {
				done.resolve();
			});
		});

		return done.promise();
	}

	function doSync() {
		var sent = signature();
		var remove = pendingRemove;
		var done = $.Deferred();

		pendingRemove = '';
		dirty = false;
		inflight++;
		$root.addClass('is-syncing');

		$.ajax({
			url: cfg.ajaxUrl,
			method: 'POST',
			dataType: 'json',
			data: { security: cfg.nonce, mode: mode, items: sent, remove: remove }
		})
			.done(function (response) {
				handleResponse(response, sent).always(function () {
					done.resolve();
				});
			})
			.fail(function () {
				showNotice([cfg.i18n.error]);
				done.resolve();
			});

		return done.always(function () {
			inflight--;
			if (!inflight) {
				$root.removeClass('is-syncing');
			}
		}).promise();
	}

	function sync() {
		clearTimeout(syncTimer);
		chain = chain.then(doSync, doSync);

		return chain;
	}

	// Dodanie / zmiana wariantu / usunięcie produktu ze sklepu - w tej samej kolejce co synchronizacja biegów
	function addonRequest($addon, op, $source) {
		var done = $.Deferred();

		inflight++;
		$root.addClass('is-syncing');

		$.ajax({
			url: cfg.addonUrl,
			method: 'POST',
			dataType: 'json',
			data: { security: cfg.nonce, product_id: $addon.data('product'), variation_id: $source.attr('data-variation'), attributes: $source.attr('data-attributes'), op: op }
		})
			.done(function (response) {
				handleResponse(response, signature()).always(function () {
					done.resolve();
				});
			})
			.fail(function () {
				showNotice([cfg.i18n.error]);
				done.resolve();
			});

		return done.always(function () {
			inflight--;
			if (!inflight) {
				$root.removeClass('is-syncing');
			}
			$addon.removeClass('is-busy');
			refreshAddons();
		}).promise();
	}

	$root.on('click', '.xrun-addon__btn', function () {
		var $addon = $(this).closest('.xrun-addon');
		var $selected = $addon.find('.xrun-addon__options input:checked');
		var $source = $selected.length ? $selected : $addon.find('.xrun-addon__single');
		var op = $addon.attr('data-cart') === String($source.val()) ? 'remove' : 'add';
		var run = function () {
			return addonRequest($addon, op, $source);
		};

		$addon.addClass('is-busy');
		refreshAddons();
		chain = chain.then(run, run);
	});

	$root.on('change', '.xrun-addon__options input', refreshAddons);

	// Kod rabatowy: formularz kuponu WooCommerce nie może być zagnieżdżony w formularzu zamówienia, więc wysyłamy to samo żądanie (wc-ajax apply_coupon)
	var $coupon = $root.find('.xrun-coupon');
	var $couponInput = $coupon.find('.xrun-coupon__input');
	var $couponMsg = $coupon.find('.xrun-coupon__msg');

	function applyCoupon() {
		var code = $.trim($couponInput.val());
		var params = window.wc_checkout_params;

		if (!code || $coupon.hasClass('is-busy')) {
			return;
		}

		if (!params) {
			$couponMsg.addClass('is-error').text(cfg.i18n.error);

			return;
		}

		// Kupon działa na koszyku, więc najpierw musi się zapisać aktualny wybór biegów
		if (dirty) {
			sync();
		}

		$coupon.addClass('is-busy');
		$couponMsg.removeClass('is-error').empty();

		var run = function () {
			var done = $.Deferred();

			$.ajax({
				type: 'POST',
				url: params.wc_ajax_url.toString().replace('%%endpoint%%', 'apply_coupon'),
				dataType: 'html',
				data: {
					security: params.apply_coupon_nonce,
					coupon_code: code,
					billing_email: $form.find('input[name="billing_email"]').val()
				}
			})
				.done(function (response) {
					var html = response || '';
					var text = $('<div>').html(html).text().replace(/\s+/g, ' ').trim();
					var failed = html.indexOf('woocommerce-error') !== -1 || html.indexOf('is-error') !== -1;

					$couponMsg.toggleClass('is-error', failed).text(text);

					if (failed) {
						done.resolve();

						return;
					}

					$couponInput.val('');
					$(document.body).trigger('applied_coupon_in_checkout', [code]);
					refreshCheckout().always(function () {
						done.resolve();
					});
				})
				.fail(function () {
					$couponMsg.addClass('is-error').text(cfg.i18n.error);
					done.resolve();
				});

			return done.promise();
		};

		chain = chain.then(run, run).always(function () {
			$coupon.removeClass('is-busy');
		});
	}

	$coupon.on('click', '.xrun-coupon__apply', applyCoupon);
	$coupon.on('keydown', '.xrun-coupon__input', function (event) {
		if (event.key === 'Enter') {
			event.preventDefault();
			applyCoupon();
		}
	});
	$(document.body).on('removed_coupon_in_checkout', function () {
		$couponMsg.removeClass('is-error').empty();
	});

	function queueSync() {
		dirty = true;
		clearTimeout(syncTimer);
		syncTimer = setTimeout(sync, 350);
	}

	function validateSelection() {
		var missing = [];
		var any = false;

		$runs.each(function () {
			var state = runState($(this));

			if (!state.checked) {
				return;
			}

			if (state.variationId) {
				any = true;
			} else {
				missing.push(state.name);
			}
		});

		if (missing.length) {
			return format(cfg.i18n.missingDistance, missing.join(', '));
		}

		return any ? '' : cfg.i18n.noRuns;
	}

	$root.on('change', '.xrun-run__check, .xrun-distance input', function () {
		refresh();
		queueSync();
	});

	$root.on('change', 'input[name="billing_meal_opiekun"]', function () {
		$(document.body).trigger('update_checkout');
	});

	$root.on('click', '.xrun-summary__remove', function () {
		pendingRemove = String($(this).attr('data-key'));
		$(this).closest('li').addClass('is-removing');
		sync();
	});

	$root.on('click', '.xrun-kids__add', function () {
		var $run = $(this).closest('.xrun-run');

		addKid($run);
		refresh();
		queueSync();
	});

	$root.on('click', '.xrun-kid__remove', function () {
		var $run = $(this).closest('.xrun-run');

		$(this).closest('.xrun-kid').remove();
		numberKids($run);
		refresh();
		queueSync();
	});

	$toggleAll.on('click', function () {
		var all = $runs.find('.xrun-run__check:checked').length === $runs.length;

		$runs.find('.xrun-run__check').prop('checked', !all);
		refresh();
		queueSync();
	});

	// Czerwona obwódka pustych wymaganych pól dziecka (po opuszczeniu pola i przy próbie złożenia zamówienia)
	function markKidField($field) {
		$field.toggleClass('is-invalid', $.trim($field.find('input').val()) === '');
	}

	$root.on('blur change', '.xrun-field--required input', function () {
		markKidField($(this).closest('.xrun-field'));
	});

	$root.on('input', '.xrun-field--required input', function () {
		if ($.trim($(this).val()) !== '') {
			$(this).closest('.xrun-field').removeClass('is-invalid');
		}
	});

	// Przed złożeniem zamówienia wybór musi być kompletny i zapisany w koszyku
	$form.on('checkout_place_order', function () {
		var problem;

		$root.find('.xrun-field--required').each(function () {
			markKidField($(this));
		});

		if (resubmitting) {
			resubmitting = false;

			return true;
		}

		problem = validateSelection();
		if (problem) {
			showNotice([problem]);

			return false;
		}

		if (dirty || inflight) {
			// Synchronizacja kończy się odświeżeniem zamówienia, więc po niej można od razu wysłać formularz
			(dirty ? sync() : chain).always(function () {
				resubmitting = true;
				$form.trigger('submit');
			});

			return false;
		}

		return true;
	});

	// Aktywny krok w nagłówku zmienia się dopiero po kliknięciu (domyślnie aktywny jest krok 1)
	$root.on('click', '.checkout-step', function (event) {
		var $step = $(this);
		var target = document.getElementById($step.data('target'));

		$root.find('.checkout-step').removeClass('active');
		$step.addClass('active');

		if (target) {
			event.preventDefault();
			$('html, body').animate({ scrollTop: $(target).offset().top - 100 }, 250);
		}
	});

	$root.find('.xrun-kids__list').each(function () {
		numberKids($(this).closest('.xrun-run'));
	});
	summarySignature = summary ? signature() : null;
	refresh();
}(jQuery));
