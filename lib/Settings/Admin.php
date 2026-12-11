<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 TwinSweep contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwinSweep\Settings;

use OCA\TwinSweep\Service\ScanRunner;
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
		Util::addStyle('twinsweep', 'twinsweep');
		return new TemplateResponse('twinsweep', 'settings/admin', [
			'stats' => $this->scanRunner->stats(),
			'appUrl' => $this->urlGenerator->linkToRoute('twinsweep.page.index'),
		], '');
	}

	public function getSection(): string {
		return 'additional';
	}

	public function getPriority(): int {
		return 50;
	}
}
