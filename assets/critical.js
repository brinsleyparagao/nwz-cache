/*
 * NIBWOZ Cache: restaura o media original das folhas adiadas pelo CSS crítico.
 * Cobre páginas cuja política de segurança bloqueia o atributo onload.
 */
(function () {
	'use strict';
	Array.prototype.forEach.call(document.querySelectorAll('link[data-nwzc-media]'), function (link) {
		if (link.media === 'print') {
			link.media = link.getAttribute('data-nwzc-media') || 'all';
		}
	});
}());
