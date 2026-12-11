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
 * @template-extends QBMapper<Group>
 */
class GroupMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'dupfinder_groups', Group::class);
	}

	public function find(int $id): ?Group {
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
	 * @return Group[]
	 */
	public function findOpen(?string $type, int $limit, int $offset): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('status', $qb->createNamedParameter(Group::STATUS_OPEN)))
			->orderBy('wasted_size', 'DESC')
			->addOrderBy('id', 'ASC')
			->setMaxResults($limit)
			->setFirstResult($offset);
		if ($type !== null && $type !== '') {
			$qb->andWhere($qb->expr()->eq('type', $qb->createNamedParameter($type)));
		}
		return $this->findEntities($qb);
	}

	public function countOpen(?string $type = null): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))
			->from($this->getTableName())
			->where($qb->expr()->eq('status', $qb->createNamedParameter(Group::STATUS_OPEN)));
		if ($type !== null && $type !== '') {
			$qb->andWhere($qb->expr()->eq('type', $qb->createNamedParameter($type)));
		}
		return (int)$qb->executeQuery()->fetchOne();
	}

	/**
	 * @return array<int, array<string, mixed>> rows with type, cnt, wasted, total
	 */
	public function statsByType(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('type')
			->selectAlias($qb->func()->count('id'), 'cnt')
			->selectAlias($qb->func()->sum('wasted_size'), 'wasted')
			->selectAlias($qb->func()->sum('total_size'), 'total')
			->from($this->getTableName())
			->where($qb->expr()->eq('status', $qb->createNamedParameter(Group::STATUS_OPEN)))
			->groupBy('type');
		return $qb->executeQuery()->fetchAll();
	}

	public function sumWasted(): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->sum('wasted_size'))
			->from($this->getTableName())
			->where($qb->expr()->eq('status', $qb->createNamedParameter(Group::STATUS_OPEN)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	public function sumMemberCount(): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->sum('member_count'))
			->from($this->getTableName())
			->where($qb->expr()->eq('status', $qb->createNamedParameter(Group::STATUS_OPEN)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	public function findBySignature(string $type, string $signature): ?Group {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('type', $qb->createNamedParameter($type)))
			->andWhere($qb->expr()->eq('signature', $qb->createNamedParameter($signature)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * @return int[]
	 */
	public function findIdsByType(string $type): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from($this->getTableName())
			->where($qb->expr()->eq('type', $qb->createNamedParameter($type)));
		return array_map(static fn (array $row) => (int)$row['id'], $qb->executeQuery()->fetchAll());
	}

	public function deleteByType(string $type): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('type', $qb->createNamedParameter($type)))
			->executeStatement();
	}

	public function deleteById(int $id): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	public function deleteAll(): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())->executeStatement();
	}

	/**
	 * @return array<string, int> map of type => open group count
	 */
	public function countsByType(): array {
		$result = [];
		foreach ($this->statsByType() as $row) {
			$result[(string)$row['type']] = (int)$row['cnt'];
		}
		return $result;
	}
}
