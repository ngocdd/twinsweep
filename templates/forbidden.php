<?php
/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * @var \OCP\IL10N $l
 */
?>
<div class="df-forbidden">
	<div class="df-forbidden-card">
		<h1><?php p($l->t('Administrators only')); ?></h1>
		<p><?php p($l->t('Duplicate Finder Plus scans every account on this server, so only administrators can open it.')); ?></p>
		<p><a class="button" href="<?php p($_['homeUrl'] ?? '/'); ?>"><?php p($l->t('Back to Nextcloud')); ?></a></p>
	</div>
</div>
