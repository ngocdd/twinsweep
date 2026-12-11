<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DupFinderPlus\Command;

use OCA\DupFinderPlus\Db\FileEntryMapper;
use OCA\DupFinderPlus\Db\Group;
use OCA\DupFinderPlus\Db\GroupMapper;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class GroupsCommand extends Command {
	public function __construct(
		private GroupMapper $groupMapper,
		private FileEntryMapper $fileMapper,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this
			->setName('dupfinderplus:groups')
			->setDescription('List duplicate groups')
			->addOption('type', 't', InputOption::VALUE_REQUIRED, 'exact, image, document, archive or media')
			->addOption('limit', 'l', InputOption::VALUE_REQUIRED, 'Maximum number of groups', '50');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$type = (string)$input->getOption('type');
		$limit = max(1, min(5000, (int)$input->getOption('limit')));
		$type = $type !== '' ? $type : null;

		$groups = $this->groupMapper->findOpen($type, $limit, 0);
		if ($groups === []) {
			$output->writeln('No duplicate groups found.');
			return 0;
		}

		$keeperIds = array_map(static fn (Group $group) => (int)$group->getKeeperFileId(), $groups);
		$entries = $this->fileMapper->findByIds(array_values(array_filter($keeperIds)));

		$table = new Table($output);
		$table->setHeaders(['ID', 'Type', 'Copies', 'Wasted', 'Keeper']);
		foreach ($groups as $group) {
			$keeper = $entries[(int)$group->getKeeperFileId()] ?? null;
			$keeperLabel = $keeper !== null
				? (($keeper->getUserId() ?? '-') . ':' . (string)$keeper->getPath())
				: '-';
			$table->addRow([
				(string)$group->getId(),
				$group->getType(),
				(string)$group->getMemberCount(),
				$this->formatBytes((int)$group->getWastedSize()),
				$keeperLabel,
			]);
		}
		$table->render();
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
