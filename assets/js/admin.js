(function () {
	'use strict';

	if (typeof window.sgsyncConfig === 'undefined') {
		return;
	}

	const cfg = window.sgsyncConfig;
	let activeDryRun = null;

	const $ = (id) => document.getElementById(id);

	const els = {
		notice: $('sgsync-notice'),
		tabs: document.querySelectorAll('.sgsync-tab'),
		panelSync: $('sgsync-panel-sync'),
		panelLog: $('sgsync-panel-log'),
		sourceRadios: document.querySelectorAll('input[name="sgsync_source_type"]'),
		urlBox: $('sgsync-source-url-box'),
		uploadBox: $('sgsync-source-upload-box'),
		feedUrl: $('sgsync-feed-url'),
		csvFile: $('sgsync-csv-file'),
		delimiter: $('sgsync-delimiter'),
		btnInspect: $('sgsync-btn-inspect'),
		feedMeta: $('sgsync-feed-meta'),
		mapSku: $('sgsync-map-sku'),
		mapQty: $('sgsync-map-qty'),
		mapStatus: $('sgsync-map-status'),
		mapPrice: $('sgsync-map-price'),
		mapSale: $('sgsync-map-sale'),
		priceFormula: $('sgsync-price-formula'),
		priceRounding: $('sgsync-price-rounding'),
		autoStatus: $('sgsync-auto-status'),
		maxZeroPct: $('sgsync-max-zero-pct'),
		maxDropPct: $('sgsync-max-drop-pct'),
		blockZeroPrice: $('sgsync-block-zero-price'),
		btnDryRun: $('sgsync-btn-dry-run'),
		btnSave: $('sgsync-btn-save'),
		previewCard: $('sgsync-preview-card'),
		kpis: $('sgsync-kpis'),
		guardBanner: $('sgsync-guard-banner'),
		unmatchedNote: $('sgsync-unmatched-note'),
		diffTbody: $('sgsync-diff-tbody'),
		overrideWrap: $('sgsync-override-wrap'),
		overrideCheck: $('sgsync-override-check'),
		progressWrap: $('sgsync-progress-wrap'),
		progressFill: $('sgsync-progress-fill'),
		progressText: $('sgsync-progress-text'),
		btnApply: $('sgsync-btn-apply'),
		logTbody: $('sgsync-log-tbody'),
		btnClearLog: $('sgsync-btn-clear-log'),
	};

	function escHtml(str) {
		return String(str === null || str === undefined ? '' : str)
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;');
	}

	function showNotice(message, type) {
		els.notice.textContent = message;
		els.notice.className = 'sgsync-notice' + (type ? ' is-' + type : '');
		els.notice.hidden = false;
	}

	function clearNotice() {
		els.notice.hidden = true;
		els.notice.textContent = '';
	}

	function getSourceType() {
		const checked = document.querySelector('input[name="sgsync_source_type"]:checked');
		return checked ? checked.value : 'url';
	}

	function syncSourceVisibility() {
		const isUpload = getSourceType() === 'upload';
		els.urlBox.hidden = isUpload;
		els.uploadBox.hidden = !isUpload;
	}

	function buildFormData(action) {
		const fd = new FormData();
		fd.append('action', action);
		fd.append('nonce', cfg.nonce);
		fd.append('source_type', getSourceType());
		fd.append('feed_url', els.feedUrl.value.trim());
		fd.append('delimiter', els.delimiter.value);
		fd.append('map_sku', els.mapSku.value);
		fd.append('map_stock_qty', els.mapQty.value);
		fd.append('map_stock_status', els.mapStatus.value);
		fd.append('map_regular_price', els.mapPrice.value);
		fd.append('map_sale_price', els.mapSale.value);
		fd.append('price_formula', els.priceFormula.value.trim());
		fd.append('price_rounding', els.priceRounding.value);
		fd.append('auto_stock_status', els.autoStatus.checked ? '1' : 'false');
		fd.append('max_zero_stock_pct', els.maxZeroPct.value);
		fd.append('max_price_drop_pct', els.maxDropPct.value);
		fd.append('block_zero_price', els.blockZeroPrice.checked ? '1' : 'false');

		if (getSourceType() === 'upload' && els.csvFile.files && els.csvFile.files[0]) {
			fd.append('csv_file', els.csvFile.files[0]);
		}
		return fd;
	}

	async function postAjax(fd) {
		const res = await fetch(cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: fd,
		});
		const json = await res.json();
		if (!res.ok || !json.success) {
			const msg = json && json.data && json.data.message ? json.data.message : 'Request failed.';
			throw new Error(msg);
		}
		return json.data;
	}

	function populateSelect(selectEl, headers, preferred, isRequired) {
		const saved = selectEl.dataset.saved || '';
		const current = selectEl.value || saved || preferred || '';
		const placeholder = isRequired ? '-- Select SKU column --' : '-- Do not update --';

		selectEl.innerHTML = '';
		const opt0 = document.createElement('option');
		opt0.value = '';
		opt0.textContent = placeholder;
		selectEl.appendChild(opt0);

		headers.forEach((h) => {
			const opt = document.createElement('option');
			opt.value = h;
			opt.textContent = h;
			selectEl.appendChild(opt);
		});

		if (headers.includes(current)) {
			selectEl.value = current;
		} else if (preferred && headers.includes(preferred)) {
			selectEl.value = preferred;
		}
	}

	function renderDiffCell(oldVal, newVal) {
		if (newVal === null || newVal === undefined) {
			return escHtml(oldVal === null || oldVal === undefined || oldVal === '' ? '-' : oldVal);
		}
		const oldText = oldVal === null || oldVal === undefined || oldVal === '' ? '-' : oldVal;
		return (
			'<span class="sgsync-diff-old">' +
			escHtml(oldText) +
			'</span> &rarr; <span class="sgsync-diff-new">' +
			escHtml(newVal) +
			'</span>'
		);
	}

	function renderDryRun(data) {
		activeDryRun = data;
		els.previewCard.hidden = false;
		els.progressWrap.hidden = true;
		els.overrideCheck.checked = false;

		const m = data.metrics;
		const kpiItems = [
			{ label: 'Feed Rows', val: m.rows_scanned },
			{ label: 'Matched SKUs', val: m.matched },
			{ label: 'Will Update', val: m.will_update },
			{ label: 'Unchanged', val: m.unchanged },
			{ label: 'Unmatched SKUs', val: m.unmatched },
		];

		els.kpis.innerHTML = kpiItems
			.map(
				(k) =>
					'<div class="sgsync-kpi"><span class="sgsync-kpi-label">' +
					escHtml(k.label) +
					'</span><span class="sgsync-kpi-val">' +
					escHtml(k.val) +
					'</span></div>'
			)
			.join('');

		const guard = data.guard;
		els.guardBanner.hidden = false;
		if (guard.blocked) {
			els.guardBanner.className = 'sgsync-guard-banner is-blocked';
			els.guardBanner.innerHTML =
				'<strong>Anomaly Guard Blocked This Sync</strong><ul>' +
				guard.alerts.map((a) => '<li>' + escHtml(a.message) + '</li>').join('') +
				'</ul>';
			els.overrideWrap.hidden = false;
		} else {
			els.guardBanner.className = 'sgsync-guard-banner is-safe';
			els.guardBanner.innerHTML =
				'<strong>Anomaly Guard Passed:</strong> No mass zero-stock wipeout or invalid price drops detected.';
			els.overrideWrap.hidden = true;
		}

		if (data.unmatched_sample && data.unmatched_sample.length > 0) {
			els.unmatchedNote.hidden = false;
			els.unmatchedNote.textContent =
				'Unmatched SKUs (skipped, not created): ' +
				data.unmatched_sample.join(', ') +
				(m.unmatched > data.unmatched_sample.length
					? ' (+' + (m.unmatched - data.unmatched_sample.length) + ' more)'
					: '');
		} else {
			els.unmatchedNote.hidden = true;
		}

		const flaggedSet = new Set(guard.flagged_skus || []);
		if (!data.preview_changes || data.preview_changes.length === 0) {
			els.diffTbody.innerHTML =
				'<tr><td colspan="6">No matched SKUs have any stock or price changes to apply.</td></tr>';
		} else {
			els.diffTbody.innerHTML = data.preview_changes
				.map((item) => {
					const rowClass = flaggedSet.has(item.sku) ? ' class="sgsync-diff-flagged"' : '';
					return (
						'<tr' +
						rowClass +
						'>' +
						'<td><code>' +
						escHtml(item.sku) +
						'</code></td>' +
						'<td>' +
						escHtml(item.name) +
						'</td>' +
						'<td>' +
						renderDiffCell(item.old_stock_qty, item.new_stock_qty) +
						'</td>' +
						'<td>' +
						renderDiffCell(item.old_stock_status, item.new_stock_status) +
						'</td>' +
						'<td>' +
						renderDiffCell(item.old_regular_price, item.new_regular_price) +
						'</td>' +
						'<td>' +
						renderDiffCell(item.old_sale_price, item.new_sale_price) +
						'</td>' +
						'</tr>'
					);
				})
				.join('');

			if (data.total_changes > data.preview_changes.length) {
				els.diffTbody.innerHTML +=
					'<tr><td colspan="6">Showing first ' +
					escHtml(data.preview_changes.length) +
					' of ' +
					escHtml(data.total_changes) +
					' pending SKU updates.</td></tr>';
			}
		}

		updateApplyButtonState();
		els.previewCard.scrollIntoView({ behavior: 'smooth', block: 'start' });
	}

	function updateApplyButtonState() {
		if (!activeDryRun || activeDryRun.total_changes === 0) {
			els.btnApply.disabled = true;
			return;
		}
		if (activeDryRun.guard.blocked && !els.overrideCheck.checked) {
			els.btnApply.disabled = true;
			return;
		}
		els.btnApply.disabled = false;
	}

	function renderAuditLog(entries) {
		if (!entries || entries.length === 0) {
			els.logTbody.innerHTML = '<tr><td colspan="9">No sync runs recorded yet.</td></tr>';
			return;
		}

		els.logTbody.innerHTML = entries
			.map((row) => {
				const pillClass =
					row.guard_status === 'overridden' ? 'sgsync-pill-overridden' : 'sgsync-pill-passed';
				const secs = row.duration_ms ? (row.duration_ms / 1000).toFixed(1) + 's' : '-';
				return (
					'<tr>' +
					'<td>' +
					escHtml(row.timestamp) +
					'</td>' +
					'<td>' +
					escHtml(row.user) +
					'</td>' +
					'<td>' +
					escHtml(row.source_label) +
					'</td>' +
					'<td>' +
					escHtml(row.rows_scanned) +
					'</td>' +
					'<td><strong>' +
					escHtml(row.updated) +
					'</strong></td>' +
					'<td>' +
					escHtml(row.unchanged) +
					'</td>' +
					'<td>' +
					escHtml(row.unmatched) +
					'</td>' +
					'<td><span class="sgsync-pill ' +
					pillClass +
					'">' +
					escHtml(row.guard_status) +
					'</span></td>' +
					'<td>' +
					escHtml(secs) +
					'</td>' +
					'</tr>'
				);
			})
			.join('');
	}

	// Event: Tabs
	els.tabs.forEach((btn) => {
		btn.addEventListener('click', () => {
			els.tabs.forEach((t) => {
				t.classList.remove('is-active');
				t.setAttribute('aria-selected', 'false');
			});
			btn.classList.add('is-active');
			btn.setAttribute('aria-selected', 'true');
			const tab = btn.dataset.tab;
			els.panelSync.hidden = tab !== 'sync';
			els.panelLog.hidden = tab !== 'log';
		});
	});

	// Event: Source type toggle
	els.sourceRadios.forEach((radio) => {
		radio.addEventListener('change', syncSourceVisibility);
	});

	// Event: Inspect feed
	els.btnInspect.addEventListener('click', async () => {
		clearNotice();
		els.btnInspect.disabled = true;
		els.btnInspect.textContent = 'Reading feed...';
		try {
			const data = await postAjax(buildFormData('sgsync_inspect_feed'));
			const g = data.guessed || {};
			populateSelect(els.mapSku, data.headers, g.map_sku, true);
			populateSelect(els.mapQty, data.headers, g.map_stock_qty, false);
			populateSelect(els.mapStatus, data.headers, g.map_stock_status, false);
			populateSelect(els.mapPrice, data.headers, g.map_regular_price, false);
			populateSelect(els.mapSale, data.headers, g.map_sale_price, false);

			els.feedMeta.hidden = false;
			els.feedMeta.textContent =
				'Loaded ' +
				data.row_count +
				' rows (' +
				data.headers.length +
				' columns) from ' +
				data.source_label +
				(data.truncated ? ' [capped at 25,000 rows]' : '');
			showNotice('Feed columns loaded. Check the mapping below, then run a Dry-Run Diff Preview.', 'success');
		} catch (err) {
			showNotice(err.message, 'error');
		} finally {
			els.btnInspect.disabled = false;
			els.btnInspect.textContent = 'Fetch & Read Columns';
		}
	});

	// Event: Save settings
	els.btnSave.addEventListener('click', async () => {
		clearNotice();
		els.btnSave.disabled = true;
		try {
			const data = await postAjax(buildFormData('sgsync_save_settings'));
			showNotice(data.message, 'success');
		} catch (err) {
			showNotice(err.message, 'error');
		} finally {
			els.btnSave.disabled = false;
		}
	});

	// Event: Dry-Run
	els.btnDryRun.addEventListener('click', async () => {
		clearNotice();
		els.btnDryRun.disabled = true;
		els.btnDryRun.textContent = 'Calculating diff...';
		try {
			const data = await postAjax(buildFormData('sgsync_dry_run'));
			renderDryRun(data);
		} catch (err) {
			showNotice(err.message, 'error');
		} finally {
			els.btnDryRun.disabled = false;
			els.btnDryRun.textContent = 'Run Dry-Run Diff Preview';
		}
	});

	// Event: Override checkbox
	els.overrideCheck.addEventListener('change', updateApplyButtonState);

	// Event: Apply Sync in batches
	els.btnApply.addEventListener('click', async () => {
		if (!activeDryRun) {
			return;
		}
		clearNotice();
		els.btnApply.disabled = true;
		els.btnDryRun.disabled = true;
		els.progressWrap.hidden = false;
		els.progressFill.style.width = '5%';
		els.progressText.textContent = 'Applying updates...';

		const startedMs = Date.now();
		let offset = 0;
		let accUpdated = 0;
		let accErrors = 0;
		const override = els.overrideCheck.checked ? '1' : '0';

		try {
			while (true) {
				const fd = new FormData();
				fd.append('action', 'sgsync_apply_batch');
				fd.append('nonce', cfg.nonce);
				fd.append('token', activeDryRun.token);
				fd.append('offset', String(offset));
				fd.append('override_guard', override);
				fd.append('started_ms', String(startedMs));
				fd.append('acc_updated', String(accUpdated));
				fd.append('acc_errors', String(accErrors));

				const res = await postAjax(fd);
				offset = res.processed;
				accUpdated = res.total_updated;
				accErrors = res.total_errors;

				const pct = res.total > 0 ? Math.round((offset / res.total) * 100) : 100;
				els.progressFill.style.width = pct + '%';
				els.progressText.textContent =
					'Processed ' + offset + ' of ' + res.total + ' SKUs (' + accUpdated + ' updated)...';

				if (res.done) {
					if (res.audit_log) {
						renderAuditLog(res.audit_log);
					}
					activeDryRun = null;
					showNotice(
						'Sync complete: ' +
							accUpdated +
							' SKU(s) updated' +
							(accErrors > 0 ? ', ' + accErrors + ' error(s).' : '.'),
						accErrors > 0 ? 'error' : 'success'
					);
					break;
				}
			}
		} catch (err) {
			showNotice(err.message, 'error');
		} finally {
			els.btnDryRun.disabled = false;
			updateApplyButtonState();
		}
	});

	// Event: Clear Audit Log
	els.btnClearLog.addEventListener('click', async () => {
		clearNotice();
		try {
			const fd = new FormData();
			fd.append('action', 'sgsync_clear_log');
			fd.append('nonce', cfg.nonce);
			const res = await postAjax(fd);
			renderAuditLog(res.audit_log);
			showNotice('Audit log cleared.', 'success');
		} catch (err) {
			showNotice(err.message, 'error');
		}
	});

	// Initial state
	syncSourceVisibility();
	renderAuditLog(cfg.auditLog || []);
})();
