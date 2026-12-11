<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DupFinderPlus\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<AuditEntry>
 */
class AuditMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'dupfinder_audit', AuditEntry::class);
	}

	public function getLastHash(): string {
		$qb = $this->db->getQueryBuilder();
		$qb->select('hash')
			->from($this->getTableName())
			->orderBy('id', 'DESC')
			->setMaxResults(1);
		$value = $qb->executeQuery()->fetchOne();
		return is_string($value) && $value !== '' ? $value : str_repeat('0', 64);
	}

	/**
	 * @return AuditEntry[]
	 */
	public function findRecent(int $limit = 100): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->orderBy('id', 'DESC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	public function count(): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))->from($this->getTableName());
		return (int)$qb->executeQuery()->fetchOne();
	}

	public function deleteAll(): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())->executeStatement();
	}
}
