<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DupFinderPlus\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<Dismissed>
 */
class DismissedMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'dupfinder_dismissed', Dismissed::class);
	}

	public function isDismissed(string $signature): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from($this->getTableName())
			->where($qb->expr()->eq('signature', $qb->createNamedParameter($signature)))
			->setMaxResults(1);
		return $qb->executeQuery()->fetchOne() !== false;
	}

	/**
	 * @return array<string, true>
	 */
	public function getAllSignatures(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('signature')->from($this->getTableName());
		$result = [];
		foreach ($qb->executeQuery()->fetchAll() as $row) {
			$result[(string)$row['signature']] = true;
		}
		return $result;
	}

	public function add(string $type, string $signature): void {
		if ($this->isDismissed($signature)) {
			return;
		}
		$entry = new Dismissed();
		$entry->setType($type);
		$entry->setSignature($signature);
		$entry->setCreatedAt(time());
		try {
			$this->insert($entry);
		} catch (\Throwable) {
			// Unique constraint race: another request already dismissed this group.
		}
	}

	public function deleteAll(): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())->executeStatement();
	}

	public function pruneOlderThan(int $days): int {
		if ($days <= 0) {
			return 0;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->lt('created_at', $qb->createNamedParameter(time() - $days * 86400, IQueryBuilder::PARAM_INT)));
		return $qb->executeStatement();
	}
}
