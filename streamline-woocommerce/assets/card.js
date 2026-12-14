/**
 * Card (Streamline) at checkout and on the pay-for-order page.
 *
 * The card is typed into Datacap's frame, drawn by the Streamline script
 * (Streamline.cardForm). On Place order the frame gives a single-use token, which goes
 * into the hidden streamline_card_token field: the only card value this page posts.
 *
 * The frame gives one token per mount, so it is drawn again after any try that sent a
 * token. WooCommerce redraws the payment box whenever the order review refreshes, and the
 * frame is drawn again in the new box.
 *
 * Apple Pay (when offered, in a browser that can pay with it): express checkout at the top
 * of the page. Datacap's wallet client draws its button there and gives the same kind of
 * token. The name, email, phone and address Apple Pay shares fill the details the customer
 * has not typed, the token goes in the same field with streamline_card_wallet=apple_pay, and the
 * checkout is submitted. The Apple Pay sheet stays open until WooCommerce answers: it closes
 * as paid only when the order went through, and as "Payment not complete" otherwise, with
 * WooCommerce's message on the page.
 */
(function ($) {
	'use strict';

	var config = window.streamlineCard || {};
	var GATEWAY = config.gateway || 'streamline_card';

	/**
	 * Datacap's frame is cross-origin, so its height can't follow its content. The Streamline
	 * script gives the height for the form its datacapCardCss draws; the fallback is the same
	 * value for a script that predates it. In px, as the form is: a rem height follows the
	 * theme's root font size and can cut the form off.
	 */
	var FALLBACK_FRAME_HEIGHT = '160px';
	var form = null;
	var host = null;
	var spent = false;
	var busy = false;
	var askedServerFirst = false;
	var applePay = config.applePay || null;
	var walletScript = null;
	var wallet = null;
	var walletDrawing = false;
	var walletAmount = '';
	var walletPaying = false;

	function sdk() {
		return window.Streamline && typeof window.Streamline.cardForm === 'function' ? window.Streamline : null;
	}

	function chosen() {
		return $('input[name="payment_method"]:checked').val() === GATEWAY;
	}

	function tokenField() {
		return $('input[name="streamline_card_token"]');
	}

	function walletField() {
		return $('input[name="streamline_card_wallet"]');
	}

	function showError(message) {
		var box = $('.streamline-card-error');
		box.text(message || '');
		box.prop('hidden', !message);
		if (message && box.length && box[0].scrollIntoView) {
			box[0].scrollIntoView({ block: 'center', behavior: 'smooth' });
		}
	}

	/** The frame takes on the look of the checkout's own fields. Datacap's frame can't load web fonts. */
	function theme() {
		var field = document.querySelector('#billing_first_name') || document.querySelector('form.checkout input.input-text, #order_review input.input-text');
		var out = {};
		if (field) {
			var style = window.getComputedStyle(field);
			out.text = style.color;
			out.border = style.borderTopColor;
			out.radius = style.borderTopLeftRadius;
			if (style.backgroundColor && style.backgroundColor !== 'rgba(0, 0, 0, 0)' && style.backgroundColor !== 'transparent') {
				out.surface = style.backgroundColor;
			}
		}
		var button = document.getElementById('place_order');
		if (button) {
			out.accent = window.getComputedStyle(button).backgroundColor;
		}
		return out;
	}

	function mount(force) {
		var el = document.getElementById('streamline-card-frame');
		var api = sdk();
		if (!el || !api || (el === host && !force)) {
			return;
		}
		if (!form) {
			form = api.cardForm({ tokenKey: config.tokenKey, scriptUrl: config.scriptUrl, height: api.DATACAP_CARD_HEIGHT || FALLBACK_FRAME_HEIGHT });
		}
		host = el;
		spent = false;
		tokenField().val('');
		showError('');
		form.mount(el, { css: api.datacapCardCss(theme()) }).catch(function (error) {
			host = null;
			showError(error && error.message ? error.message : 'The card form could not be loaded. Please reload the page.');
		});
	}

	/**
	 * Required fields still empty: WooCommerce is asked first, so the customer fixes them
	 * without retyping the card. Once only.
	 */
	function missingRequired($form) {
		var missing = false;
		$form.find('.validate-required:visible').each(function () {
			var $input = $(this).find('input, select, textarea').filter(':visible').first();
			if (!$input.length) {
				return undefined;
			}
			var empty = $input.is(':checkbox') ? !$input.is(':checked') : String($input.val() || '').trim() === '';
			if (empty) {
				missing = true;
				return false;
			}
			return undefined;
		});
		return missing;
	}

	function release($form) {
		busy = false;
		$form.removeClass('processing');
		if ($.fn.unblock) {
			$form.unblock();
		}
	}

	function tokenizeThen($form, submit) {
		if (busy) {
			return;
		}
		if (!form || !host) {
			showError('The card form is still loading. Please wait a moment and try again.');
			release($form);
			return;
		}
		busy = true;
		showError('');
		form.tokenize().then(
			function (card) {
				tokenField().val(card.token);
				walletField().val('');
				spent = true;
				busy = false;
				submit();
			},
			function (error) {
				release($form);
				showError(error && error.message ? error.message : 'Your card details could not be read. Please check them and try again.');
			}
		);
	}

	/** Safari on Apple devices only; elsewhere Datacap's script is not even loaded. */
	function applePaySupported() {
		try {
			return !!window.ApplePaySession && typeof window.ApplePaySession.canMakePayments === 'function' && window.ApplePaySession.canMakePayments() === true;
		} catch (e) {
			return false;
		}
	}

	function loadWallet() {
		if (window.DatacapApplePay && typeof window.DatacapApplePay.init === 'function') {
			return Promise.resolve(window.DatacapApplePay);
		}
		if (!walletScript) {
			walletScript = new Promise(function (resolve, reject) {
				var script = document.createElement('script');
				script.src = applePay.scriptUrl;
				script.async = true;
				script.onload = function () {
					if (window.DatacapApplePay && typeof window.DatacapApplePay.init === 'function') {
						resolve(window.DatacapApplePay);
					} else {
						reject(new Error('Apple Pay is not available.'));
					}
				};
				script.onerror = function () {
					walletScript = null;
					reject(new Error('Apple Pay could not be loaded.'));
				};
				document.head.appendChild(script);
			});
		}
		return walletScript;
	}

	/** The order total the Apple Pay sheet shows, from the payment box WooCommerce redraws as the order changes. */
	function orderAmount() {
		return $('.streamline-apple-pay-amount').last().attr('data-amount') || '';
	}

	/**
	 * Draws the express Apple Pay button once, then keeps the amount its sheet shows equal to
	 * the order total. With no total to charge, the box is hidden.
	 */
	function mountApplePay() {
		if (!applePay || !applePaySupported()) {
			return;
		}
		var button = document.getElementById('apple-pay-button');
		var box = button ? $(button).closest('.streamline-express') : $();
		var amount = orderAmount();
		if (!button) {
			return;
		}
		if (!amount) {
			box.prop('hidden', true);
			return;
		}
		if (wallet) {
			if (amount !== walletAmount) {
				walletAmount = amount;
				if (typeof wallet.updateAmountValue === 'function') {
					wallet.updateAmountValue(amount);
				} else {
					wallet.subTotal = amount;
				}
			}
			box.prop('hidden', false);
			return;
		}
		if (walletDrawing) {
			walletAmount = amount; // Drawn with the latest total once the script has loaded.
			return;
		}
		walletDrawing = true;
		walletAmount = amount;
		loadWallet().then(
			function (client) {
				walletDrawing = false;
				wallet = client;
				button.innerHTML = '';
				wallet.init(payWithApplePay, config.tokenKey, applePay.merchantName, applePay.merchantId, walletAmount);
				box.prop('hidden', false);
			},
			function () {
				walletDrawing = false;
			}
		);
	}

	function walletFailure(response) {
		if (response && Array.isArray(response.Errors) && response.Errors.length) {
			return response.Errors.map(String).join(' ');
		}
		if (response && typeof response.Error === 'string' && response.Error) {
			return response.Error;
		}
		return 'Apple Pay could not read your card. Please try again, or pay by card.';
	}

	/** A value from the contact Datacap passes on, under either capitalisation. */
	function contactValue(customer, key) {
		var value = customer[key];
		if (value === undefined) {
			value = customer[key.charAt(0).toLowerCase() + key.slice(1)];
		}
		return value;
	}

	/** Sets a field without a change event; a select only to an option it offers. */
	function setField(input, value) {
		if (input.tagName === 'SELECT') {
			var match = Array.prototype.filter.call(input.options, function (option) {
				return option.value.toUpperCase() === value.toUpperCase();
			})[0];
			if (match) {
				input.value = match.value;
			}
			return;
		}
		input.value = value;
	}

	/**
	 * The contact Apple Pay shares fills what the customer has not typed. Name, email and
	 * phone are filled where empty. The address is one unit: when the street is empty, the
	 * street, city, state and ZIP all come from Apple Pay, since WooCommerce pre-selects the
	 * store's own state. Values are set without change events: a change would make
	 * WooCommerce redraw the payment box, and the token with it.
	 */
	function fillEmpty(customer) {
		var text = function (key) {
			var value = contactValue(customer, key);
			return typeof value === 'string' ? value.trim() : '';
		};
		var contact = { billing_first_name: text('FirstName'), billing_last_name: text('LastName'), billing_email: text('Email'), billing_phone: text('Phone') };
		Object.keys(contact).forEach(function (id) {
			var input = document.getElementById(id);
			if (input && contact[id] && !String(input.value || '').trim()) {
				setField(input, contact[id]);
			}
		});

		var lines = contactValue(customer, 'Address');
		lines = (Array.isArray(lines) ? lines : [lines]).filter(function (line) {
			return typeof line === 'string' && line.trim();
		}).map(function (line) {
			return line.trim();
		});
		var street = document.getElementById('billing_address_1');
		if (!street || !lines.length || String(street.value || '').trim()) {
			return;
		}
		var address = { billing_address_1: lines[0], billing_address_2: lines.slice(1).join(', '), billing_city: text('City'), billing_state: text('State'), billing_postcode: text('Zip') };
		Object.keys(address).forEach(function (id) {
			var input = document.getElementById(id);
			if (input && address[id]) {
				setField(input, address[id]);
			}
		});
	}

	/** Datacap's wallet callback: resolves (sheet closes as paid) only once WooCommerce took the order. */
	function payWithApplePay(response) {
		return new Promise(function (resolve, reject) {
			var token = response && typeof response.Token === 'string' ? response.Token : '';
			var $form = $('form.checkout');
			if (!token) {
				var failure = walletFailure(response);
				showError(failure);
				reject(failure);
				return;
			}
			if (walletPaying || busy || !$form.length || $form.hasClass('processing')) {
				reject('A payment is already being processed.');
				return;
			}
			walletPaying = true;
			fillEmpty(response.Customer || response.customer || {});
			$('input[name="payment_method"][value="' + GATEWAY + '"]').prop('checked', true);
			tokenField().val(token);
			walletField().val('apple_pay');
			showError('');

			function settle(paid) {
				$form.off('checkout_place_order_success', onSuccess);
				$(document.body).off('checkout_error', onError);
				walletPaying = false;
				if (paid) {
					resolve('Approved');
					return;
				}
				// The token went with that try; Apple Pay gives a new one next time.
				tokenField().val('');
				walletField().val('');
				reject('Payment not complete');
			}
			function onSuccess() {
				settle(true);
			}
			function onError() {
				settle(false);
			}
			$form.on('checkout_place_order_success', onSuccess);
			$(document.body).on('checkout_error', onError);
			$form.trigger('submit');
		});
	}

	$(document.body).on('updated_checkout payment_method_selected', function () {
		mount(false);
		mountApplePay();
	});

	// A try that sent a token spent it: the next one needs a fresh frame.
	$(document.body).on('checkout_error', function () {
		if (spent) {
			mount(true);
		}
	});

	$(function () {
		mount(false);
		mountApplePay();

		$('form.checkout').on('checkout_place_order_' + GATEWAY, function () {
			var $form = $(this);
			if (tokenField().val()) {
				return true;
			}
			if (!askedServerFirst && missingRequired($form)) {
				askedServerFirst = true;
				return true;
			}
			tokenizeThen($form, function () {
				$form.trigger('submit');
			});
			return false;
		});

		// Pay for order: a plain form post, which reloads the page with the result.
		$('form#order_review').on('submit', function (event) {
			if (!chosen() || tokenField().val()) {
				return true;
			}
			event.preventDefault();
			var formElement = this;
			tokenizeThen($(formElement), function () {
				formElement.submit();
			});
			return false;
		});
	});
})(jQuery);
