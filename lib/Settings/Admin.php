<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DupFinderPlus\Settings;

use OCA\DupFinderPlus\Service\ScanRunner;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IURLGenerator;
use OCP\Settings\ISettings;
use OCP\Util;

class Admin implements ISettings {
	public function __construct(
		private ScanRunner $scanRunner,
		private IURLGenerator $urlGenerator,
	) {
	}

	public function getForm(): TemplateResponse {
		Util::addStyle('dupfinderplus', 'dupfinderplus');
		return new TemplateResponse('dupfinderplus', 'settings/admin', [
			'stats' => $this->scanRunner->stats(),
			'appUrl' => $this->urlGenerator->linkToRoute('dupfinderplus.page.index'),
		], '');
	}

	public function getSection(): string {
		return 'additional';
	}

	public function getPriority(): int {
		return 50;
	}
}
