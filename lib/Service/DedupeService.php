<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DupFinderPlus\Service;

use InvalidArgumentException;
use OCA\DupFinderPlus\Db\FileEntry;
use OCA\DupFinderPlus\Db\FileEntryMapper;
use OCA\DupFinderPlus\Db\Group;
use OCA\DupFinderPlus\Db\GroupMapper;
use OCA\DupFinderPlus\Db\GroupMemberMapper;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\IDBConnection;
use OCP\ITagManager;
use OCP\Share\IManager as IShareManager;
use Psr\Log\LoggerInterface;

class DedupeService {
	/** Share type ids supported by Nextcloud 28+; unknown providers are skipped. */
	private const SHARE_TYPES = [0, 1, 2, 3, 4, 6, 7, 8, 9, 10, 12, 15, 16, 17];

	public function __construct(
		private GroupMapper $groupMapper,
		private GroupMemberMapper $memberMapper,
		private FileEntryMapper $fileMapper,
		private NodeResolver $nodeResolver,
		private GroupingService $groupingService,
		private AuditService $auditService,
		private IShareManager $shareManager,
		private ITagManager $tagManager,
		private IDBConnection $db,
		private SettingsService $settings,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Remove the given duplicates from a group, keeping one file.
	 *
	 * @param int[] $deleteFileIds empty means every member except the keeper
	 * @param int[] $excludeFileIds members that must be kept even when they are not the keeper
	 * @return array<string, mixed>
	 */
	public function dedupeGroup(
		int $groupId,
		array $deleteFileIds,
		?int $keepFileId,
		string $actor,
		bool $dryRun = false,
		array $excludeFileIds = [],
	): array {
		$group = $this->groupMapper->find($groupId);
		if ($group === null) {
			throw new InvalidArgumentException('Duplicate group not found');
		}

		$members = $this->memberMapper->findByGroup($groupId);
		$memberIds = array_map(static fn ($member) => (int)$member->getFileId(), $members);
		$keeperId = $keepFileId ?? (int)$group->getKeeperFileId();
		if (!in_array($keeperId, $memberIds, true)) {
			throw new InvalidArgumentException('The file to keep is not part of this group');
		}

		$excluded = [];
		foreach ($excludeFileIds as $excludedId) {
			$excluded[(int)$excludedId] = true;
		}

		$requested = array_values(array_unique(array_map('intval', $deleteFileIds)));
		$toDelete = [];
		foreach (($requested !== [] ? $requested : $memberIds) as $fileId) {
			if ($fileId !== $keeperId && !isset($excluded[$fileId]) && in_array($fileId, $memberIds, true)) {
				$toDelete[] = $fileId;
			}
		}

		$entries = $this->fileMapper->findByIds($memberIds);
		$keeperEntry = $entries[$keeperId] ?? null;
		if (!$keeperEntry instanceof FileEntry) {
			throw new InvalidArgumentException('The file to keep is no longer indexed');
		}
		$keeperNode = $this->nodeResolver->resolve($keeperEntry);
		if (!$keeperNode instanceof Node) {
			throw new InvalidArgumentException('The file to keep cannot be accessed');
		}

		$summary = [
			'groupId' => $groupId,
			'dryRun' => $dryRun,
			'keeper' => $this->describeEntry($keeperEntry),
			'deleted' => [],
			'errors' => [],
			'bytesFreed' => 0,
			'sharesTransferred' => 0,
			'tagsTransferred' => 0,
		];
		$deletedFileIds = [];

		foreach ($toDelete as $fileId) {
			$entry = $entries[$fileId] ?? null;
			if (!$entry instanceof FileEntry) {
				continue;
			}
			$node = $this->nodeResolver->resolve($entry);
			if (!$node instanceof Node) {
				$summary['errors'][] = ['fileId' => $fileId, 'name' => $entry->getName(), 'error' => 'File cannot be accessed'];
				continue;
			}
			if ((int)$node->getSize() !== (int)$entry->getSize() || (int)$node->getMTime() !== (int)$entry->getMtime()) {
				$summary['errors'][] = ['fileId' => $fileId, 'name' => $entry->getName(), 'error' => 'File changed since it was scanned. Rescan before deleting.'];
				continue;
			}

			$sameOwner = $entry->getUserId() !== null && $entry->getUserId() === $keeperEntry->getUserId();
			$transferSharesEnabled = $this->settings->getBool('transfer_shares');
			$sharesTransferred = 0;
			$tagsTransferred = 0;

			if (!$sameOwner && $transferSharesEnabled && $this->hasAnyShare($fileId)) {
				$summary['errors'][] = [
					'fileId' => $fileId,
					'name' => $entry->getName(),
					'error' => 'This copy is shared and belongs to another user; it was kept so the share is not lost.',
				];
				continue;
			}

			if (!$dryRun) {
				if ($sameOwner && $transferSharesEnabled && $this->hasAnyShare($fileId)) {
					$shareResult = $this->transferShares((string)$entry->getUserId(), $node, $keeperNode, $entry);
					$sharesTransferred = $shareResult['transferred'];
					if ($shareResult['failed'] > 0 || $this->hasAnyShare($fileId)) {
						$summary['errors'][] = [
							'fileId' => $fileId,
							'name' => $entry->getName(),
							'error' => 'A share could not be transferred; the file was kept so the share is not lost.',
						];
						continue;
					}
				}
				if ($sameOwner && $this->settings->getBool('transfer_tags')) {
					$tagsTransferred = $this->transferTags((string)$entry->getUserId(), $fileId, $keeperId);
				}

				try {
					$node->delete();
				} catch (NotFoundException) {
					// Already gone: remove it from the index below.
				} catch (\Throwable $e) {
					$summary['errors'][] = ['fileId' => $fileId, 'name' => $entry->getName(), 'error' => $e->getMessage()];
					$this->logger->warning('Duplicate Finder Plus: unable to delete {file}: {error}', [
						'file' => $fileId,
						'error' => $e->getMessage(),
					]);
					continue;
				}
				$this->fileMapper->deleteByFileId($fileId);
				$deletedFileIds[] = $fileId;
			}

			$summary['deleted'][] = $this->describeEntry($entry);
			$summary['bytesFreed'] += max(0, (int)$entry->getSize());
			$summary['sharesTransferred'] += $sharesTransferred;
			$summary['tagsTransferred'] += $tagsTransferred;

			if (!$dryRun) {
				$this->auditService->log(
					'file-trashed',
					$groupId,
					$fileId,
					$keeperId,
					$actor,
					[
						'name' => $entry->getName(),
						'path' => $entry->getPath(),
						'owner' => $entry->getUserId(),
						'size' => (int)$entry->getSize(),
						'sharesTransferred' => $sharesTransferred,
						'tagsTransferred' => $tagsTransferred,
					]
				);
			}
		}

		if (!$dryRun) {
			// A file can belong to several groups (for example an exact pair that
			// is also part of a perceptual image group), so refresh every group
			// that contained a removed file.
			$affected = $deletedFileIds !== []
				? $this->memberMapper->findGroupIdsByFileIds($deletedFileIds)
				: [];
			$affected[] = $groupId;
			$affected = array_values(array_unique($affected));
			$remainingGroupId = null;
			foreach ($affected as $affectedId) {
				$result = $this->groupingService->refreshGroup($affectedId);
				if ($affectedId === $groupId) {
					$remainingGroupId = $result;
				}
			}
			$summary['remainingGroupId'] = $remainingGroupId;
			$this->auditService->log('group-deduped', $groupId, null, $keeperId, $actor, [
				'removed' => count($summary['deleted']),
				'errors' => count($summary['errors']),
				'bytesFreed' => $summary['bytesFreed'],
			]);
		}

		return $summary;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function describeEntry(FileEntry $entry): array {
		return [
			'fileId' => (int)$entry->getFileId(),
			'name' => $entry->getName(),
			'path' => $entry->getPath(),
			'user' => $entry->getUserId(),
			'size' => (int)$entry->getSize(),
			'mtime' => (int)$entry->getMtime(),
			'mime' => $entry->getMime(),
		];
	}

	/**
	 * Move every share that points at the duplicate to the file that is kept.
	 * Shares are listed through the public manager API for every share type.
	 *
	 * @return array{transferred: int, failed: int}
	 */
	private function transferShares(string $ownerUserId, Node $duplicate, Node $keeper, FileEntry $entry): array {
		$shares = [];
		foreach (self::SHARE_TYPES as $shareType) {
			try {
				foreach ($this->shareManager->getSharesBy($ownerUserId, $shareType, $duplicate, true, 500, 0) as $share) {
					$shares[] = $share;
				}
			} catch (\Throwable) {
				// Provider for this share type is not installed.
			}
		}

		$transferred = 0;
		$failed = 0;
		$seen = [];
		foreach ($shares as $share) {
			try {
				$shareId = (string)$share->getId();
				if (isset($seen[$shareId])) {
					continue;
				}
				$seen[$shareId] = true;
				if ($share->getNodeId() === $keeper->getId()) {
					continue;
				}
				$share->setNode($keeper);
				$this->shareManager->updateShare($share);
				$transferred++;
			} catch (\Throwable $e) {
				$failed++;
				$this->logger->warning('Duplicate Finder Plus: cannot transfer a share for {file}: {error}', [
					'file' => $entry->getFileId(),
					'error' => $e->getMessage(),
				]);
			}
		}
		return ['transferred' => $transferred, 'failed' => $failed];
	}

	private function hasAnyShare(int $fileId): bool {
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->select('id')
				->from('share')
				->where($qb->expr()->eq('file_source', $qb->createNamedParameter($fileId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
				->setMaxResults(1);
			return $qb->executeQuery()->fetchOne() !== false;
		} catch (\Throwable) {
			// If share state cannot be checked, be conservative and keep the file.
			return true;
		}
	}

	private function transferTags(string $userId, int $duplicateId, int $keeperId): int {
		try {
			$tags = $this->tagManager->load('files', [], false, $userId);
			if ($tags === null) {
				return 0;
			}
			$byObject = $tags->getTagsForObjects([$duplicateId]);
			if (!is_array($byObject)) {
				return 0;
			}
			$tagList = $byObject[$duplicateId] ?? [];
			$tagList = array_values(array_filter($tagList, static fn ($tag) => is_string($tag) && $tag !== ''));
			if ($tagList === []) {
				return 0;
			}
			$tags->addMultiple($tagList, false, $keeperId);
			return count($tagList);
		} catch (\Throwable $e) {
			$this->logger->debug('Duplicate Finder Plus: cannot transfer tags: {error}', ['error' => $e->getMessage()]);
			return 0;
		}
	}

	public function ignoreGroup(Group $group, string $actor): void {
		$this->groupingService->ignoreGroup($group);
		$this->auditService->log('group-ignored', (int)$group->getId(), null, null, $actor, [
			'type' => $group->getType(),
			'signature' => $group->getSignature(),
		]);
	}
}
