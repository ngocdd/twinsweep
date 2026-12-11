<?php
/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * @var array $_ template parameters
 * @var \OCP\IL10N $l
 */

$config = $_['clientConfig'] ?? [];
?>
<div id="dupfinderplus-app" class="df-app"
	 data-config="<?php p(json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)); ?>">

	<div id="app-navigation" class="df-navigation">
		<ul class="df-nav-list" role="tablist">
			<li>
				<button type="button" class="df-nav-item is-active" data-tab="duplicates" role="tab" aria-selected="true">
					<span class="df-nav-icon" aria-hidden="true">
						<svg viewBox="0 0 24 24" width="20" height="20"><path fill="currentColor" d="M4 4h10v10H4V4zm2 2v6h6V6H6zm4 4h10v10H10v-2h8v-6h-8v-2z"/></svg>
					</span>
					<span><?php p($l->t('Duplicates')); ?></span>
				</button>
			</li>
			<li>
				<button type="button" class="df-nav-item" data-tab="scans" role="tab" aria-selected="false">
					<span class="df-nav-icon" aria-hidden="true">
						<svg viewBox="0 0 24 24" width="20" height="20"><path fill="currentColor" d="M12 3a9 9 0 1 0 9 9h-2a7 7 0 1 1-7-7V3zm1 4v5l4 2-.8 1.7L11 13V7h2zM18 3l3 3-3 3V7h-4V5h4V3z"/></svg>
					</span>
					<span><?php p($l->t('Scans')); ?></span>
				</button>
			</li>
			<li>
				<button type="button" class="df-nav-item" data-tab="audit" role="tab" aria-selected="false">
					<span class="df-nav-icon" aria-hidden="true">
						<svg viewBox="0 0 24 24" width="20" height="20"><path fill="currentColor" d="M12 2 4 5v6c0 5 3.4 9.4 8 11 4.6-1.6 8-6 8-11V5l-8-3zm0 2.2 6 2.2V11c0 4-2.5 7.6-6 9-3.5-1.4-6-5-6-9V6.4l6-2.2zm-1 4.3v4l3.2 1.9.9-1.6-2.1-1.2V8.5h-2z"/></svg>
					</span>
					<span><?php p($l->t('Audit trail')); ?></span>
				</button>
			</li>
			<li>
				<button type="button" class="df-nav-item" data-tab="settings" role="tab" aria-selected="false">
					<span class="df-nav-icon" aria-hidden="true">
						<svg viewBox="0 0 24 24" width="20" height="20"><path fill="currentColor" d="m12 8a4 4 0 1 0 0 8 4 4 0 0 0 0-8zm0 2a2 2 0 1 1 0 4 2 2 0 0 1 0-4zm8.4 2 1.5 1.2-2 3.5-1.9-.6a6.9 6.9 0 0 1-1.5.9l-.4 2h-4l-.4-2a6.9 6.9 0 0 1-1.5-.9l-1.9.6-2-3.5L7.6 12a7 7 0 0 1 0-1.7L6 9.1l2-3.5 1.9.6c.5-.4 1-.7 1.5-.9l.4-2h4l.4 2c.5.2 1 .5 1.5.9l1.9-.6 2 3.5-1.5 1.2a7 7 0 0 1 0 1.7z"/></svg>
					</span>
					<span><?php p($l->t('Settings')); ?></span>
				</button>
			</li>
		</ul>

		<div class="df-nav-footer">
			<div id="df-nav-status" class="df-nav-status" aria-live="polite"></div>
			<div class="df-version"><?php p($l->t('Duplicate Finder Plus')); ?> <?php p($_['clientConfig']['version'] ?? '1.0.0'); ?></div>
		</div>
	</div>

	<div id="app-content" class="df-content">
		<header class="df-header">
			<div class="df-header-text">
				<h1><?php p($l->t('Duplicate Finder Plus')); ?></h1>
				<p class="df-subtitle"><?php p($l->t('Find and safely remove duplicate files, documents, images and media across every account.')); ?></p>
			</div>
			<div class="df-header-actions">
				<span id="df-scan-pill" class="df-pill df-pill-idle">
					<span class="df-pill-dot"></span>
					<span id="df-scan-pill-text"><?php p($l->t('Idle')); ?></span>
				</span>
				<button id="df-scan-now" type="button" class="df-btn df-btn-primary">
					<span class="df-btn-icon" aria-hidden="true">
						<svg viewBox="0 0 24 24" width="18" height="18"><path fill="currentColor" d="M12 4a8 8 0 0 1 8 8h2A10 10 0 0 0 5.1 5.1L3 3v6h6L6.7 6.7A8 8 0 0 1 12 4zm0 16a8 8 0 0 1-8-8H2a10 10 0 0 0 14.9 8.9L19 21v-6h-6l2.3 2.3A8 8 0 0 1 12 20z"/></svg>
					</span>
					<span><?php p($l->t('Scan now')); ?></span>
				</button>
			</div>
		</header>

		<div class="df-body">
			<section id="df-tab-duplicates" class="df-tab is-active" role="tabpanel">
				<div id="df-scan-progress" class="df-progress-card" hidden></div>
				<div id="df-stats" class="df-stats" aria-busy="true"></div>
				<div class="df-toolbar">
					<div id="df-type-filters" class="df-chips" role="group" aria-label="<?php p($l->t('Filter by duplicate type')); ?>"></div>
					<div class="df-toolbar-actions">
						<button id="df-bulk-preview" type="button" class="df-btn df-btn-secondary" disabled>
							<?php p($l->t('Preview cleanup')); ?>
						</button>
						<button id="df-bulk-ignore" type="button" class="df-btn df-btn-ghost" disabled>
							<?php p($l->t('Ignore selected')); ?>
						</button>
					</div>
				</div>
				<div id="df-groups" class="df-groups" aria-live="polite">
					<div class="df-empty"><?php p($l->t('Loading duplicate groups…')); ?></div>
				</div>
				<div id="df-pagination" class="df-pagination"></div>
			</section>

			<section id="df-tab-scans" class="df-tab" role="tabpanel">
				<div id="df-scan-panel" class="df-scan-panel"></div>
				<h2 class="df-section-title"><?php p($l->t('Scan history')); ?></h2>
				<div id="df-scan-history" class="df-table-wrap"></div>
				<h2 class="df-section-title"><?php p($l->t('Maintenance')); ?></h2>
				<div class="df-danger-zone">
					<div>
						<strong><?php p($l->t('Clear the duplicate index')); ?></strong>
						<p><?php p($l->t('Removes every indexed hash and duplicate group. Files, scan history and the audit trail are not touched.')); ?></p>
					</div>
					<button id="df-clear-index" type="button" class="df-btn df-btn-danger"><?php p($l->t('Clear index')); ?></button>
				</div>
			</section>

			<section id="df-tab-audit" class="df-tab" role="tabpanel">
				<div class="df-tab-heading">
					<div>
						<h2 class="df-section-title"><?php p($l->t('Tamper-evident audit trail')); ?></h2>
						<p class="df-muted"><?php p($l->t('Every removal is chained with SHA-256, so an altered history is detectable.')); ?></p>
					</div>
					<button id="df-audit-refresh" type="button" class="df-btn df-btn-ghost"><?php p($l->t('Refresh')); ?></button>
				</div>
				<div id="df-audit" class="df-table-wrap"></div>
			</section>

			<section id="df-tab-settings" class="df-tab" role="tabpanel">
				<div id="df-settings"></div>
			</section>
		</div>
	</div>
</div>
