<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DupFinderPlus\Command;

use OCA\DupFinderPlus\Db\Scan;
use OCA\DupFinderPlus\Db\ScanMapper;
use OCA\DupFinderPlus\Service\ScanRunner;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class ScanCommand extends Command {
	public function __construct(
		private ScanRunner $scanRunner,
		private ScanMapper $scanMapper,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this
			->setName('dupfinderplus:scan')
			->setDescription('Start a duplicate scan (all users or one user)')
			->addOption('scope', null, InputOption::VALUE_REQUIRED, 'all or user', 'all')
			->addOption('user', 'u', InputOption::VALUE_REQUIRED, 'User id for --scope=user')
			->addOption('force', 'f', InputOption::VALUE_NONE, 'Rehash every indexed file')
			->addOption('wait', 'w', InputOption::VALUE_NONE, 'Run the scan until it finishes')
			->addOption('budget', null, InputOption::VALUE_REQUIRED, 'Seconds of work per batch while waiting', '20');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$scope = (string)$input->getOption('scope');
		$userId = $input->getOption('user');
		$userId = is_string($userId) && $userId !== '' ? $userId : null;

		if ($this->scanMapper->hasActive()) {
			$active = $this->scanMapper->findActive()[0] ?? null;
			if ($active !== null) {
				$output->writeln(sprintf('<comment>A scan is already running (#%d, %s). Waiting for it.</comment>', $active->getId(), $active->getStatus()));
				if (!$input->getOption('wait')) {
					return 0;
				}
				$scan = $active;
			}
		}

		if (!isset($scan)) {
			try {
				$scan = $this->scanRunner->createScan($scope, $userId, ['force' => (bool)$input->getOption('force')]);
			} catch (\InvalidArgumentException $e) {
				$output->writeln('<error>' . $e->getMessage() . '</error>');
				return 1;
			}
			$output->writeln(sprintf('<info>Scan #%d queued (scope: %s).</info>', $scan->getId(), $scope));
		}

		if (!$input->getOption('wait')) {
			$output->writeln('The background job will continue the scan. Use --wait to follow it now.');
			return 0;
		}

		$budget = max(5, (int)$input->getOption('budget'));
		while (true) {
			$scan = $this->scanRunner->processBatch((int)$scan->getId(), $budget);
			if ($scan === null) {
				$output->writeln('<error>Scan disappeared.</error>');
				return 1;
			}
			$output->writeln(sprintf(
				'[%s] collected=%d hashed=%d errors=%d groups=%d %s',
				$scan->getStatus(),
				$scan->getProcessedFiles(),
				$scan->getHashedFiles(),
				$scan->getErrorFiles(),
				$scan->getGroupCount(),
				(string)$scan->getMessage()
			));
			if (!$scan->isActive()) {
				break;
			}
			usleep(150000);
		}

		return $scan->getStatus() === Scan::STATUS_DONE ? 0 : 1;
	}
}
