/**
 * WPForms DataLayer Integration
 *
 * 1. Invii AJAX: ascolta l'evento nativo di WPForms "wpformsAjaxSubmitSuccess" e pusha
 *    response.data.datalayer.
 * 2. Invii non-AJAX e redirect interni: se esiste il cookie con il token, recupera il payload
 *    (una sola volta) tramite admin-ajax e lo pusha. Funziona anche su pagine in cache.
 *
 * Ogni submissionId viene pushato una sola volta (anche tra più pagine della stessa sessione).
 */
(function () {
	'use strict';

	var cfg = window.wpformsDataLayerConfig || {};
	var COOKIE = cfg.cookie || 'wpfdl_pending';

	// Chiavi annidate da azzerare prima di ogni push: il modello dati di GTM unisce gli oggetti,
	// quindi senza reset un secondo invio erediterebbe i valori del primo.
	var RESET = {
		lead: undefined,
		user_data: undefined,
		meta_user_data: undefined,
		formFields: undefined,
		formFieldsById: undefined,
		value: undefined,
		currency: undefined,
		entryId: undefined,
		stepNumber: undefined,
		stepName: undefined,
		stepTotal: undefined
	};

	var pushed = {};

	function alreadyPushed(id) {
		if (pushed[id]) {
			return true;
		}
		try {
			return window.sessionStorage.getItem('wpfdl_' + id) === '1';
		} catch (e) {
			return false;
		}
	}

	function markPushed(id) {
		pushed[id] = true;
		try {
			window.sessionStorage.setItem('wpfdl_' + id, '1');
		} catch (e) {}
	}

	function push(payload, debug) {
		if (!payload || typeof payload !== 'object' || !payload.event) {
			return;
		}
		var id = payload.submissionId;
		if (id) {
			if (alreadyPushed(id)) {
				return;
			}
			markPushed(id);
		}

		window.dataLayer = window.dataLayer || [];
		window.dataLayer.push(RESET);
		window.dataLayer.push(payload);

		if (debug === true || debug === 1 || debug === '1') {
			window.console && console.log('[WPForms DataLayer] push:', payload);
		}

		try {
			document.dispatchEvent(new CustomEvent('wpformsDataLayerPushed', { detail: payload }));
		} catch (e) {}
	}

	/* ---------- 1. AJAX ---------- */

	var ajaxBound = false;
	var stepsDone = {};

	function bindAjax() {
		if (ajaxBound || !window.jQuery) {
			return;
		}
		ajaxBound = true;
		window.jQuery(document).on('wpformsAjaxSubmitSuccess', function (e, response) {
			var data = response && response.data;
			if (data && data.datalayer) {
				push(data.datalayer, data.datalayer_debug);
			}
		});

		// Moduli a più pagine: un evento per ogni step completato (solo avanzando, una volta per step).
		window.jQuery(document).on('wpformsPageChange', function (e, page, $form, action) {
			if (action !== 'next' || !$form || !$form.length) {
				return;
			}
			var formId = parseInt($form.attr('data-formid'), 10);
			var steps = window.wpformsDataLayerSteps && window.wpformsDataLayerSteps[formId];
			var completed = parseInt(page, 10) - 1;
			if (!steps || !(completed >= 1)) {
				return;
			}
			stepsDone[formId] = stepsDone[formId] || {};
			if (stepsDone[formId][completed]) {
				return;
			}
			stepsDone[formId][completed] = true;

			var payload = {
				event: steps.event,
				formId: formId,
				formTitle: steps.formTitle,
				stepNumber: completed,
				stepName: steps.titles[completed - 1] || '',
				stepTotal: steps.titles.length
			};
			window.dataLayer = window.dataLayer || [];
			window.dataLayer.push(RESET);
			window.dataLayer.push(payload);
			if (steps.debug) {
				window.console && console.log('[WPForms DataLayer] step:', payload);
			}
		});
	}

	bindAjax();
	if (!ajaxBound) {
		// jQuery caricato dopo (es. plugin di ottimizzazione che lo differiscono).
		document.addEventListener('DOMContentLoaded', bindAjax);
		window.addEventListener('load', bindAjax);
	}

	/* ---------- 2. Cookie (non-AJAX / redirect) ---------- */

	function readCookie(name) {
		var match = document.cookie.match(new RegExp('(?:^|;\\s*)' + name + '=([A-Za-z0-9]{32})(?:;|$)'));
		return match ? match[1] : null;
	}

	function deleteCookie(name) {
		var base = name + '=; Max-Age=0; path=' + (cfg.cookiePath || '/') + '; SameSite=Lax';
		document.cookie = base;
		if (cfg.cookieDomain) {
			document.cookie = base + '; domain=' + cfg.cookieDomain;
		}
	}

	var token = readCookie(COOKIE);
	if (token && cfg.ajaxUrl && window.fetch) {
		deleteCookie(COOKIE);
		window.fetch(cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: 'action=wpfdl_pending&token=' + encodeURIComponent(token)
		})
			.then(function (r) {
				return r.ok ? r.json() : null;
			})
			.then(function (json) {
				if (json && json.success && json.data) {
					push(json.data.payload, json.data.debug);
				}
			})
			['catch'](function () {});
	}
})();
