/*
 * NIBWOZ Cache: executa scripts adiados na ordem do documento após a primeira
 * interação (toque, clique, tecla, rolagem, roda do mouse ou movimento) ou
 * após o tempo máximo definido em data-timeout. Uma falha de carregamento não
 * interrompe os scripts seguintes.
 */
(function () {
	'use strict';

	var current = document.currentScript;
	var timeout = parseInt(current && current.getAttribute('data-timeout'), 10) || 8000;
	var events = ['pointerdown', 'keydown', 'touchstart', 'scroll', 'wheel', 'mousemove'];
	var started = false;
	var timer = 0;

	function run() {
		if (started) {
			return;
		}
		started = true;
		window.clearTimeout(timer);
		events.forEach(function (name) {
			window.removeEventListener(name, run, { passive: true });
		});
		var queue = Array.prototype.slice.call(document.querySelectorAll('script[type="text/nwzc-delay"]'));
		next(queue, 0);
	}

	function next(queue, index) {
		if (index >= queue.length) {
			document.dispatchEvent(new CustomEvent('nwzc:delayed-loaded'));
			return;
		}
		var original = queue[index];
		var script = document.createElement('script');
		var src = original.getAttribute('data-nwzc-src');
		Array.prototype.forEach.call(original.attributes, function (attribute) {
			if (['type', 'data-nwzc-src', 'data-nwzc-type'].indexOf(attribute.name) === -1) {
				script.setAttribute(attribute.name, attribute.value);
			}
		});
		var type = original.getAttribute('data-nwzc-type');
		if (type) {
			script.type = type;
		}
		var advance = function () {
			next(queue, index + 1);
		};
		if (src) {
			script.async = false;
			script.onload = advance;
			script.onerror = advance;
			script.src = src;
			original.parentNode.replaceChild(script, original);
		} else {
			script.text = original.text;
			try {
				original.parentNode.replaceChild(script, original);
			} finally {
				advance();
			}
		}
	}

	events.forEach(function (name) {
		window.addEventListener(name, run, { passive: true });
	});
	timer = window.setTimeout(run, timeout);
}());
