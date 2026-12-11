<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DupFinderPlus\Service;

use OCA\DupFinderPlus\Db\FileEntry;
use OCA\DupFinderPlus\Db\FileEntryMapper;
use OCA\DupFinderPlus\Db\Scan;
use OCP\DB\QueryBuilder\ICompositeExpression;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Reads the file cache in stable file-id order. Only real files are collected;
 * trash, versions, previews and app data are skipped.
 */
class FileScanner {
	public function __construct(
		private IDBConnection $db,
		private FileEntryMapper $fileMapper,
		private SettingsService $settings,
		private IConfig $config,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @return array{done: bool, processed: int, lastFileId: int}
	 */
	public function collectBatch(Scan $scan, int $limit): array {
		$cursor = (int)$scan->getCursor();
		$options = $scan->getOptionsArray();
		$force = (bool)($options['force'] ?? false);
		$targets = $this->storageTargets($scan);

		if ($targets === []) {
			return ['done' => true, 'processed' => 0, 'lastFileId' => $cursor];
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('f.fileid', 'f.storage', 'f.path', 'f.name', 'f.size', 'f.unencrypted_size', 'f.mtime', 'm.mimetype')
			->from('filecache', 'f')
			->innerJoin('f', 'mimetypes', 'm', $qb->expr()->eq('m.id', 'f.mimetype'))
			->where($qb->expr()->gt('f.fileid', $qb->createNamedParameter($cursor, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->neq('m.mimetype', $qb->createNamedParameter('httpd/unix-directory')))
			->andWhere($qb->expr()->gte('f.size', $qb->createNamedParameter(max(0, $this->settings->getInt('min_size')), IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->notLike('f.name', $qb->createNamedParameter('%.part')))
			->andWhere($this->targetCondition($qb, $targets))
			->orderBy('f.fileid', 'ASC')
			->setMaxResults($limit);

		foreach ([
			'files_trashbin/%', '%/files_trashbin/%',
			'files_versions/%', '%/files_versions/%',
			'%/__groupfolders/%/trash/%', '%/__groupfolders/%/versions/%',
			'%/appdata_%', 'appdata_%',
		] as $excluded) {
			$qb->andWhere($qb->expr()->notLike('f.path', $qb->createNamedParameter($excluded)));
		}

		$retentionDays = $this->settings->getInt('retention_days');
		if ($retentionDays > 0) {
			$qb->andWhere($qb->expr()->lte('f.mtime', $qb->createNamedParameter(time() - $retentionDays * 86400, IQueryBuilder::PARAM_INT)));
		}

		$rows = $qb->executeQuery()->fetchAll();
		$processed = count($rows);
		$lastFileId = $processed > 0 ? (int)$rows[$processed - 1]['fileid'] : $cursor;

		if ($processed === 0) {
			return ['done' => true, 'processed' => 0, 'lastFileId' => $lastFileId];
		}

		$byNumeric = [];
		foreach ($targets as $target) {
			$byNumeric[$target['numeric']] = $target;
		}

		$fileIds = array_map(static fn (array $row) => (int)$row['fileid'], $rows);
		$existing = $this->fileMapper->findByIds($fileIds);
		$now = time();

		$this->db->beginTransaction();
		try {
			foreach ($rows as $row) {
				$fileId = (int)$row['fileid'];
				$unencryptedSize = (int)($row['unencrypted_size'] ?? 0);
				$size = $unencryptedSize > 0 ? $unencryptedSize : max(0, (int)$row['size']);
				$mtime = (int)$row['mtime'];
				$target = $byNumeric[(int)$row['storage']] ?? null;

				$entry = $existing[$fileId] ?? null;
				if ($entry instanceof FileEntry) {
					$contentUnchanged = (int)$entry->getSize() === $size
						&& (int)$entry->getMtime() === $mtime
						&& $entry->getStatus() === FileEntry::STATUS_READY;
					if ($contentUnchanged && !$force) {
						// Renames and moves keep the same file id and content; only
						// refresh the metadata without reading the file again.
						$metadataChanged = $entry->getPath() !== (string)$row['path']
							|| $entry->getName() !== (string)$row['name']
							|| $entry->getMime() !== (string)$row['mimetype']
							|| $entry->getUserId() !== ($target['user'] ?? null)
							|| (int)$entry->getStorageId() !== (int)$row['storage'];
						if ($metadataChanged) {
							$entry->setUserId($target['user'] ?? null);
							$entry->setStorageId((int)$row['storage']);
							$entry->setPath((string)$row['path']);
							$entry->setName((string)$row['name']);
							$entry->setMime((string)$row['mimetype']);
							$entry->setUpdatedAt($now);
							$this->fileMapper->update($entry);
						}
						continue;
					}
					$entry->setUserId($target['user'] ?? null);
					$entry->setStorageId((int)$row['storage']);
					$entry->setPath((string)$row['path']);
					$entry->setName((string)$row['name']);
					$entry->setMime((string)$row['mimetype']);
					$entry->setSize($size);
					$entry->setMtime($mtime);
					$entry->setStatus(FileEntry::STATUS_PENDING);
					$entry->setError(null);
					$entry->setHashExact(null);
					$entry->setHashImage(null);
					$entry->setHashDoc(null);
					$entry->setHashArchive(null);
					$entry->setHashMedia(null);
					$entry->setMeta(null);
					$entry->setUpdatedAt($now);
					$this->fileMapper->update($entry);
					continue;
				}

				$entry = new FileEntry();
				$entry->setFileId($fileId);
				$entry->setUserId($target['user'] ?? null);
				$entry->setStorageId((int)$row['storage']);
				$entry->setPath((string)$row['path']);
				$entry->setName((string)$row['name']);
				$entry->setMime((string)$row['mimetype']);
				$entry->setSize($size);
				$entry->setMtime($mtime);
				$entry->setStatus(FileEntry::STATUS_PENDING);
				$entry->setCreatedAt($now);
				$entry->setUpdatedAt($now);
				$this->fileMapper->insert($entry);
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			$this->logger->error('Duplicate Finder Plus: collecting files failed: {error}', ['error' => $e->getMessage()]);
			throw $e;
		}

		return [
			'done' => $processed < $limit,
			'processed' => $processed,
			'lastFileId' => $lastFileId,
		];
	}

	/**
	 * @param array<int, array{numeric: int, pattern: string, user: ?string}> $targets
	 */
	private function targetCondition(IQueryBuilder $qb, array $targets): ICompositeExpression {
		$conditions = [];
		foreach ($targets as $target) {
			$conditions[] = $qb->expr()->andX(
				$qb->expr()->eq('f.storage', $qb->createNamedParameter($target['numeric'], IQueryBuilder::PARAM_INT)),
				$qb->expr()->like('f.path', $qb->createNamedParameter($target['pattern']))
			);
		}
		return $qb->expr()->orX(...$conditions);
	}

	/**
	 * Enumerate every storage that should be scanned, with the path prefix that
	 * contains user visible files in that storage.
	 *
	 * @return array<int, array{numeric: int, pattern: string, user: ?string}>
	 */
	private function storageTargets(Scan $scan): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('numeric_id', 'id')->from('storages');
		$rows = $qb->executeQuery()->fetchAll();

		$dataDirectory = rtrim((string)$this->config->getSystemValue('datadirectory', ''), '/');
		$rootStorageId = $dataDirectory !== '' ? 'local::' . $dataDirectory : '';

		$includeGroupFolders = $this->settings->getBool('scan_groupfolders');
		$includeExternal = $this->settings->getBool('scan_external');
		$scopeUser = $scan->getScope() === 'user' ? $scan->getUserId() : null;

		$targets = [];
		foreach ($rows as $row) {
			$numeric = (int)$row['numeric_id'];
			$identifier = (string)$row['id'];
			if ($identifier === '' || str_starts_with($identifier, 'shared::')) {
				continue;
			}
			// The root data storage holds appdata and possibly legacy group folders.
			if ($rootStorageId !== '' && rtrim($identifier, '/') === $rootStorageId) {
				if ($includeGroupFolders && $scopeUser === null) {
					$targets[] = ['numeric' => $numeric, 'pattern' => '__groupfolders/%/files/%', 'user' => null];
				}
				continue;
			}
			if (str_contains($identifier, 'appdata_')) {
				continue;
			}

			$user = null;
			if (preg_match('/^home::(.+)$/', $identifier, $m) === 1) {
				$user = $m[1];
			} elseif (preg_match('/^object::user:(.+)$/', $identifier, $m) === 1) {
				$user = $m[1];
			}

			if ($user !== null) {
				if ($scopeUser !== null && $scopeUser !== $user) {
					continue;
				}
				$targets[] = ['numeric' => $numeric, 'pattern' => 'files/%', 'user' => $user];
				continue;
			}

			$isGroupFolder = str_starts_with($identifier, 'object::groupfolder:')
				|| preg_match('#/__groupfolders/\d+(?:/|$)#', $identifier) === 1;
			if ($isGroupFolder) {
				if ($includeGroupFolders && $scopeUser === null) {
					$targets[] = ['numeric' => $numeric, 'pattern' => 'files/%', 'user' => null];
				}
				continue;
			}

			if ($includeExternal && $scopeUser === null) {
				$targets[] = ['numeric' => $numeric, 'pattern' => '%', 'user' => null];
			}
		}

		return $targets;
	}
}
