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
 * @template-extends QBMapper<Scan>
 */
class ScanMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'dupfinder_scans', Scan::class);
	}

	public function find(int $id): ?Scan {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * @return Scan[]
	 */
	public function findActive(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->in('status', $qb->createNamedParameter([
				Scan::STATUS_QUEUED,
				Scan::STATUS_COLLECTING,
				Scan::STATUS_HASHING,
				Scan::STATUS_GROUPING,
			], IQueryBuilder::PARAM_STR_ARRAY)))
			->orderBy('id', 'ASC')
			->setMaxResults(3);
		return $this->findEntities($qb);
	}

	/**
	 * @return Scan[]
	 */
	public function findLatest(int $limit = 20): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->orderBy('id', 'DESC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	public function findLastFinished(): ?Scan {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('status', $qb->createNamedParameter(Scan::STATUS_DONE)))
			->orderBy('finished_at', 'DESC')
			->setMaxResults(1);
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	public function cancel(int $id): void {
		$scan = $this->find($id);
		if ($scan === null || !$scan->isActive()) {
			return;
		}
		$scan->setStatus(Scan::STATUS_CANCELLED);
		$scan->setFinishedAt(time());
		$scan->setUpdatedAt(time());
		$this->update($scan);
	}

	public function cancelActive(): void {
		foreach ($this->findActive() as $scan) {
			$this->cancel((int)$scan->getId());
		}
	}

	public function hasActive(): bool {
		return $this->findActive() !== [];
	}
}
