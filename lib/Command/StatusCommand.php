<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DupFinderPlus\Command;

use OCA\DupFinderPlus\Db\ScanMapper;
use OCA\DupFinderPlus\Service\ScanRunner;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class StatusCommand extends Command {
	public function __construct(
		private ScanRunner $scanRunner,
		private ScanMapper $scanMapper,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this
			->setName('dupfinderplus:status')
			->setDescription('Show duplicate index statistics and recent scans')
			->addOption('json', null, InputOption::VALUE_NONE, 'Print JSON');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$stats = $this->scanRunner->stats();
		$history = array_map(
			fn ($scan) => $this->scanRunner->serializeScan($scan),
			$this->scanMapper->findLatest(10)
		);

		if ($input->getOption('json')) {
			$output->writeln(json_encode(['stats' => $stats, 'history' => $history], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
			return 0;
		}

		$output->writeln('<info>Duplicate Finder Plus</info>');
		$output->writeln(sprintf('Indexed files:      %d', $stats['filesIndexed']));
		$output->writeln(sprintf('Indexed bytes:      %s', $this->formatBytes((int)$stats['bytesIndexed'])));
		$output->writeln(sprintf('Duplicate groups:   %d', $stats['groups']));
		$output->writeln(sprintf('Duplicate files:    %d', $stats['duplicateFiles']));
		$output->writeln(sprintf('Reclaimable:        %s', $this->formatBytes((int)$stats['reclaimable'])));
		$output->writeln(sprintf(
			'By type:            exact=%d images=%d documents=%d archives=%d media=%d',
			$stats['byType']['exact'] ?? 0,
			$stats['byType']['image'] ?? 0,
			$stats['byType']['document'] ?? 0,
			$stats['byType']['archive'] ?? 0,
			$stats['byType']['media'] ?? 0
		));
		$output->writeln('');
		$output->writeln('<info>Recent scans</info>');
		if ($history === []) {
			$output->writeln('  none');
		}
		foreach ($history as $scan) {
			$output->writeln(sprintf(
				'  #%d  %-10s %-9s files=%-8d hashed=%-8d groups=%-6d %s',
				$scan['id'],
				$scan['scope'],
				$scan['status'],
				$scan['processedFiles'],
				$scan['hashedFiles'],
				$scan['groupCount'],
				$scan['message'] ?? ''
			));
		}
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
