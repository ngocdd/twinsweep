<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DupFinderPlus\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<FileEntry>
 */
class FileEntryMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'dupfinder_files', FileEntry::class);
	}

	public function findByFileId(int $fileId): ?FileEntry {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * @param int[] $fileIds
	 * @return array<int, array<string, mixed>> keyed by file id
	 */
	public function findExisting(array $fileIds): array {
		$result = [];
		foreach (array_chunk($fileIds, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('file_id', 'size', 'mtime', 'status')
				->from($this->getTableName())
				->where($qb->expr()->in('file_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			$rows = $qb->executeQuery()->fetchAll();
			foreach ($rows as $row) {
				$result[(int)$row['file_id']] = $row;
			}
		}
		return $result;
	}

	/**
	 * @return FileEntry[]
	 */
	public function findPending(int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('status', $qb->createNamedParameter(FileEntry::STATUS_PENDING)))
			->orderBy('id', 'ASC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	/**
	 * @param int[] $fileIds
	 * @return array<int, FileEntry> keyed by file id
	 */
	public function findByIds(array $fileIds): array {
		$result = [];
		foreach (array_chunk($fileIds, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')
				->from($this->getTableName())
				->where($qb->expr()->in('file_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			foreach ($this->findEntities($qb) as $entity) {
				$result[(int)$entity->getFileId()] = $entity;
			}
		}
		return $result;
	}

	public function countReady(): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))
			->from($this->getTableName())
			->where($qb->expr()->eq('status', $qb->createNamedParameter(FileEntry::STATUS_READY)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	public function countAll(): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))->from($this->getTableName());
		return (int)$qb->executeQuery()->fetchOne();
	}

	public function sumReadySize(): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->sum('size'))
			->from($this->getTableName())
			->where($qb->expr()->eq('status', $qb->createNamedParameter(FileEntry::STATUS_READY)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	/**
	 * @return array<string, int>
	 */
	public function countByStatus(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('status')
			->selectAlias($qb->func()->count('id'), 'cnt')
			->from($this->getTableName())
			->groupBy('status');
		$result = [];
		foreach ($qb->executeQuery()->fetchAll() as $row) {
			$result[(string)$row['status']] = (int)$row['cnt'];
		}
		return $result;
	}

	/**
	 * Fetch the columns required for grouping. Files that no longer exist in the
	 * file cache are skipped so stale index rows can never create a group.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function findHashRows(string $hashColumn, bool $onlyReady = true): array {
		$allowed = ['hash_exact', 'hash_image', 'hash_doc', 'hash_archive', 'hash_media'];
		if (!in_array($hashColumn, $allowed, true)) {
			throw new \InvalidArgumentException('Unknown hash column ' . $hashColumn);
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('f.file_id', 'f.user_id', 'f.path', 'f.name', 'f.size', 'f.mtime', 'f.meta', 'f.' . $hashColumn)
			->from($this->getTableName(), 'f')
			->innerJoin('f', 'filecache', 'c', $qb->expr()->eq('c.fileid', 'f.file_id'))
			->where($qb->expr()->isNotNull('f.' . $hashColumn));
		if ($onlyReady) {
			$qb->andWhere($qb->expr()->eq('f.status', $qb->createNamedParameter(FileEntry::STATUS_READY)));
		}
		return $qb->executeQuery()->fetchAll();
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public function findRowsByHash(string $hashColumn, array $hashes): array {
		$allowed = ['hash_exact', 'hash_image', 'hash_doc', 'hash_archive', 'hash_media'];
		if (!in_array($hashColumn, $allowed, true)) {
			throw new \InvalidArgumentException('Unknown hash column ' . $hashColumn);
		}
		$result = [];
		foreach (array_chunk($hashes, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('f.file_id', 'f.user_id', 'f.size', 'f.mtime', 'f.meta', 'f.' . $hashColumn)
				->from($this->getTableName(), 'f')
				->innerJoin('f', 'filecache', 'c', $qb->expr()->eq('c.fileid', 'f.file_id'))
				->where($qb->expr()->in('f.' . $hashColumn, $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)));
			foreach ($qb->executeQuery()->fetchAll() as $row) {
				$result[] = $row;
			}
		}
		return $result;
	}

	/**
	 * Hash values that appear more than once. Used to avoid loading singleton
	 * rows into memory when building exact groups.
	 *
	 * @return string[]
	 */
	public function findDuplicateHashes(string $hashColumn): array {
		$allowed = ['hash_exact', 'hash_image', 'hash_doc', 'hash_archive', 'hash_media'];
		if (!in_array($hashColumn, $allowed, true)) {
			throw new \InvalidArgumentException('Unknown hash column ' . $hashColumn);
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select($hashColumn)
			->selectAlias($qb->func()->count('id'), 'cnt')
			->from($this->getTableName())
			->where($qb->expr()->isNotNull($hashColumn))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter(FileEntry::STATUS_READY)))
			->groupBy($hashColumn)
			->having($qb->expr()->gt($qb->func()->count('id'), $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)));
		$hashes = [];
		foreach ($qb->executeQuery()->fetchAll() as $row) {
			$hashes[] = (string)$row[$hashColumn];
		}
		return $hashes;
	}

	public function deleteAll(): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())->executeStatement();
	}

	public function deleteByFileId(int $fileId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	/**
	 * Remove index rows whose file id no longer exists in the file cache.
	 */
	public function pruneMissing(): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('f.file_id')
			->from($this->getTableName(), 'f')
			->leftJoin('f', 'filecache', 'c', $qb->expr()->eq('c.fileid', 'f.file_id'))
			->where($qb->expr()->isNull('c.fileid'))
			->setMaxResults(5000);
		$ids = array_map(static fn (array $row) => (int)$row['file_id'], $qb->executeQuery()->fetchAll());
		if ($ids === []) {
			return 0;
		}
		foreach (array_chunk($ids, 500) as $chunk) {
			$del = $this->db->getQueryBuilder();
			$del->delete($this->getTableName())
				->where($del->expr()->in('file_id', $del->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->executeStatement();
		}
		return count($ids);
	}
}
