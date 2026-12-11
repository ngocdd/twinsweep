<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DupFinderPlus\Controller;

use OCA\DupFinderPlus\Service\SettingsService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

class SettingsController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private SettingsService $settings,
	) {
		parent::__construct($appName, $request);
	}

	public function get(): JSONResponse {
		return new JSONResponse([
			'settings' => $this->settings->getAll(),
			'defaults' => [
				'keepStrategies' => ['best_quality', 'newest', 'oldest', 'largest', 'shortest_path'],
				'autoScan' => ['off', 'daily', 'weekly'],
			],
		]);
	}

	public function save(): JSONResponse {
		$input = $this->request->getParam('settings', []);
		if (!is_array($input)) {
			$input = [];
		}
		try {
			$settings = $this->settings->save($input);
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['error' => $e->getMessage()], 400);
		}
		return new JSONResponse(['settings' => $settings]);
	}
}
