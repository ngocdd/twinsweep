<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DupFinderPlus\Command;

use OCA\DupFinderPlus\Db\GroupMapper;
use OCA\DupFinderPlus\Service\DedupeService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class DedupeCommand extends Command {
	public function __construct(
		private DedupeService $dedupeService,
		private GroupMapper $groupMapper,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this
			->setName('dupfinderplus:dedupe')
			->setDescription('Remove duplicates of a group or of every open group (files go to trash)')
			->addArgument('groupId', InputArgument::OPTIONAL, 'Duplicate group id')
			->addOption('all', null, InputOption::VALUE_NONE, 'Process every open group, keeping the best copy')
			->addOption('keep', 'k', InputOption::VALUE_REQUIRED, 'File id to keep')
			->addOption('dry-run', null, InputOption::VALUE_NONE, 'Report what would happen without deleting anything')
			->addOption('yes', 'y', InputOption::VALUE_NONE, 'Required to actually delete files')
			->addOption('limit', 'l', InputOption::VALUE_REQUIRED, 'Maximum groups to process with --all', '100');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$groupId = $input->getArgument('groupId');
		$all = (bool)$input->getOption('all');
		$dryRun = (bool)$input->getOption('dry-run');
		$confirmed = (bool)$input->getOption('yes');

		if (!$all && $groupId === null) {
			$output->writeln('<error>Provide a group id or use --all.</error>');
			return 1;
		}
		if (!$dryRun && !$confirmed) {
			$output->writeln('<error>Refusing to delete without --yes. Use --dry-run to preview.</error>');
			return 1;
		}

		$keep = $input->getOption('keep');
		$keepFileId = is_numeric($keep) ? (int)$keep : null;
		$totalDeleted = 0;
		$totalFreed = 0;
		$totalErrors = 0;

		if ($all) {
			$limit = max(1, min(5000, (int)$input->getOption('limit')));
			$groups = $this->groupMapper->findOpen(null, $limit, 0);
			$output->writeln(sprintf('Processing %d group(s)%s...', count($groups), $dryRun ? ' (dry run)' : ''));
			foreach ($groups as $group) {
				try {
					$summary = $this->dedupeService->dedupeGroup((int)$group->getId(), [], null, 'occ', $dryRun);
					$totalDeleted += count($summary['deleted']);
					$totalFreed += (int)$summary['bytesFreed'];
					$totalErrors += count($summary['errors']);
					$output->writeln(sprintf(
						'  group #%d: %d removed, %s freed%s',
						$group->getId(),
						count($summary['deleted']),
						$this->formatBytes((int)$summary['bytesFreed']),
						$summary['errors'] !== [] ? ', ' . count($summary['errors']) . ' skipped' : ''
					));
					foreach ($summary['errors'] as $error) {
						$output->writeln(sprintf('    ! %s: %s', $error['name'] ?? $error['fileId'] ?? '?', $error['error']));
					}
				} catch (\Throwable $e) {
					$totalErrors++;
					$output->writeln(sprintf('  group #%d: <error>%s</error>', $group->getId(), $e->getMessage()));
				}
			}
		} else {
			try {
				$summary = $this->dedupeService->dedupeGroup((int)$groupId, [], $keepFileId, 'occ', $dryRun);
				$totalDeleted = count($summary['deleted']);
				$totalFreed = (int)$summary['bytesFreed'];
				$totalErrors = count($summary['errors']);
				foreach ($summary['deleted'] as $file) {
					$output->writeln(sprintf(
						'%s %s (%s, %s)',
						$dryRun ? 'would remove' : 'removed',
						$file['path'],
						$file['user'] ?? '-',
						$this->formatBytes((int)$file['size'])
					));
				}
				foreach ($summary['errors'] as $error) {
					$output->writeln(sprintf('<comment>skipped %s: %s</comment>', $error['name'] ?? $error['fileId'] ?? '?', $error['error']));
				}
			} catch (\Throwable $e) {
				$output->writeln('<error>' . $e->getMessage() . '</error>');
				return 1;
			}
		}

		$output->writeln(sprintf(
			'<info>Done: %d file(s) %s, %s freed, %d skipped.</info>',
			$totalDeleted,
			$dryRun ? 'would be removed' : 'trashed',
			$this->formatBytes($totalFreed),
			$totalErrors
		));
		return 0;
	}

	private function formatBytes(int $bytes): string {
		$units = ['B', 'KB', 'MB', 'GB', 'TB'];
		$value = (float)$bytes;
		$index = 0;
		while ($value >= 1024 && $index < count($units) - 1) {
			$value /= 1024;
			$index++;
		}
		return sprintf('%.1f %s', $value, $units[$index]);
	}
}
