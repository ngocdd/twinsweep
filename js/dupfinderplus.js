/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

(function () {
	'use strict';

	const root = document.getElementById('dupfinderplus-app');
	if (!root) {
		return;
	}

	let config = {};
	try {
		config = JSON.parse(root.dataset.config || '{}');
	} catch (e) {
		config = {};
	}

	const API_BASE = (config.baseUrl || (window.OC ? OC.generateUrl('/apps/dupfinderplus') : '/apps/dupfinderplus')).replace(/\/+$/, '');
	const TYPE_META = {
		exact: { label: 'Exact copies', icon: 'copy' },
		image: { label: 'Similar images', icon: 'image' },
		document: { label: 'Similar documents', icon: 'document' },
		archive: { label: 'Similar archives', icon: 'archive' },
		media: { label: 'Similar media', icon: 'media' },
	};
	const TYPE_ORDER = ['exact', 'image', 'document', 'archive', 'media'];

	const state = {
		tab: 'duplicates',
		type: '',
		page: 1,
		limit: 20,
		groups: [],
		total: 0,
		typeCounts: {},
		thresholds: { image: 6, document: 5 },
		excluded: new Map(),
		selectedGroups: new Set(),
		stats: null,
		activeScans: [],
		current: null,
		history: [],
		auditLoaded: false,
		settingsLoaded: false,
		settings: null,
		settingsMeta: null,
		usersLoaded: false,
		pollTimer: null,
		loadingGroups: false,
		busy: false,
	};

	/* ------------------------------------------------------------------ *
	 * Helpers
	 * ------------------------------------------------------------------ */

	function t(text, vars) {
		if (typeof window.t === 'function') {
			return window.t('dupfinderplus', text, vars);
		}
		if (!vars) {
			return text;
		}
		return text.replace(/\{(\w+)\}/g, function (match, key) {
			return Object.prototype.hasOwnProperty.call(vars, key) ? vars[key] : match;
		});
	}

	function esc(value) {
		return String(value === null || value === undefined ? '' : value)
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;')
			.replace(/'/g, '&#39;');
	}

	function fmtBytes(bytes) {
		bytes = Number(bytes) || 0;
		if (bytes <= 0) {
			return '0 B';
		}
		const units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
		const exponent = Math.min(Math.floor(Math.log(bytes) / Math.log(1024)), units.length - 1);
		const value = bytes / Math.pow(1024, exponent);
		return (value >= 100 ? value.toFixed(0) : value.toFixed(1)) + ' ' + units[exponent];
	}

	function fmtNumber(value) {
		return new Intl.NumberFormat().format(Number(value) || 0);
	}

	function fmtDate(timestamp) {
		if (!timestamp) {
			return '—';
		}
		const date = new Date(Number(timestamp) * 1000);
		return date.toLocaleString(undefined, {
			year: 'numeric', month: 'short', day: '2-digit',
			hour: '2-digit', minute: '2-digit',
		});
	}

	function fmtRelative(timestamp) {
		if (!timestamp) {
			return t('never');
		}
		const seconds = Math.round(Date.now() / 1000 - Number(timestamp));
		if (seconds < 60) {
			return t('just now');
		}
		if (seconds < 3600) {
			return t('{count} min ago', { count: Math.floor(seconds / 60) });
		}
		if (seconds < 86400) {
			return t('{count} h ago', { count: Math.floor(seconds / 3600) });
		}
		return fmtDate(timestamp);
	}

	const ICONS = {
		copy: '<path fill="currentColor" d="M4 4h10v10H4V4zm2 2v6h6V6H6zm4 4h10v10H10v-2h8v-6h-8v-2z"/>',
		image: '<path fill="currentColor" d="M4 4h16v16H4V4zm2 2v8.6l3.2-3.2 2.8 2.8 3.4-4.2L18 14V6H6zm3 2.2a1.6 1.6 0 1 0 0 3.2 1.6 1.6 0 0 0 0-3.2z"/>',
		document: '<path fill="currentColor" d="M6 2h8l4 4v16H6V2zm7 1.5V7h3.5L13 3.5zM8 10h8v2H8v-2zm0 4h8v2H8v-2zm0 4h5v2H8v-2z"/>',
		archive: '<path fill="currentColor" d="M3 4h18v4H3V4zm1 5h16v11H4V9zm6 2v2h4v-2h-4z"/>',
		media: '<path fill="currentColor" d="M4 5h16v14H4V5zm2 2v10h12V7H6zm4 1.5 6 3.5-6 3.5v-7z"/>',
		clock: '<path fill="currentColor" d="M12 3a9 9 0 1 0 9 9h-2a7 7 0 1 1-7-7V3zm1 4v5l4 2-.8 1.7L11 13V7h2z"/>',
		shield: '<path fill="currentColor" d="M12 2 4 5v6c0 5 3.4 9.4 8 11 4.6-1.6 8-6 8-11V5l-8-3zm0 2.2 6 2.2V11c0 4-2.5 7.6-6 9-3.5-1.4-6-5-6-9V6.4l6-2.2z"/>',
		settings: '<path fill="currentColor" d="m12 8a4 4 0 1 0 0 8 4 4 0 0 0 0-8zm0 2a2 2 0 1 1 0 4 2 2 0 0 1 0-4zm8.4 2 1.5 1.2-2 3.5-1.9-.6a6.9 6.9 0 0 1-1.5.9l-.4 2h-4l-.4-2a6.9 6.9 0 0 1-1.5-.9l-1.9.6-2-3.5L7.6 12a7 7 0 0 1 0-1.7L6 9.1l2-3.5 1.9.6c.5-.4 1-.7 1.5-.9l.4-2h4l.4 2c.5.2 1 .5 1.5.9l1.9-.6 2 3.5-1.5 1.2a7 7 0 0 1 0 1.7z"/>',
		trash: '<path fill="currentColor" d="M9 3h6l1 2h4v2H4V5h4l1-2zM6 9h12l-1 12H7L6 9zm3 2v8h2v-8H9zm4 0v8h2v-8h-2z"/>',
		check: '<path fill="currentColor" d="m9 16.2-3.5-3.5L4 14.2 9 19 20 8l-1.4-1.4L9 16.2z"/>',
		eye: '<path fill="currentColor" d="M12 5C6.5 5 2.7 9.1 2 12c.7 2.9 4.5 7 10 7s9.3-4.1 10-7c-.7-2.9-4.5-7-10-7zm0 2c3.8 0 6.7 2.6 7.7 5-.9 2.4-3.9 5-7.7 5s-6.8-2.6-7.7-5c1-2.4 3.9-5 7.7-5zm0 1.8a3.2 3.2 0 1 0 0 6.4 3.2 3.2 0 0 0 0-6.4z"/>',
		close: '<path fill="currentColor" d="m6.4 5 5.6 5.6L17.6 5 19 6.4 13.4 12l5.6 5.6-1.4 1.4-5.6-5.6L6.4 19 5 17.6 10.6 12 5 6.4 6.4 5z"/>',
		scan: '<path fill="currentColor" d="M12 4a8 8 0 0 1 8 8h2A10 10 0 0 0 5.1 5.1L3 3v6h6L6.7 6.7A8 8 0 0 1 12 4zm0 16a8 8 0 0 1-8-8H2a10 10 0 0 0 14.9 8.9L19 21v-6h-6l2.3 2.3A8 8 0 0 1 12 20z"/>',
		leaf: '<path fill="currentColor" d="M20 4c0 9-5 13-11 13H6c0 2 1 3 4 3v2c-5 0-8-3-8-8v-1C2 7 6 3 12 3h8v1zm-4 2h-4c-4 0-6 2-6 6v1h3c4 0 7-2 7-7z"/>',
	};

	function icon(name, size) {
		const path = ICONS[name] || ICONS.copy;
		const dimension = size || 20;
		return '<svg viewBox="0 0 24 24" width="' + dimension + '" height="' + dimension + '" aria-hidden="true">' + path + '</svg>';
	}

	function requestToken() {
		const head = document.querySelector('head[data-requesttoken]');
		if (head) {
			return head.getAttribute('data-requesttoken');
		}
		return window.OC && OC.requestToken ? OC.requestToken : '';
	}

	async function api(path, options) {
		const opts = Object.assign({ headers: {} }, options || {});
		opts.headers['Accept'] = 'application/json';
		if (opts.body !== undefined) {
			opts.headers['Content-Type'] = 'application/json';
			if (typeof opts.body !== 'string') {
				opts.body = JSON.stringify(opts.body);
			}
		}
		const token = requestToken();
		if (token) {
			opts.headers.requesttoken = token;
		}
		const response = await fetch(API_BASE + path, opts);
		let data = null;
		try {
			data = await response.json();
		} catch (e) {
			data = null;
		}
		if (!response.ok) {
			const message = data && data.error ? data.error : 'HTTP ' + response.status;
			throw new Error(message);
		}
		return data || {};
	}

	function chunkArray(items, size) {
		const chunks = [];
		for (let i = 0; i < items.length; i += size) {
			chunks.push(items.slice(i, i + size));
		}
		return chunks;
	}

	function $(selector) {
		return root.querySelector(selector);
	}

	function showToast(message, kind) {
		let container = document.querySelector('.df-toasts');
		if (!container) {
			container = document.createElement('div');
			container.className = 'df-toasts';
			document.body.appendChild(container);
		}
		const toast = document.createElement('div');
		toast.className = 'df-toast' + (kind ? ' is-' + kind : '');
		toast.textContent = message;
		container.appendChild(toast);
		window.setTimeout(function () {
			toast.style.opacity = '0';
			toast.style.transform = 'translateY(6px)';
			toast.style.transition = 'opacity 200ms ease, transform 200ms ease';
			window.setTimeout(function () {
				toast.remove();
			}, 240);
		}, kind === 'error' ? 6500 : 3800);
	}

	/**
	 * @returns {Promise<boolean>}
	 */
	function confirmDialog(options) {
		return new Promise(function (resolve) {
			const backdrop = document.createElement('div');
			backdrop.className = 'df-modal-backdrop';
			const list = Array.isArray(options.list) ? options.list : [];
			backdrop.innerHTML =
				'<div class="df-modal" role="dialog" aria-modal="true" aria-label="' + esc(options.title || '') + '">' +
					'<h2>' + esc(options.title || '') + '</h2>' +
					'<p>' + esc(options.message || '') + '</p>' +
					(list.length ? '<ul class="df-modal-list">' + list.map(function (item) { return '<li>' + esc(item) + '</li>'; }).join('') + '</ul>' : '') +
					(options.requireText ? '<div class="df-field"><label>' + esc(t('Type {word} to confirm', { word: options.requireText })) + '</label><input class="df-input" data-role="confirm-input" autocomplete="off"></div>' : '') +
					'<div class="df-modal-actions">' +
						'<button type="button" class="df-btn df-btn-ghost" data-role="cancel">' + esc(options.cancelLabel || t('Cancel')) + '</button>' +
						'<button type="button" class="df-btn ' + (options.danger ? 'df-btn-danger' : 'df-btn-primary') + '" data-role="confirm">' + esc(options.confirmLabel || t('Confirm')) + '</button>' +
					'</div>' +
				'</div>';

			root.appendChild(backdrop);

			function close(value) {
				backdrop.remove();
				document.removeEventListener('keydown', onKey);
				resolve(value);
			}

			function onKey(event) {
				if (event.key === 'Escape') {
					close(false);
				}
			}

			document.addEventListener('keydown', onKey);
			backdrop.addEventListener('click', function (event) {
				if (event.target === backdrop) {
					close(false);
				}
			});
			backdrop.querySelector('[data-role=cancel]').addEventListener('click', function () {
				close(false);
			});
			backdrop.querySelector('[data-role=confirm]').addEventListener('click', function () {
				if (options.requireText) {
					const input = backdrop.querySelector('[data-role=confirm-input]');
					if (!input || input.value.trim() !== options.requireText) {
						if (input) {
							input.focus();
							input.style.borderColor = 'var(--color-error, #d33)';
						}
						return;
					}
				}
				close(true);
			});

			const focusTarget = backdrop.querySelector('input') || backdrop.querySelector('[data-role=confirm]');
			if (focusTarget) {
				window.setTimeout(function () {
					focusTarget.focus();
				}, 30);
			}
		});
	}

	/* ------------------------------------------------------------------ *
	 * Rendering
	 * ------------------------------------------------------------------ */

	function renderAll() {
		renderStats();
		renderScanPill();
		renderProgress();
		renderNavStatus();
		renderTypeFilters();
		renderGroups();
		renderPagination();
		renderBulkButtons();
	}

	function renderStats() {
		const el = $('#df-stats');
		if (!el) {
			return;
		}
		const stats = state.stats || {};
		const lastScan = stats.lastScan;
		const cards = [
			{
				label: t('Indexed files'),
				value: fmtNumber(stats.filesIndexed || 0),
				hint: fmtBytes(stats.bytesIndexed || 0) + ' ' + t('of content hashed'),
			},
			{
				label: t('Duplicate groups'),
				value: fmtNumber(stats.groups || 0),
				hint: t('{count} redundant copies', { count: fmtNumber(stats.duplicateFiles || 0) }),
			},
			{
				label: t('Reclaimable'),
				value: fmtBytes(stats.reclaimable || 0),
				hint: t('Removed files go to the trash'),
			},
			{
				label: t('Last scan'),
				value: lastScan ? fmtRelative(lastScan.finishedAt || lastScan.updatedAt) : t('Never'),
				hint: lastScan ? t('{count} files scanned', { count: fmtNumber(lastScan.processedFiles || 0) }) : t('Run your first scan'),
			},
		];
		el.innerHTML = cards.map(function (card) {
			return '<div class="df-stat">' +
				'<div class="df-stat-label">' + esc(card.label) + '</div>' +
				'<div class="df-stat-value">' + esc(card.value) + '</div>' +
				'<div class="df-stat-hint">' + esc(card.hint) + '</div>' +
			'</div>';
		}).join('');
		el.setAttribute('aria-busy', 'false');
	}

	function activeScan() {
		return state.activeScans && state.activeScans.length ? state.activeScans[0] : null;
	}

	function scanPercent(scan) {
		if (!scan) {
			return 0;
		}
		if (scan.status === 'queued') {
			return 2;
		}
		if (scan.status === 'collecting') {
			return 8;
		}
		if (scan.status === 'hashing') {
			const total = Math.max(1, scan.processedFiles || 1);
			return Math.min(88, 8 + Math.round((scan.hashedFiles / total) * 80));
		}
		if (scan.status === 'grouping') {
			return 94;
		}
		return 100;
	}

	function renderScanPill() {
		const pill = $('#df-scan-pill');
		const text = $('#df-scan-pill-text');
		if (!pill || !text) {
			return;
		}
		const scan = activeScan();
		pill.className = 'df-pill';
		if (scan) {
			pill.classList.add('df-pill-running');
			text.textContent = t('Scanning {percent}%', { percent: scanPercent(scan) });
			return;
		}
		const last = state.current;
		if (last && last.status === 'failed') {
			pill.classList.add('df-pill-error');
			text.textContent = t('Last scan failed');
		} else if (last) {
			pill.classList.add('df-pill-done');
			text.textContent = t('Last scan {when}', { when: fmtRelative(last.finishedAt || last.updatedAt) });
		} else {
			pill.classList.add('df-pill-idle');
			text.textContent = t('Idle');
		}
	}

	function renderNavStatus() {
		const el = $('#df-nav-status');
		if (!el) {
			return;
		}
		const scan = activeScan();
		if (scan) {
			el.innerHTML = '<strong>' + esc(t('Scan in progress')) + '</strong><br>' + esc(scan.message || scan.status);
		} else {
			const stats = state.stats || {};
			el.innerHTML = '<strong>' + esc(fmtNumber(stats.groups || 0)) + '</strong> ' + esc(t('duplicate groups')) +
				'<br>' + esc(fmtBytes(stats.reclaimable || 0)) + ' ' + esc(t('reclaimable'));
		}
	}

	function renderProgress() {
		const el = $('#df-scan-progress');
		if (!el) {
			return;
		}
		const scan = activeScan();
		if (!scan) {
			el.hidden = true;
			el.innerHTML = '';
			return;
		}
		el.hidden = false;
		const percent = scanPercent(scan);
		const phaseLabels = {
			queued: t('Queued'),
			collecting: t('Collecting files'),
			hashing: t('Hashing files'),
			grouping: t('Comparing hashes'),
		};
		el.innerHTML =
			'<div class="df-progress-head">' +
				'<strong>' + esc(phaseLabels[scan.status] || scan.status) + '</strong>' +
				'<span class="df-muted">' + percent + '%</span>' +
			'</div>' +
			'<div class="df-progress-bar"><span style="width:' + percent + '%"></span></div>' +
			'<div class="df-progress-meta">' +
				'<span>' + esc(t('Collected: {count}', { count: fmtNumber(scan.processedFiles) })) + '</span>' +
				'<span>' + esc(t('Hashed: {count}', { count: fmtNumber(scan.hashedFiles) })) + '</span>' +
				'<span>' + esc(t('Errors: {count}', { count: fmtNumber(scan.errorFiles) })) + '</span>' +
				'<button type="button" class="df-btn df-btn-ghost df-btn-small" data-action="cancel-scan" data-scan="' + scan.id + '">' + esc(t('Cancel scan')) + '</button>' +
			'</div>';
	}

	function totalTypeCount() {
		return TYPE_ORDER.reduce(function (sum, type) {
			return sum + (state.typeCounts[type] || 0);
		}, 0);
	}

	function renderTypeFilters() {
		const el = $('#df-type-filters');
		if (!el) {
			return;
		}
		const chips = [{ type: '', label: t('All'), count: totalTypeCount() }].concat(
			TYPE_ORDER.map(function (type) {
				return {
					type: type,
					label: t(TYPE_META[type].label),
					icon: TYPE_META[type].icon,
					count: state.typeCounts[type] || 0,
				};
			})
		);
		el.innerHTML = chips.map(function (chip) {
			const isActive = state.type === chip.type;
			return '<button type="button" class="df-chip' + (isActive ? ' is-active' : '') + '" data-action="filter-type" data-type="' + esc(chip.type) + '">' +
				(chip.icon ? '<span class="df-thumb-icon" style="display:inline-flex">' + icon(chip.icon, 15) + '</span>' : '') +
				'<span>' + esc(chip.label) + '</span>' +
				'<span class="df-chip-count">' + fmtNumber(chip.count) + '</span>' +
			'</button>';
		}).join('');
	}

	function keeperOf(group) {
		return group.keeperFileId;
	}

	function excludedFor(group) {
		if (!state.excluded.has(group.id)) {
			state.excluded.set(group.id, new Set());
		}
		return state.excluded.get(group.id);
	}

	function removalCount(group) {
		const total = Number(group.membersTotal || group.memberCount || 0);
		return Math.max(0, total - 1 - excludedFor(group).size);
	}

	function memberCard(group, member) {
		const isKeeper = member.fileId === keeperOf(group);
		const excluded = excludedFor(group).has(member.fileId);
		const marked = !isKeeper && !excluded;
		const typeIcon = TYPE_META[group.type] ? TYPE_META[group.type].icon : 'document';
		const userLabel = member.displayUser || member.user || t('Shared');
		const distance = group.type === 'image' || group.type === 'document'
			? (isKeeper ? '' : '<span class="df-distance" title="' + esc(t('Hamming distance to the kept copy')) + '">Δ' + Number(member.distance || 0) + '</span>')
			: '';
		return '<div class="df-member' + (isKeeper ? ' is-keeper' : '') + (excluded ? ' is-excluded' : '') + '" data-action="set-keeper" data-group="' + group.id + '" data-file="' + member.fileId + '" tabindex="0" role="button" aria-label="' + esc(t('Keep this copy')) + '">' +
			(isKeeper ? '<span class="df-keeper-badge">' + esc(t('Keep')) + '</span>' : '<input type="checkbox" class="df-member-select" data-role="delete-select" data-group="' + group.id + '" data-file="' + member.fileId + '"' + (marked ? ' checked' : '') + ' aria-label="' + esc(t('Remove this copy')) + '">') +
			'<div class="df-thumb">' +
				'<img loading="lazy" src="' + esc(member.previewUrl) + '" alt="">' +
				'<span class="df-thumb-icon">' + icon(typeIcon, 36) + '</span>' +
			'</div>' +
			'<div class="df-member-body">' +
				'<div class="df-member-name" title="' + esc(member.name || ('#' + member.fileId)) + '">' + esc(member.name || ('#' + member.fileId)) + '</div>' +
				'<div class="df-member-path" title="' + esc(userLabel + ' · ' + (member.path || '')) + '">' + esc(userLabel) + ' · ' + esc(member.path || '') + '</div>' +
				'<div class="df-member-meta"><span>' + esc(fmtBytes(member.size)) + ' · ' + esc(fmtDate(member.mtime)) + '</span>' + distance + '</div>' +
			'</div>' +
		'</div>';
	}

	function groupCard(group) {
		const meta = TYPE_META[group.type] || { label: group.type, icon: 'document' };
		const toRemove = removalCount(group);
		const isSelected = state.selectedGroups.has(group.id);
		const threshold = group.type === 'image' ? state.thresholds.image : (group.type === 'document' ? state.thresholds.document : null);
		const hint = group.type === 'exact'
			? t('Byte-identical SHA-256 content')
			: (group.type === 'archive'
				? t('Same archive entries (CRC32), different compression')
				: (group.type === 'media'
					? t('Same duration, container and codecs')
					: t('Similarity distance ≤ {threshold} of 64 bits', { threshold: threshold })));

		return '<article class="df-group' + (isSelected ? ' is-selected' : '') + '" data-group-id="' + group.id + '">' +
			'<header class="df-group-head">' +
				'<label class="df-checkbox" title="' + esc(t('Select group')) + '"><input type="checkbox" data-role="group-select" data-group="' + group.id + '"' + (isSelected ? ' checked' : '') + '></label>' +
				'<span class="df-type-badge df-type-' + esc(group.type) + '">' + icon(meta.icon, 13) + ' ' + esc(t(meta.label)) + '</span>' +
				'<span class="df-group-title">' + esc(t('{count} copies', { count: group.memberCount })) + '</span>' +
				'<div class="df-group-meta">' +
					'<span>' + esc(fmtBytes(group.totalSize)) + ' ' + esc(t('total')) + '</span>' +
					'<span class="df-wasted">' + icon('leaf', 14) + ' ' + esc(t('{size} reclaimable', { size: fmtBytes(group.wastedSize) })) + '</span>' +
				'</div>' +
			'</header>' +
			'<div class="df-members">' + group.members.map(function (member) { return memberCard(group, member); }).join('') + '</div>' +
			(group.membersTotal > group.members.length
				? '<div class="df-group-hint" style="padding:0 18px 10px">' + esc(t('Showing {shown} of {total} copies', { shown: group.members.length, total: group.membersTotal })) + ' <button type="button" class="df-btn df-btn-ghost df-btn-small" data-action="open-group" data-group="' + group.id + '">' + esc(t('Show all')) + '</button></div>'
				: '') +
			'<footer class="df-group-foot">' +
				'<span class="df-group-hint">' + esc(hint) + '</span>' +
				'<div class="df-group-foot-actions">' +
					'<button type="button" class="df-btn df-btn-ghost df-btn-small" data-action="ignore" data-group="' + group.id + '">' + esc(t('Ignore')) + '</button>' +
					'<button type="button" class="df-btn df-btn-secondary df-btn-small" data-action="preview-group" data-group="' + group.id + '">' + esc(t('Preview cleanup')) + '</button>' +
					'<button type="button" class="df-btn df-btn-primary df-btn-small" data-action="dedupe-group" data-group="' + group.id + '"' + (toRemove === 0 ? ' disabled' : '') + '>' +
						esc(t('Keep best & remove {count}', { count: toRemove })) +
					'</button>' +
				'</div>' +
			'</footer>' +
		'</article>';
	}

	function renderGroups() {
		const el = $('#df-groups');
		if (!el) {
			return;
		}
		if (state.loadingGroups) {
			el.innerHTML = '<div class="df-skeleton"></div><div class="df-skeleton"></div><div class="df-skeleton"></div>';
			return;
		}
		if (!state.groups.length) {
			el.innerHTML = emptyState();
			return;
		}
		el.innerHTML = state.groups.map(groupCard).join('');
		el.querySelectorAll('.df-thumb img').forEach(function (img) {
			img.addEventListener('error', function () {
				img.classList.add('is-broken');
				const thumb = img.closest('.df-thumb');
				if (thumb) {
					thumb.classList.add('is-fallback');
				}
			});
			img.addEventListener('load', function () {
				const thumb = img.closest('.df-thumb');
				if (thumb) {
					thumb.classList.remove('is-fallback');
				}
			});
		});
	}

	function emptyState() {
		const stats = state.stats || {};
		if (!stats.filesIndexed) {
			return '<div class="df-empty">' + icon('scan', 48) +
				'<strong>' + esc(t('No index yet')) + '</strong>' +
				'<span>' + esc(t('Run a scan to hash every file and find duplicate content.')) + '</span>' +
				'<button type="button" class="df-btn df-btn-primary" data-action="scan">' + esc(t('Scan now')) + '</button>' +
			'</div>';
		}
		if (!totalTypeCount() && !state.type) {
			return '<div class="df-empty">' + icon('check', 48) +
				'<strong>' + esc(t('No duplicates found')) + '</strong>' +
				'<span>' + esc(t('Your library is clean. The next scan will pick up new files.')) + '</span>' +
			'</div>';
		}
		return '<div class="df-empty">' + icon('copy', 48) +
			'<strong>' + esc(t('No groups for this filter')) + '</strong>' +
			'<span>' + esc(t('Try another duplicate type or run a new scan.')) + '</span>' +
		'</div>';
	}

	function renderPagination() {
		const el = $('#df-pagination');
		if (!el) {
			return;
		}
		const pages = Math.max(1, Math.ceil(state.total / state.limit));
		if (state.total <= state.limit) {
			el.innerHTML = state.total > 0 ? '<span>' + esc(state.total === 1 ? t('1 group') : t('{count} groups', { count: state.total })) + '</span>' : '';
			return;
		}
		el.innerHTML =
			'<button type="button" class="df-btn df-btn-ghost df-btn-small" data-action="page-prev"' + (state.page <= 1 ? ' disabled' : '') + '>' + esc(t('Previous')) + '</button>' +
			'<span>' + esc(t('Page {page} of {pages}', { page: state.page, pages: pages })) + '</span>' +
			'<button type="button" class="df-btn df-btn-ghost df-btn-small" data-action="page-next"' + (state.page >= pages ? ' disabled' : '') + '>' + esc(t('Next')) + '</button>';
	}

	function renderBulkButtons() {
		const count = state.selectedGroups.size;
		const preview = $('#df-bulk-preview');
		const ignore = $('#df-bulk-ignore');
		if (preview) {
			preview.disabled = count === 0 || state.busy;
			preview.textContent = count ? t('Preview cleanup ({count})', { count: count }) : t('Preview cleanup');
		}
		if (ignore) {
			ignore.disabled = count === 0 || state.busy;
		}
	}

	/* ------------------------------------------------------------------ *
	 * Data loading
	 * ------------------------------------------------------------------ */

	async function loadStats() {
		const data = await api('/api/stats');
		state.stats = data.stats || null;
		state.activeScans = data.activeScans || [];
	}

	async function loadGroups() {
		state.loadingGroups = true;
		renderGroups();
		try {
			const query = '/api/groups?page=' + state.page + '&limit=' + state.limit + (state.type ? '&type=' + encodeURIComponent(state.type) : '');
			const data = await api(query);
			state.groups = data.groups || [];
			state.total = data.total || 0;
			state.typeCounts = data.typeCounts || {};
			state.thresholds = data.thresholds || state.thresholds;
			state.excluded = new Map();
			const valid = new Set(state.groups.map(function (group) { return group.id; }));
			state.selectedGroups.forEach(function (id) {
				if (!valid.has(id)) {
					state.selectedGroups.delete(id);
				}
			});
		} finally {
			state.loadingGroups = false;
		}
	}

	async function loadScanStatus() {
		const data = await api('/api/scan/status');
		state.activeScans = data.activeScans || [];
		state.current = data.current || null;
		state.history = data.history || [];
		if (data.stats) {
			state.stats = data.stats;
		}
	}

	async function loadUsers() {
		const select = $('#df-scan-user');
		if (state.usersLoaded && select && select.options.length > 0) {
			return;
		}
		const data = await api('/api/users');
		if (select) {
			select.innerHTML = (data.users || []).map(function (user) {
				return '<option value="' + esc(user.id) + '">' + esc(user.displayName + ' (' + user.id + ')') + '</option>';
			}).join('');
		}
		state.usersLoaded = true;
	}

	async function loadAudit() {
		const data = await api('/api/audit?limit=200');
		renderAudit(data.entries || [], data.total || 0);
		state.auditLoaded = true;
	}

	async function loadSettings() {
		const data = await api('/api/settings');
		state.settings = data.settings || {};
		state.settingsMeta = data;
		renderSettings();
		state.settingsLoaded = true;
	}

	/* ------------------------------------------------------------------ *
	 * Groups actions
	 * ------------------------------------------------------------------ */

	function findGroup(groupId) {
		return state.groups.find(function (group) {
			return Number(group.id) === Number(groupId);
		});
	}

	async function setKeeper(groupId, fileId) {
		const group = findGroup(groupId);
		if (!group || Number(group.keeperFileId) === Number(fileId)) {
			return;
		}
		group.keeperFileId = Number(fileId);
		group.members.forEach(function (member) {
			member.isKeeper = member.fileId === Number(fileId);
		});
		state.excluded.delete(group.id);
		renderGroups();
		renderBulkButtons();
		try {
			await api('/api/groups/' + group.id + '/keep', { method: 'POST', body: { fileId: Number(fileId) } });
		} catch (error) {
			showToast(t('Could not update the kept copy: {error}', { error: error.message }), 'error');
			await loadGroups();
			renderGroups();
		}
	}

	async function refreshAfterChange() {
		await Promise.all([loadStats(), loadGroups(), loadScanStatus()]);
		renderAll();
		if (state.tab === 'scans') {
			renderScanPanel();
			renderScanHistory();
		}
	}

	async function dedupeGroup(group, options) {
		const opts = options || {};
		const keeper = Number(group.keeperFileId);
		const fileIds = opts.fileIds || [];
		const excludeFileIds = opts.excludeFileIds || Array.from(excludedFor(group)).filter(function (id) { return id !== keeper; });
		if (!fileIds.length && removalCount(group) === 0) {
			showToast(t('Select at least one duplicate to remove.'), 'error');
			return;
		}

		state.busy = true;
		renderBulkButtons();
		try {
			const preview = await api('/api/groups/' + group.id + '/dedupe', {
				method: 'POST',
				body: { fileIds: fileIds, excludeFileIds: excludeFileIds, keepFileId: keeper, dryRun: true },
			});
			const summary = preview.summary || {};
			const names = (summary.deleted || []).slice(0, 8).map(function (file) {
				return (file.user ? file.user + ': ' : '') + file.path;
			});
			const more = (summary.deleted || []).length - names.length;
			if (more > 0) {
				names.push(t('… and {count} more', { count: more }));
			}
			if (summary.errors && summary.errors.length) {
				summary.errors.slice(0, 4).forEach(function (error) {
					names.push('⚠ ' + (error.name || ('#' + error.fileId)) + ': ' + error.error);
				});
			}

			const confirmed = await confirmDialog({
				title: t('Remove duplicates?'),
				message: t('{count} file(s) will be moved to the trash, freeing {size}. The kept copy keeps its shares and tags.', {
					count: (summary.deleted || []).length,
					size: fmtBytes(summary.bytesFreed || 0),
				}),
				list: names,
				confirmLabel: t('Move to trash'),
				danger: true,
			});
			if (!confirmed) {
				return;
			}

			const result = await api('/api/groups/' + group.id + '/dedupe', {
				method: 'POST',
				body: { fileIds: fileIds, excludeFileIds: excludeFileIds, keepFileId: keeper, dryRun: false },
			});
			const actual = result.summary || {};
			showToast(t('{count} duplicate(s) moved to trash, {size} freed.', {
				count: (actual.deleted || []).length,
				size: fmtBytes(actual.bytesFreed || 0),
			}), 'success');
			if (actual.errors && actual.errors.length) {
				showToast(t('{count} file(s) were skipped. Rescan and try again.', { count: actual.errors.length }), 'error');
			}
			state.selectedGroups.delete(group.id);
			await refreshAfterChange();
		} catch (error) {
			showToast(error.message, 'error');
		} finally {
			state.busy = false;
			renderBulkButtons();
		}
	}

	async function ignoreGroup(group) {
		const confirmed = await confirmDialog({
			title: t('Ignore this group?'),
			message: t('It will disappear from the list and stay hidden after future scans. Files are not touched.'),
			confirmLabel: t('Ignore'),
		});
		if (!confirmed) {
			return;
		}
		try {
			await api('/api/groups/' + group.id + '/ignore', { method: 'POST' });
			state.selectedGroups.delete(group.id);
			showToast(t('Group ignored.'), 'success');
			await refreshAfterChange();
		} catch (error) {
			showToast(error.message, 'error');
		}
	}

	async function bulkDedupe() {
		const groupIds = Array.from(state.selectedGroups);
		if (!groupIds.length) {
			return;
		}
		state.busy = true;
		renderBulkButtons();
		try {
			const chunks = chunkArray(groupIds, 20);
			let previewFiles = 0;
			let previewBytes = 0;
			for (const chunk of chunks) {
				const preview = await api('/api/groups/dedupe', { method: 'POST', body: { groupIds: chunk, dryRun: true } });
				previewFiles += Number(preview.deleted || 0);
				previewBytes += Number(preview.bytesFreed || 0);
			}
			const confirmed = await confirmDialog({
				title: t('Clean {count} group(s)?', { count: groupIds.length }),
				message: t('{files} duplicate file(s) will be moved to the trash, freeing {size}. The best copy of each group is kept.', {
					files: previewFiles,
					size: fmtBytes(previewBytes),
				}),
				confirmLabel: t('Move to trash'),
				danger: true,
			});
			if (!confirmed) {
				return;
			}

			let files = 0;
			let bytes = 0;
			let skipped = 0;
			for (const chunk of chunks) {
				const result = await api('/api/groups/dedupe', { method: 'POST', body: { groupIds: chunk, dryRun: false } });
				files += Number(result.deleted || 0);
				bytes += Number(result.bytesFreed || 0);
				skipped += (result.errors || []).length;
			}
			showToast(t('{files} duplicate(s) moved to trash, {size} freed.', {
				files: files,
				size: fmtBytes(bytes),
			}), 'success');
			if (skipped > 0) {
				showToast(t('{count} file(s) were skipped.', { count: skipped }), 'error');
			}
			state.selectedGroups.clear();
			await refreshAfterChange();
		} catch (error) {
			showToast(error.message, 'error');
		} finally {
			state.busy = false;
			renderBulkButtons();
		}
	}

	async function bulkIgnore() {
		const groupIds = Array.from(state.selectedGroups);
		if (!groupIds.length) {
			return;
		}
		const confirmed = await confirmDialog({
			title: t('Ignore {count} group(s)?', { count: groupIds.length }),
			message: t('They will stay hidden after future scans. Files are not touched.'),
			confirmLabel: t('Ignore'),
		});
		if (!confirmed) {
			return;
		}
		try {
			await api('/api/groups/ignore', { method: 'POST', body: { groupIds: groupIds } });
			state.selectedGroups.clear();
			showToast(t('Selected groups ignored.'), 'success');
			await refreshAfterChange();
		} catch (error) {
			showToast(error.message, 'error');
		}
	}

	async function openGroup(groupId) {
		try {
			const data = await api('/api/groups/' + groupId);
			const group = data.group;
			if (!group) {
				return;
			}
			const index = state.groups.findIndex(function (item) { return Number(item.id) === Number(group.id); });
			if (index >= 0) {
				state.groups[index] = group;
			} else {
				state.groups.push(group);
			}
			renderGroups();
		} catch (error) {
			showToast(error.message, 'error');
		}
	}

	/* ------------------------------------------------------------------ *
	 * Scan actions
	 * ------------------------------------------------------------------ */

	async function startScan(scope, userId, force) {
		try {
			const result = await api('/api/scan', {
				method: 'POST',
				body: { scope: scope || 'all', userId: userId || null, force: !!force },
			});
			const scan = result.scan;
			if (result.alreadyRunning) {
				showToast(t('A scan is already running.'));
			} else {
				showToast(t('Scan #{id} started.', { id: scan ? scan.id : '' }), 'success');
			}
			await loadScanStatus();
			renderScanPill();
			renderProgress();
			renderScanPanel();
			renderScanHistory();
			renderNavStatus();
			ensurePolling();
		} catch (error) {
			showToast(error.message, 'error');
		}
	}

	async function cancelScan(id) {
		const confirmed = await confirmDialog({
			title: t('Cancel the scan?'),
			message: t('Collected hashes stay in the index. You can resume with a new scan later.'),
			confirmLabel: t('Cancel scan'),
			cancelLabel: t('Keep scanning'),
		});
		if (!confirmed) {
			return;
		}
		try {
			await api('/api/scan/cancel', { method: 'POST', body: { id: id || 0 } });
			showToast(t('Scan cancelled.'));
			await loadScanStatus();
			renderAll();
			renderScanPanel();
		} catch (error) {
			showToast(error.message, 'error');
		}
	}

	/* ------------------------------------------------------------------ *
	 * Tabs: scans, audit, settings
	 * ------------------------------------------------------------------ */

	function renderScanPanel() {
		const el = $('#df-scan-panel');
		if (!el) {
			return;
		}
		const scan = activeScan();
		const last = state.current;
		el.innerHTML =
			'<div class="df-card">' +
				'<h3>' + esc(t('Run a scan')) + '</h3>' +
				'<div class="df-field">' +
					'<label for="df-scan-scope">' + esc(t('Scope')) + '</label>' +
					'<select id="df-scan-scope" class="df-input">' +
						'<option value="all">' + esc(t('All users, group folders and external storages')) + '</option>' +
						'<option value="user">' + esc(t('A single user')) + '</option>' +
					'</select>' +
				'</div>' +
				'<div class="df-field" id="df-scan-user-field" hidden>' +
					'<label for="df-scan-user">' + esc(t('User')) + '</label>' +
					'<select id="df-scan-user" class="df-input"></select>' +
				'</div>' +
				'<label class="df-toggle" style="margin-bottom:14px">' +
					'<input type="checkbox" id="df-scan-force">' +
					'<span>' + esc(t('Rehash everything')) + '<small>' + esc(t('Ignore cached hashes. Slower, but useful after changing similarity settings.')) + '</small></span>' +
				'</label>' +
				'<button type="button" class="df-btn df-btn-primary" data-action="start-scan">' + icon('scan', 17) + esc(t('Start scan')) + '</button>' +
			'</div>' +
			'<div class="df-card">' +
				'<h3>' + esc(t('Current status')) + '</h3>' +
				(scan
					? '<p class="df-muted">' + esc(scan.message || scan.status) + '</p>' +
						'<div class="df-progress-bar" style="margin:12px 0"><span style="width:' + scanPercent(scan) + '%"></span></div>' +
						'<div class="df-progress-meta">' +
							'<span>' + esc(t('Collected: {count}', { count: fmtNumber(scan.processedFiles) })) + '</span>' +
							'<span>' + esc(t('Hashed: {count}', { count: fmtNumber(scan.hashedFiles) })) + '</span>' +
							'<span>' + esc(t('Errors: {count}', { count: fmtNumber(scan.errorFiles) })) + '</span>' +
						'</div>' +
						'<div style="margin-top:14px"><button type="button" class="df-btn df-btn-ghost df-btn-small" data-action="cancel-scan" data-scan="' + scan.id + '">' + esc(t('Cancel scan')) + '</button></div>'
					: '<p class="df-muted">' + esc(last ? t('Last scan {when} · {status}', { when: fmtRelative(last.finishedAt || last.updatedAt), status: last.status }) : t('No scan has run yet.')) + '</p>' +
						'<button type="button" class="df-btn df-btn-primary" data-action="scan">' + icon('scan', 17) + esc(t('Scan now')) + '</button>') +
			'</div>';

		const scope = $('#df-scan-scope');
		const userField = $('#df-scan-user-field');
		if (scope && userField) {
			scope.addEventListener('change', function () {
				userField.hidden = scope.value !== 'user';
				if (scope.value === 'user') {
					loadUsers().catch(function (error) { showToast(error.message, 'error'); });
				}
			});
			if (scope.value === 'user') {
				userField.hidden = false;
				loadUsers().catch(function () {});
			}
		}
	}

	function renderScanHistory() {
		const el = $('#df-scan-history');
		if (!el) {
			return;
		}
		if (!state.history.length) {
			el.innerHTML = '<div class="df-empty">' + esc(t('No scans yet.')) + '</div>';
			return;
		}
		el.innerHTML = '<table class="df-table">' +
			'<thead><tr>' +
				'<th>#</th><th>' + esc(t('Status')) + '</th><th>' + esc(t('Scope')) + '</th>' +
				'<th>' + esc(t('Files')) + '</th><th>' + esc(t('Hashed')) + '</th><th>' + esc(t('Groups')) + '</th>' +
				'<th>' + esc(t('Started')) + '</th><th>' + esc(t('Finished')) + '</th>' +
			'</tr></thead><tbody>' +
			state.history.map(function (scan) {
				return '<tr>' +
					'<td class="df-num">' + scan.id + '</td>' +
					'<td><span class="df-status-badge df-status-' + esc(statusClass(scan.status)) + '">' + esc(scan.status) + '</span></td>' +
					'<td>' + esc(scan.scope === 'user' ? (scan.userId || 'user') : t('All users')) + '</td>' +
					'<td class="df-num">' + fmtNumber(scan.processedFiles) + '</td>' +
					'<td class="df-num">' + fmtNumber(scan.hashedFiles) + '</td>' +
					'<td class="df-num">' + fmtNumber(scan.groupCount) + '</td>' +
					'<td>' + esc(fmtDate(scan.startedAt || scan.createdAt)) + '</td>' +
					'<td>' + esc(scan.finishedAt ? fmtDate(scan.finishedAt) : '—') + '</td>' +
				'</tr>';
			}).join('') +
			'</tbody></table>';
	}

	function statusClass(status) {
		if (status === 'done') {
			return 'done';
		}
		if (status === 'failed') {
			return 'failed';
		}
		if (status === 'cancelled') {
			return 'cancelled';
		}
		return 'running';
	}

	function renderAudit(entries, total) {
		const el = $('#df-audit');
		if (!el) {
			return;
		}
		if (!entries.length) {
			el.innerHTML = '<div class="df-empty">' + icon('shield', 40) + '<strong>' + esc(t('No audit entries yet')) + '</strong><span>' + esc(t('Removals and index operations are recorded here.')) + '</span></div>';
			return;
		}
		el.innerHTML = '<table class="df-table">' +
			'<thead><tr>' +
				'<th>' + esc(t('Time')) + '</th><th>' + esc(t('Action')) + '</th><th>' + esc(t('Details')) + '</th>' +
				'<th>' + esc(t('Actor')) + '</th><th>' + esc(t('Chain hash')) + '</th>' +
			'</tr></thead><tbody>' +
			entries.map(function (entry) {
				const details = entry.details || {};
				let summary = '';
				if (details.name || details.path) {
					summary = (details.name || details.path) + (details.owner ? ' · ' + details.owner : '');
				} else if (details.type) {
					summary = details.type;
				} else if (details.scope) {
					summary = details.scope + (details.user ? ' · ' + details.user : '');
				} else if (details.removed !== undefined) {
					summary = t('{count} removed', { count: details.removed });
				}
				if (entry.fileId) {
					summary += ' (#' + entry.fileId + ')';
				}
				return '<tr>' +
					'<td>' + esc(fmtDate(entry.createdAt)) + '</td>' +
					'<td><span class="df-mono">' + esc(entry.action) + '</span></td>' +
					'<td>' + esc(summary || '—') + (details.sharesTransferred ? ' · ' + esc(t('{count} share(s) moved', { count: details.sharesTransferred })) : '') + '</td>' +
					'<td>' + esc(entry.actor) + '</td>' +
					'<td class="df-mono" title="' + esc(entry.hash) + '">' + esc(String(entry.hash || '').slice(0, 12)) + '…</td>' +
				'</tr>';
			}).join('') +
			'</tbody></table>' +
			'<div class="df-muted" style="padding:10px 14px">' + esc(t('{count} entries in the chain', { count: fmtNumber(total) })) + '</div>';
	}

	const SETTINGS_GROUPS = [
		{
			title: 'What to scan',
			description: 'Disable expensive detectors if you only care about exact copies.',
			fields: [
				{ key: 'scan_groupfolders', type: 'bool', label: 'Group folders', hint: 'Include files that live in the Group Folders app.' },
				{ key: 'scan_external', type: 'bool', label: 'External storages', hint: 'SMB, S3, WebDAV and other mounted storages.' },
				{ key: 'scan_images', type: 'bool', label: 'Images', hint: 'Perceptual dHash for photos, bursts and re-saved images.' },
				{ key: 'scan_documents', type: 'bool', label: 'Documents', hint: 'SimHash over text extracted from PDF, Office and text files.' },
				{ key: 'scan_archives', type: 'bool', label: 'Archives', hint: 'CRC32 entry signatures for ZIP and TAR files.' },
				{ key: 'scan_media', type: 'bool', label: 'Audio & video', hint: 'ffprobe signatures for re-encoded media.' },
			],
		},
		{
			title: 'Matching & kept copy',
			description: 'Distance is measured in flipped bits out of 64. Lower is stricter.',
			fields: [
				{ key: 'keep_strategy', type: 'select', label: 'Which copy to keep', options: [
					['best_quality', 'Best quality (default)'],
					['newest', 'Newest modification time'],
					['oldest', 'Oldest (original)'],
					['largest', 'Largest file'],
					['shortest_path', 'Shortest path'],
				] },
				{ key: 'image_distance', type: 'range', label: 'Image similarity distance', min: 0, max: 7 },
				{ key: 'doc_distance', type: 'range', label: 'Document similarity distance', min: 0, max: 7 },
				{ key: 'min_size', type: 'number', label: 'Minimum file size (bytes)', min: 0 },
				{ key: 'retention_days', type: 'number', label: 'Only consider files older than (days)', min: 0, hint: '0 scans everything.' },
			],
		},
		{
			title: 'Safety',
			description: 'Files are always moved to the Nextcloud trash, never permanently deleted.',
			fields: [
				{ key: 'transfer_shares', type: 'bool', label: 'Transfer shares to the kept copy', hint: 'Only when both files belong to the same user.' },
				{ key: 'transfer_tags', type: 'bool', label: 'Transfer tags and favourites', hint: 'Favourites are stored as tags in Nextcloud.' },
				{ key: 'audit_enabled', type: 'bool', label: 'Write the SHA-256 audit chain', hint: 'Recommended.' },
			],
		},
		{
			title: 'Automation & performance',
			description: 'Background scans are resumable and respect the batch budget.',
			fields: [
				{ key: 'auto_scan', type: 'select', label: 'Automatic scan', options: [['off', 'Off'], ['daily', 'Daily'], ['weekly', 'Weekly']] },
				{ key: 'batch_seconds', type: 'number', label: 'Seconds of work per cron run', min: 10, max: 600 },
				{ key: 'batch_files', type: 'number', label: 'Files per batch', min: 20, max: 5000 },
			],
		},
		{
			title: 'Limits',
			description: 'Detectors skip larger files to protect memory and disk. Exact SHA-256 still applies up to its own limit.',
			fields: [
				{ key: 'max_image_bytes', type: 'megabytes', label: 'Maximum image size (MB)' },
				{ key: 'max_doc_bytes', type: 'megabytes', label: 'Maximum document size (MB)' },
				{ key: 'max_archive_bytes', type: 'megabytes', label: 'Maximum archive size (MB)' },
				{ key: 'max_media_bytes', type: 'megabytes', label: 'Maximum media size (MB)' },
				{ key: 'max_exact_bytes', type: 'megabytes', label: 'Maximum exact-hash size (MB)' },
			],
		},
		{
			title: 'External tools',
			description: 'Optional helpers. Leave empty to auto-detect from PATH.',
			fields: [
				{ key: 'ffprobe_path', type: 'text', label: 'ffprobe path' },
				{ key: 'pdftotext_path', type: 'text', label: 'pdftotext path' },
			],
		},
	];

	function renderSettings() {
		const el = $('#df-settings');
		if (!el) {
			return;
		}
		const settings = state.settings || {};
		const groupsHtml = SETTINGS_GROUPS.map(function (group) {
			const fields = group.fields.map(function (field) {
				return renderSettingField(field, settings[field.key]);
			}).join('');
			return '<div class="df-settings-group">' +
				'<h3>' + esc(t(group.title)) + '</h3>' +
				'<p>' + esc(t(group.description)) + '</p>' +
				'<div class="df-settings-grid">' + fields + '</div>' +
			'</div>';
		}).join('');

		el.innerHTML = '<form class="df-settings-form" data-role="settings-form">' +
			groupsHtml +
			'<div class="df-settings-actions">' +
				'<button type="button" class="df-btn df-btn-ghost" data-action="reload-settings">' + esc(t('Reset')) + '</button>' +
				'<button type="submit" class="df-btn df-btn-primary">' + esc(t('Save settings')) + '</button>' +
			'</div>' +
		'</form>';

		const form = el.querySelector('[data-role=settings-form]');
		if (form) {
			form.addEventListener('submit', saveSettings);
			form.querySelectorAll('input[type=range]').forEach(function (range) {
				const output = form.querySelector('[data-range-output="' + range.name + '"]');
				range.addEventListener('input', function () {
					if (output) {
						output.textContent = range.value;
					}
				});
			});
		}
	}

	function renderSettingField(field, value) {
		const id = 'df-setting-' + field.key;
		if (field.type === 'bool') {
			return '<label class="df-toggle" for="' + id + '">' +
				'<input type="checkbox" id="' + id + '" name="' + field.key + '"' + (value ? ' checked' : '') + '>' +
				'<span>' + esc(t(field.label)) + (field.hint ? '<small>' + esc(t(field.hint)) + '</small>' : '') + '</span>' +
			'</label>';
		}
		if (field.type === 'select') {
			return '<div class="df-field"><label for="' + id + '">' + esc(t(field.label)) + '</label>' +
				'<select class="df-input" id="' + id + '" name="' + field.key + '">' +
					field.options.map(function (option) {
						const selected = String(value) === String(option[0]) ? ' selected' : '';
						return '<option value="' + esc(option[0]) + '"' + selected + '>' + esc(t(option[1])) + '</option>';
					}).join('') +
				'</select></div>';
		}
		if (field.type === 'range') {
			return '<div class="df-field"><label for="' + id + '">' + esc(t(field.label)) + ' <strong data-range-output="' + field.key + '">' + esc(value) + '</strong></label>' +
				'<input type="range" id="' + id + '" name="' + field.key + '" min="' + field.min + '" max="' + field.max + '" step="1" value="' + esc(value) + '"></div>';
		}
		if (field.type === 'megabytes') {
			const megabytes = Math.round((Number(value) || 0) / 1048576);
			return '<div class="df-field"><label for="' + id + '">' + esc(t(field.label)) + '</label>' +
				'<input class="df-input" type="number" min="1" step="1" id="' + id + '" name="' + field.key + '" value="' + esc(megabytes) + '"></div>';
		}
		if (field.type === 'number') {
			return '<div class="df-field"><label for="' + id + '">' + esc(t(field.label)) + (field.hint ? ' <small>' + esc(t(field.hint)) + '</small>' : '') + '</label>' +
				'<input class="df-input" type="number" min="' + (field.min !== undefined ? field.min : 0) + '"' + (field.max !== undefined ? ' max="' + field.max + '"' : '') + ' step="1" id="' + id + '" name="' + field.key + '" value="' + esc(value) + '"></div>';
		}
		return '<div class="df-field"><label for="' + id + '">' + esc(t(field.label)) + '</label>' +
			'<input class="df-input" type="text" id="' + id + '" name="' + field.key + '" value="' + esc(value || '') + '" autocomplete="off"></div>';
	}

	async function saveSettings(event) {
		event.preventDefault();
		const form = event.currentTarget;
		const payload = {};
		SETTINGS_GROUPS.forEach(function (group) {
			group.fields.forEach(function (field) {
				const input = form.elements[field.key];
				if (!input) {
					return;
				}
				if (field.type === 'bool') {
					payload[field.key] = input.checked;
				} else if (field.type === 'megabytes') {
					payload[field.key] = Math.max(1, Number(input.value) || 1) * 1048576;
				} else if (field.type === 'number' || field.type === 'range') {
					payload[field.key] = Number(input.value) || 0;
				} else {
					payload[field.key] = input.value;
				}
			});
		});
		try {
			const data = await api('/api/settings', { method: 'POST', body: { settings: payload } });
			state.settings = data.settings || payload;
			showToast(t('Settings saved.'), 'success');
			renderSettings();
		} catch (error) {
			showToast(error.message, 'error');
		}
	}

	/* ------------------------------------------------------------------ *
	 * Polling
	 * ------------------------------------------------------------------ */

	function ensurePolling() {
		const active = state.activeScans.length > 0;
		if (active && !state.pollTimer) {
			state.pollTimer = window.setInterval(pollScan, 2500);
		} else if (!active && state.pollTimer) {
			window.clearInterval(state.pollTimer);
			state.pollTimer = null;
		}
	}

	async function pollScan() {
		try {
			const wasActive = state.activeScans.length > 0;
			await loadScanStatus();
			renderStats();
			renderScanPill();
			renderProgress();
			renderNavStatus();
			if (state.tab === 'scans') {
				renderScanPanel();
				renderScanHistory();
			}
			if (wasActive && state.activeScans.length === 0) {
				showToast(t('Scan finished. Refreshing results…'), 'success');
				await loadGroups();
				renderGroups();
				renderTypeFilters();
				renderPagination();
			}
			ensurePolling();
		} catch (error) {
			window.clearInterval(state.pollTimer);
			state.pollTimer = null;
		}
	}

	/* ------------------------------------------------------------------ *
	 * Navigation and events
	 * ------------------------------------------------------------------ */

	function setTab(tab) {
		state.tab = tab;
		root.querySelectorAll('.df-nav-item').forEach(function (button) {
			const active = button.dataset.tab === tab;
			button.classList.toggle('is-active', active);
			button.setAttribute('aria-selected', active ? 'true' : 'false');
		});
		root.querySelectorAll('.df-tab').forEach(function (section) {
			section.classList.toggle('is-active', section.id === 'df-tab-' + tab);
		});
		if (tab === 'scans') {
			renderScanPanel();
			renderScanHistory();
		}
		if (tab === 'audit' && !state.auditLoaded) {
			loadAudit().catch(function (error) { showToast(error.message, 'error'); });
		}
		if (tab === 'settings' && !state.settingsLoaded) {
			loadSettings().catch(function (error) { showToast(error.message, 'error'); });
		}
	}

	function bindEvents() {
		root.querySelectorAll('.df-nav-item').forEach(function (button) {
			button.addEventListener('click', function () {
				setTab(button.dataset.tab);
			});
		});

		const scanNow = $('#df-scan-now');
		if (scanNow) {
			scanNow.addEventListener('click', function () {
				startScan('all', null, false);
			});
		}

		const groupsEl = $('#df-groups');
		if (groupsEl) {
			groupsEl.addEventListener('change', function (event) {
				const groupCheckbox = event.target.closest('[data-role=group-select]');
				if (groupCheckbox) {
					const groupId = Number(groupCheckbox.dataset.group);
					if (groupCheckbox.checked) {
						state.selectedGroups.add(groupId);
					} else {
						state.selectedGroups.delete(groupId);
					}
					const card = groupCheckbox.closest('.df-group');
					if (card) {
						card.classList.toggle('is-selected', groupCheckbox.checked);
					}
					renderBulkButtons();
					return;
				}
				const checkbox = event.target.closest('[data-role=delete-select]');
				if (!checkbox) {
					return;
				}
				const groupId = Number(checkbox.dataset.group);
				const fileId = Number(checkbox.dataset.file);
				const group = findGroup(groupId);
				if (!group) {
					return;
				}
				const excluded = excludedFor(group);
				if (checkbox.checked) {
					excluded.delete(fileId);
				} else {
					excluded.add(fileId);
				}
				const member = checkbox.closest('.df-member');
				if (member) {
					member.classList.toggle('is-excluded', !checkbox.checked);
				}
				const button = groupsEl.querySelector('.df-group[data-group-id="' + groupId + '"] [data-action=dedupe-group]');
				if (button) {
					const count = removalCount(group);
					button.disabled = count === 0;
					button.textContent = t('Keep best & remove {count}', { count: count });
				}
			});
		}

		// One delegated click handler for the whole app. Checkbox toggles are left
		// to the change handler above so they never trigger member selection.
		root.addEventListener('click', function (event) {
			if (event.target.closest('[data-role=delete-select]') || event.target.closest('[data-role=group-select]')) {
				return;
			}
			const actionEl = event.target.closest('[data-action]');
			if (!actionEl) {
				return;
			}
			const action = actionEl.dataset.action;
			const groupId = actionEl.dataset.group ? Number(actionEl.dataset.group) : 0;
			const group = groupId ? findGroup(groupId) : null;

			if (action === 'set-keeper') {
				setKeeper(Number(actionEl.dataset.group), Number(actionEl.dataset.file));
			} else if (action === 'dedupe-group' || action === 'preview-group') {
				if (group) {
					dedupeGroup(group);
				}
			} else if (action === 'ignore') {
				if (group) {
					ignoreGroup(group);
				}
			} else if (action === 'open-group') {
				openGroup(groupId);
			} else if (action === 'filter-type') {
				state.type = actionEl.dataset.type || '';
				state.page = 1;
				loadGroups().then(renderAll).catch(function (error) { showToast(error.message, 'error'); });
			} else if (action === 'page-prev') {
				state.page = Math.max(1, state.page - 1);
				loadGroups().then(renderAll).catch(function (error) { showToast(error.message, 'error'); });
			} else if (action === 'page-next') {
				state.page += 1;
				loadGroups().then(renderAll).catch(function (error) { showToast(error.message, 'error'); });
			} else if (action === 'scan') {
				startScan('all', null, false);
			} else if (action === 'cancel-scan') {
				cancelScan(Number(actionEl.dataset.scan) || 0);
			} else if (action === 'start-scan') {
				const scopeSelect = $('#df-scan-scope');
				const userSelect = $('#df-scan-user');
				const forceInput = $('#df-scan-force');
				const scope = scopeSelect ? scopeSelect.value : 'all';
				startScan(scope, scope === 'user' && userSelect ? userSelect.value : null, forceInput ? forceInput.checked : false);
			} else if (action === 'reload-settings') {
				loadSettings().catch(function (error) { showToast(error.message, 'error'); });
			}
		});

		const bulkPreview = $('#df-bulk-preview');
		if (bulkPreview) {
			bulkPreview.addEventListener('click', bulkDedupe);
		}
		const bulkIgnoreButton = $('#df-bulk-ignore');
		if (bulkIgnoreButton) {
			bulkIgnoreButton.addEventListener('click', bulkIgnore);
		}

		const auditRefresh = $('#df-audit-refresh');
		if (auditRefresh) {
			auditRefresh.addEventListener('click', function () {
				loadAudit().catch(function (error) { showToast(error.message, 'error'); });
			});
		}

		const clearButton = $('#df-clear-index');
		if (clearButton) {
			clearButton.addEventListener('click', async function () {
				const confirmed = await confirmDialog({
					title: t('Clear the duplicate index?'),
					message: t('Every hash and duplicate group is removed. Files, scan history and the audit trail stay. You will need a new scan to rebuild the index.'),
					confirmLabel: t('Clear index'),
					danger: true,
					requireText: 'CLEAR',
				});
				if (!confirmed) {
					return;
				}
				try {
					await api('/api/index/clear', { method: 'POST', body: { confirm: 'CLEAR' } });
					showToast(t('Index cleared.'), 'success');
					state.selectedGroups.clear();
					await Promise.all([loadStats(), loadGroups(), loadScanStatus()]);
					renderAll();
					renderScanPanel();
					renderScanHistory();
				} catch (error) {
					showToast(error.message, 'error');
				}
			});
		}
	}

	async function init() {
		bindEvents();
		state.loadingGroups = true;
		renderGroups();
		try {
			await Promise.all([loadStats(), loadGroups(), loadScanStatus()]);
			renderAll();
			ensurePolling();
		} catch (error) {
			showToast(error.message, 'error');
			$('#df-groups').innerHTML = '<div class="df-empty">' + esc(error.message) + '</div>';
		}
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
