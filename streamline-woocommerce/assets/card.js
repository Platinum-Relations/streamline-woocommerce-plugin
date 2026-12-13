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

	function sdk() {
		return window.Streamline && typeof window.Streamline.cardForm === 'function' ? window.Streamline : null;
	}

	function chosen() {
		return $('input[name="payment_method"]:checked').val() === GATEWAY;
	}

	function tokenField() {
		return $('input[name="streamline_card_token"]');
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

	$(document.body).on('updated_checkout payment_method_selected', function () {
		mount(false);
	});

	// A try that sent a token spent it: the next one needs a fresh frame.
	$(document.body).on('checkout_error', function () {
		if (spent) {
			mount(true);
		}
	});

	$(function () {
		mount(false);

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
