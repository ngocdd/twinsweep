<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DupFinderPlus\Service;

use OCA\DupFinderPlus\Db\FileEntry;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IGroupManager;
use Psr\Log\LoggerInterface;

/**
 * Resolves a file id to a Node even when the file belongs to another user or to
 * a group folder. Mounts are initialised on demand for a user that can see the
 * file, then the node is looked up in that user's folder.
 */
class NodeResolver {
	/** @var array<int, File|null> */
	private array $cache = [];
	/** @var string[]|null */
	private ?array $adminUsers = null;
	/** @var array<int, string[]> */
	private array $groupFolderUsersCache = [];

	public function __construct(
		private IRootFolder $rootFolder,
		private IGroupManager $groupManager,
		private IDBConnection $db,
		private LoggerInterface $logger,
	) {
	}

	public function resolve(FileEntry $entry): ?File {
		$fileId = (int)$entry->getFileId();
		if (array_key_exists($fileId, $this->cache)) {
			return $this->cache[$fileId];
		}

		$node = $this->resolveFor($fileId, $entry->getUserId());
		if ($node === null) {
			$node = $this->resolveRoot($fileId);
		}
		if ($node === null) {
			foreach ($this->candidateUsers($entry) as $userId) {
				$node = $this->resolveFor($fileId, $userId);
				if ($node !== null) {
					break;
				}
			}
		}

		$this->cache[$fileId] = $node;
		return $node;
	}

	/**
	 * Release resolved nodes; long scans would otherwise retain one Node per file.
	 */
	public function clearCache(): void {
		$this->cache = [];
	}

	private function resolveFor(int $fileId, ?string $userId): ?File {
		if ($userId === null || $userId === '') {
			return null;
		}
		try {
			$folder = $this->rootFolder->getUserFolder($userId);
			foreach ($folder->getById($fileId) as $node) {
				if ($node instanceof File) {
					return $node;
				}
			}
		} catch (\Throwable $e) {
			$this->logger->debug('Duplicate Finder Plus: cannot resolve file {file} for {user}: {error}', [
				'file' => $fileId,
				'user' => $userId,
				'error' => $e->getMessage(),
			]);
		}
		return null;
	}

	private function resolveRoot(int $fileId): ?File {
		try {
			foreach ($this->rootFolder->getById($fileId) as $node) {
				if ($node instanceof File) {
					return $node;
				}
			}
		} catch (\Throwable) {
		}
		return null;
	}

	/**
	 * @return string[]
	 */
	private function candidateUsers(FileEntry $entry): array {
		$users = [];
		$seen = [];

		foreach ($this->adminUsers() as $uid) {
			if (!isset($seen[$uid])) {
				$seen[$uid] = true;
				$users[] = $uid;
			}
		}

		foreach ($this->groupFolderUsers($entry) as $uid) {
			if (!isset($seen[$uid])) {
				$seen[$uid] = true;
				$users[] = $uid;
			}
		}

		return $users;
	}

	/**
	 * @return string[]
	 */
	private function adminUsers(): array {
		if ($this->adminUsers !== null) {
			return $this->adminUsers;
		}
		$this->adminUsers = [];
		$adminGroup = $this->groupManager->get('admin');
		if ($adminGroup !== null) {
			foreach ($adminGroup->getUsers() as $user) {
				$this->adminUsers[] = $user->getUID();
				if (count($this->adminUsers) >= 5) {
					break;
				}
			}
		}
		return $this->adminUsers;
	}

	/**
	 * @return string[]
	 */
	private function groupFolderUsers(FileEntry $entry): array {
		$storageId = (int)$entry->getStorageId();
		if (isset($this->groupFolderUsersCache[$storageId])) {
			return $this->groupFolderUsersCache[$storageId];
		}
		$this->groupFolderUsersCache[$storageId] = $this->loadGroupFolderUsers($storageId);
		return $this->groupFolderUsersCache[$storageId];
	}

	/**
	 * @return string[]
	 */
	private function loadGroupFolderUsers(int $storageId): array {
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->select('id')
				->from('storages')
				->where($qb->expr()->eq('numeric_id', $qb->createNamedParameter($storageId, IQueryBuilder::PARAM_INT)));
			$storageIdentifier = $qb->executeQuery()->fetchOne();
			if (!is_string($storageIdentifier)) {
				return [];
			}
			if (preg_match('/groupfolder:(\d+)\./', $storageIdentifier, $m) !== 1
				&& preg_match('#__groupfolders/(\d+)(?:/|$)#', $storageIdentifier, $m) !== 1) {
				return [];
			}
			$folderId = (int)$m[1];

			$qb = $this->db->getQueryBuilder();
			$qb->selectDistinct('u.uid')
				->from('group_user', 'u')
				->innerJoin('u', 'group_folders_groups', 'g', $qb->expr()->eq('g.group_id', 'u.gid'))
				->where($qb->expr()->eq('g.folder_id', $qb->createNamedParameter($folderId, IQueryBuilder::PARAM_INT)))
				->setMaxResults(5);
			$rows = $qb->executeQuery()->fetchAll();
			return array_map(static fn (array $row) => (string)$row['uid'], $rows);
		} catch (\Throwable) {
			// Group folders not installed or ACL tables missing.
			return [];
		}
	}
}
