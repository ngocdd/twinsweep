<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DupFinderPlus\BackgroundJob;

use OCA\DupFinderPlus\Db\ScanMapper;
use OCA\DupFinderPlus\Service\ScanRunner;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

class ScanJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private ScanRunner $scanRunner,
		private ScanMapper $scanMapper,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(60);
	}

	protected function run($argument): void {
		try {
			if ($this->scanRunner->autoScanDue()) {
				$scan = $this->scanRunner->createScan('all', null, ['automatic' => true]);
				$this->logger->info('Duplicate Finder Plus: scheduled automatic scan {scan}', ['scan' => $scan->getId()]);
			}
		} catch (\Throwable $e) {
			$this->logger->error('Duplicate Finder Plus: cannot schedule automatic scan: {error}', ['error' => $e->getMessage()]);
		}

		foreach ($this->scanMapper->findActive() as $scan) {
			try {
				$this->scanRunner->processBatch((int)$scan->getId());
			} catch (\Throwable $e) {
				$this->logger->error('Duplicate Finder Plus: background scan {scan} failed: {error}', [
					'scan' => $scan->getId(),
					'error' => $e->getMessage(),
				]);
			}
		}
	}
}
