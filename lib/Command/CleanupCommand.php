<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DupFinderPlus\Command;

use OCA\DupFinderPlus\Db\DismissedMapper;
use OCA\DupFinderPlus\Db\FileEntryMapper;
use OCA\DupFinderPlus\Service\ScanRunner;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class CleanupCommand extends Command {
	public function __construct(
		private ScanRunner $scanRunner,
		private FileEntryMapper $fileMapper,
		private DismissedMapper $dismissedMapper,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this
			->setName('dupfinderplus:cleanup')
			->setDescription('Prune stale index rows, old dismissals or clear the whole index')
			->addOption('prune-missing', null, InputOption::VALUE_NONE, 'Remove index rows whose file no longer exists')
			->addOption('prune-dismissed', null, InputOption::VALUE_REQUIRED, 'Remove ignored groups older than N days')
			->addOption('all', null, InputOption::VALUE_NONE, 'Clear the entire index (scan history and audit log are kept)');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$didSomething = false;

		if ($input->getOption('prune-missing')) {
			$removed = $this->fileMapper->pruneMissing();
			$output->writeln(sprintf('Removed %d stale index row(s).', $removed));
			$didSomething = true;
		}

		$days = $input->getOption('prune-dismissed');
		if ($days !== null) {
			$removed = $this->dismissedMapper->pruneOlderThan(max(0, (int)$days));
			$output->writeln(sprintf('Removed %d dismissal(s) older than %d day(s).', $removed, (int)$days));
			$didSomething = true;
		}

		if ($input->getOption('all')) {
			$this->scanRunner->clearIndex();
			$output->writeln('Index cleared.');
			$didSomething = true;
		}

		if (!$didSomething) {
			$output->writeln('Nothing to do. Use --prune-missing, --prune-dismissed=DAYS or --all.');
			return 1;
		}
		return 0;
	}
}
