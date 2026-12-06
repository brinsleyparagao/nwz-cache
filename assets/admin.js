/* NWZ Cache: comportamentos exclusivos do plugin (CSS crítico, Redis, pré-carregamento). */
(function () {
	'use strict';

	var config = window.nwzcAdmin || { ajax: '', nonce: '', i18n: {} };
	var t = config.i18n || {};

	function post(action) {
		var body = new FormData();
		body.append('action', action);
		body.append('nonce', config.nonce);
		return fetch(config.ajax, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (response) {
				return response.json().catch(function () {
					return { success: false, data: { message: t.failed } };
				});
			});
	}

	/* Confirmação e alterações não salvas: nibwoz-ui.js (data-nwz-confirm, data-nwz-settings). */

	/* CSS crítico. */
	var generate = document.querySelector('[data-nwzc-generate]');
	if (generate) {
		var criticalStatus = document.querySelector('[data-nwzc-critical-status]');
		generate.addEventListener('click', function () {
			generate.disabled = true;
			generate.classList.add('is-busy');
			criticalStatus.className = 'nwz-live-region';
			criticalStatus.textContent = t.generating;
			post('nwzc_critical_generate').then(function (result) {
				var data = result.data || {};
				criticalStatus.classList.add(result.success ? 'is-ok' : 'is-error');
				criticalStatus.textContent = data.message || t.failed;
				if (result.success) {
					window.location.reload();
				}
			}).catch(function () {
				criticalStatus.classList.add('is-error');
				criticalStatus.textContent = t.failed;
			}).finally(function () {
				generate.disabled = false;
				generate.classList.remove('is-busy');
			});
		});
	}

	/* Teste do Redis e cópia do exemplo. */
	var redis = document.querySelector('[data-nwzc-redis]');
	if (redis) {
		var redisStatus = document.querySelector('[data-nwzc-redis-status]');
		redis.addEventListener('click', function () {
			redis.disabled = true;
			redis.classList.add('is-busy');
			redisStatus.className = 'nwz-live-region';
			redisStatus.textContent = t.testing;
			post('nwzc_redis_test').then(function (result) {
				redisStatus.classList.add(result.success ? 'is-ok' : 'is-error');
				redisStatus.textContent = (result.data && result.data.message) || t.failed;
			}).catch(function () {
				redisStatus.classList.add('is-error');
				redisStatus.textContent = t.failed;
			}).finally(function () {
				redis.disabled = false;
				redis.classList.remove('is-busy');
			});
		});
	}
	var copy = document.querySelector('[data-nwzc-copy]');
	if (copy && navigator.clipboard) {
		copy.addEventListener('click', function () {
			var example = document.querySelector('[data-nwzc-example]');
			navigator.clipboard.writeText(example.textContent).then(function () {
				var status = document.querySelector('[data-nwzc-redis-status]');
				if (status) {
					status.className = 'nwz-live-region is-ok';
					status.textContent = t.copied;
				}
			});
		});
	}

	/* Monitor do pré-carregamento. */
	var monitor = document.querySelector('[data-nwzc-preload]');
	if (!monitor) {
		return;
	}
	var field = function (name) {
		return monitor.querySelector('[data-nwzc-field="' + name + '"]');
	};
	var number = function (value) {
		return Number(value || 0).toLocaleString('pt-BR');
	};
	var when = function (seconds) {
		return seconds ? new Date(seconds * 1000).toLocaleString('pt-BR') : '—';
	};
	var timer = 0;
	var failures = 0;
	var render = function (data) {
		var c = data.counters || {};
		var total = Number(c.total || 0);
		var processed = Number(c.processed || 0);
		var percent = total > 0 ? Math.min(100, (100 * processed) / total) : 0;
		var active = data.status === 'discovering' || data.status === 'running';
		monitor.classList.toggle('is-active', active);
		monitor.setAttribute('data-status', data.status);
		field('status').textContent = (t.status && t.status[data.status]) || data.status;
		field('progress').textContent = number(processed) + ' ' + (t.of || 'de') + ' ' + number(total);
		field('percent').textContent = percent.toLocaleString('pt-BR', { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + '%';
		field('bar').style.width = percent + '%';
		field('bar').parentNode.setAttribute('aria-valuenow', String(Math.round(percent * 10) / 10));
		Object.keys(c).forEach(function (key) {
			var node = monitor.querySelector('[data-nwzc-count="' + key + '"]');
			if (node) {
				node.textContent = number(c[key]);
			}
		});
		field('started').textContent = data.started ? when(data.started) : (t.never || '—');
		field('finished').textContent = when(data.finished);
		field('next').textContent = when(data.next);
		var list = field('reasons');
		list.textContent = '';
		var reasons = Object.keys(data.reasons || {});
		if (reasons.length === 0) {
			var empty = document.createElement('li');
			empty.textContent = t.none || '—';
			list.appendChild(empty);
		}
		reasons.forEach(function (key) {
			var item = document.createElement('li');
			item.textContent = ((t.reasons && t.reasons[key]) || key) + ': ' + number(data.reasons[key]);
			list.appendChild(item);
		});
		var buttons = document.querySelectorAll('[data-nwzc-preload-actions] form');
		buttons.forEach(function (form) {
			var op = form.querySelector('[name="nwzc_op"]').value;
			var button = form.querySelector('button');
			var paused = data.status === 'paused';
			var off = data.enabled === false;
			var disabled = { start: off || active || paused, pause: !active, resume: off || !paused, cancel: !active && !paused, restart: off }[op];
			button.disabled = Boolean(disabled);
		});
		return active;
	};
	var poll = function () {
		post('nwzc_status').then(function (result) {
			if (!result.success) {
				throw new Error('status');
			}
			failures = 0;
			var active = render(result.data);
			timer = window.setTimeout(poll, active ? 2000 : 10000);
		}).catch(function () {
			failures += 1;
			if (failures < 5) {
				timer = window.setTimeout(poll, 5000 * failures);
			}
		});
	};
	document.addEventListener('visibilitychange', function () {
		if (!document.hidden) {
			window.clearTimeout(timer);
			poll();
		}
	});
	timer = window.setTimeout(poll, 1500);
}());
