<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DupFinderPlus\Service;

use InvalidArgumentException;
use OCA\DupFinderPlus\Db\DismissedMapper;
use OCA\DupFinderPlus\Db\FileEntry;
use OCA\DupFinderPlus\Db\FileEntryMapper;
use OCA\DupFinderPlus\Db\GroupMapper;
use OCA\DupFinderPlus\Db\GroupMemberMapper;
use OCA\DupFinderPlus\Db\Scan;
use OCA\DupFinderPlus\Db\ScanMapper;
use Psr\Log\LoggerInterface;

class ScanRunner {
	public function __construct(
		private ScanMapper $scanMapper,
		private FileEntryMapper $fileMapper,
		private GroupMapper $groupMapper,
		private GroupMemberMapper $memberMapper,
		private DismissedMapper $dismissedMapper,
		private FileScanner $fileScanner,
		private HashService $hashService,
		private NodeResolver $nodeResolver,
		private GroupingService $groupingService,
		private SettingsService $settings,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @param array<string, mixed> $options
	 */
	public function createScan(string $scope, ?string $userId, array $options = []): Scan {
		if (!in_array($scope, ['all', 'user'], true)) {
			throw new InvalidArgumentException('Invalid scan scope');
		}
		if ($scope === 'user' && ($userId === null || $userId === '')) {
			throw new InvalidArgumentException('A user is required for a user scope scan');
		}

		$now = time();
		$scan = new Scan();
		$scan->setScope($scope);
		$scan->setUserId($scope === 'user' ? $userId : null);
		$scan->setStatus(Scan::STATUS_QUEUED);
		$scan->setOptionsArray([
			'force' => (bool)($options['force'] ?? false),
			'automatic' => (bool)($options['automatic'] ?? false),
		]);
		$scan->setCursor(0);
		$scan->setTotalFiles(0);
		$scan->setProcessedFiles(0);
		$scan->setHashedFiles(0);
		$scan->setErrorFiles(0);
		$scan->setGroupCount(0);
		$scan->setReclaimable(0);
		$scan->setCreatedAt($now);
		$scan->setUpdatedAt($now);
		return $this->scanMapper->insert($scan);
	}

	/**
	 * Advance a scan by at most $budgetSeconds of work. Safe to call repeatedly.
	 */
	public function processBatch(int $scanId, ?int $budgetSeconds = null): ?Scan {
		$scan = $this->scanMapper->find($scanId);
		if ($scan === null || !$scan->isActive()) {
			return $scan;
		}

		$budget = max(5, $budgetSeconds ?? $this->settings->getInt('batch_seconds'));
		$deadline = microtime(true) + $budget;

		try {
			if ($scan->getStatus() === Scan::STATUS_QUEUED) {
				$scan->setStatus(Scan::STATUS_COLLECTING);
				$scan->setStartedAt(time());
				$scan->setMessage('Collecting files');
				$this->save($scan);
			}

			if ($scan->getStatus() === Scan::STATUS_COLLECTING) {
				$done = false;
				do {
					$result = $this->fileScanner->collectBatch($scan, $this->settings->getInt('batch_files'));
					if (!$this->stillActive($scanId)) {
						return $this->scanMapper->find($scanId);
					}
					$scan->setCursor($result['lastFileId']);
					$scan->setProcessedFiles($scan->getProcessedFiles() + $result['processed']);
					$scan->setTotalFiles($scan->getTotalFiles() + $result['processed']);
					$scan->setMessage('Collected ' . $scan->getTotalFiles() . ' files');
					$this->save($scan);
					if ($result['done']) {
						$done = true;
						break;
					}
				} while (microtime(true) < $deadline);

				if (!$done) {
					return $scan;
				}
				$scan->setStatus(Scan::STATUS_HASHING);
				$scan->setMessage('Hashing files');
				$this->save($scan);
			}

			if ($scan->getStatus() === Scan::STATUS_HASHING) {
				$finished = $this->hashBatch($scan, $deadline);
				if (!$this->stillActive($scanId)) {
					return $this->scanMapper->find($scanId);
				}
				if (!$finished) {
					return $scan;
				}
				$scan->setStatus(Scan::STATUS_GROUPING);
				$scan->setMessage('Comparing hashes');
				$this->save($scan);
			}

			if ($scan->getStatus() === Scan::STATUS_GROUPING) {
				$stats = $this->groupingService->rebuildAll();
				if (!$this->stillActive($scanId)) {
					return $this->scanMapper->find($scanId);
				}
				$scan->setGroupCount($stats['groups']);
				$scan->setReclaimable($stats['wasted']);
				$scan->setStatus(Scan::STATUS_DONE);
				$scan->setFinishedAt(time());
				$scan->setMessage(sprintf('%d duplicate groups found', $stats['groups']));
				$this->save($scan);
			}
		} catch (\Throwable $e) {
			$scan->setStatus(Scan::STATUS_FAILED);
			$scan->setMessage(mb_substr($e->getMessage(), 0, 900));
			$scan->setFinishedAt(time());
			$this->save($scan);
			$this->logger->error('Duplicate Finder Plus: scan {scan} failed: {error}', [
				'scan' => $scanId,
				'error' => $e->getMessage(),
			]);
		}

		return $scan;
	}

	/**
	 * @return bool true when no pending file is left
	 */
	private function hashBatch(Scan $scan, float $deadline): bool {
		while (microtime(true) < $deadline) {
			if (!$this->stillActive((int)$scan->getId())) {
				return false;
			}
			$pending = $this->fileMapper->findPending(20);
			if ($pending === []) {
				return true;
			}

			foreach ($pending as $entry) {
				if (microtime(true) >= $deadline) {
					break;
				}
				$this->hashOne($entry, $scan);
			}
			$this->nodeResolver->clearCache();

			$scan->setMessage(sprintf('Hashed %d of %d files', $scan->getHashedFiles() + $scan->getErrorFiles(), max(1, $scan->getProcessedFiles())));
			if (!$this->stillActive((int)$scan->getId())) {
				return false;
			}
			$this->save($scan);
		}

		return $this->fileMapper->findPending(1) === [];
	}

	private function hashOne(FileEntry $entry, Scan $scan): void {
		$node = $this->nodeResolver->resolve($entry);
		if ($node === null) {
			$entry->setStatus(FileEntry::STATUS_SKIPPED);
			$entry->setError('File is no longer available');
			$entry->setUpdatedAt(time());
			$this->fileMapper->update($entry);
			$scan->setErrorFiles($scan->getErrorFiles() + 1);
			return;
		}

		$result = $this->hashService->hashEntry($entry, $node);
		$entry->setSize($result['size']);
		$entry->setMtime($result['mtime']);
		$entry->setHashExact($result['hashExact']);
		$entry->setHashImage($result['hashImage']);
		$entry->setHashDoc($result['hashDoc']);
		$entry->setHashArchive($result['hashArchive']);
		$entry->setHashMedia($result['hashMedia']);
		$entry->setMetaArray($result['meta']);
		$entry->setError($result['error']);
		$entry->setStatus($result['error'] === null ? FileEntry::STATUS_READY : FileEntry::STATUS_ERROR);
		$entry->setUpdatedAt(time());
		$this->fileMapper->update($entry);

		if ($result['error'] === null) {
			$scan->setHashedFiles($scan->getHashedFiles() + 1);
		} else {
			$scan->setErrorFiles($scan->getErrorFiles() + 1);
		}
	}

	private function stillActive(int $scanId): bool {
		$scan = $this->scanMapper->find($scanId);
		return $scan !== null && $scan->isActive();
	}

	private function save(Scan $scan): void {
		$scan->setUpdatedAt(time());
		$this->scanMapper->update($scan);
	}

	public function cancel(int $scanId): void {
		$this->scanMapper->cancel($scanId);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function stats(): array {
		$memberCount = $this->groupMapper->sumMemberCount();
		$groups = $this->groupMapper->countOpen();
		$last = $this->scanMapper->findLastFinished();
		return [
			'filesIndexed' => $this->fileMapper->countReady(),
			'filesTotal' => $this->fileMapper->countAll(),
			'bytesIndexed' => $this->fileMapper->sumReadySize(),
			'groups' => $groups,
			'duplicateFiles' => max(0, $memberCount - $groups),
			'reclaimable' => $this->groupMapper->sumWasted(),
			'byType' => $this->groupMapper->countsByType(),
			'fileStatus' => $this->fileMapper->countByStatus(),
			'lastScan' => $last !== null ? $this->serializeScan($last) : null,
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public function serializeScan(Scan $scan): array {
		return [
			'id' => (int)$scan->getId(),
			'scope' => $scan->getScope(),
			'userId' => $scan->getUserId(),
			'status' => $scan->getStatus(),
			'active' => $scan->isActive(),
			'cursor' => (int)$scan->getCursor(),
			'totalFiles' => (int)$scan->getTotalFiles(),
			'processedFiles' => (int)$scan->getProcessedFiles(),
			'hashedFiles' => (int)$scan->getHashedFiles(),
			'errorFiles' => (int)$scan->getErrorFiles(),
			'groupCount' => (int)$scan->getGroupCount(),
			'reclaimable' => (int)$scan->getReclaimable(),
			'message' => $scan->getMessage(),
			'force' => (bool)($scan->getOptionsArray()['force'] ?? false),
			'automatic' => (bool)($scan->getOptionsArray()['automatic'] ?? false),
			'startedAt' => $scan->getStartedAt(),
			'finishedAt' => $scan->getFinishedAt(),
			'createdAt' => (int)$scan->getCreatedAt(),
			'updatedAt' => (int)$scan->getUpdatedAt(),
		];
	}

	public function autoScanDue(): bool {
		$interval = $this->settings->getString('auto_scan');
		if ($interval === 'off' || $this->scanMapper->hasActive()) {
			return false;
		}
		$last = $this->scanMapper->findLastFinished();
		if ($last === null) {
			return true;
		}
		$seconds = $interval === 'daily' ? 86400 : 604800;
		return time() - (int)$last->getFinishedAt() >= $seconds;
	}

	public function clearIndex(): void {
		$this->scanMapper->cancelActive();
		$this->memberMapper->deleteAll();
		$this->groupMapper->deleteAll();
		$this->fileMapper->deleteAll();
		$this->dismissedMapper->deleteAll();
	}
}
