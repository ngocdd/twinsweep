<?php
/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * @var array $_ template parameters
 * @var \OCP\IL10N $l
 */

$stats = $_['stats'] ?? [];
$appUrl = $_['appUrl'] ?? '';
?>
<div class="df-settings-preview">
	<h3><?php p($l->t('Duplicate Finder Plus')); ?></h3>
	<p class="df-muted">
		<?php p($l->t('Exact, perceptual and document duplicate detection runs in the background. Review results in the Duplicate Finder Plus app.')); ?>
	</p>
	<ul class="df-admin-stats">
		<li><strong><?php p((string)($stats['filesIndexed'] ?? 0)); ?></strong> <?php p($l->t('indexed files')); ?></li>
		<li><strong><?php p((string)($stats['groups'] ?? 0)); ?></strong> <?php p($l->t('duplicate groups')); ?></li>
		<li><strong><?php p(number_format(((int)($stats['reclaimable'] ?? 0)) / 1048576, 1)); ?> MB</strong> <?php p($l->t('reclaimable')); ?></li>
	</ul>
	<p>
		<a class="button" href="<?php p($appUrl); ?>"><?php p($l->t('Open Duplicate Finder Plus')); ?></a>
	</p>
</div>
