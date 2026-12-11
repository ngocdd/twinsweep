<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DupFinderPlus\Service;

use OCA\DupFinderPlus\Db\DismissedMapper;
use OCA\DupFinderPlus\Db\FileEntry;
use OCA\DupFinderPlus\Db\FileEntryMapper;
use OCA\DupFinderPlus\Db\Group;
use OCA\DupFinderPlus\Db\GroupMapper;
use OCA\DupFinderPlus\Db\GroupMember;
use OCA\DupFinderPlus\Db\GroupMemberMapper;
use OCA\DupFinderPlus\Service\Hashing\HashMath;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

class GroupingService {
	private const MAX_PAIR_CHECKS = 3000000;

	/** @var array<string, true>|null */
	private ?array $dismissedCache = null;

	public function __construct(
		private IDBConnection $db,
		private FileEntryMapper $fileMapper,
		private GroupMapper $groupMapper,
		private GroupMemberMapper $memberMapper,
		private DismissedMapper $dismissedMapper,
		private SettingsService $settings,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Rebuild every duplicate group from the current hash index.
	 *
	 * @return array{groups: int, wasted: int, byType: array<string, int>}
	 */
	public function rebuildAll(): array {
		$this->fileMapper->pruneMissing();
		$this->dismissedCache = null;

		$byType = [];
		foreach ([
			Group::TYPE_EXACT,
			Group::TYPE_IMAGE,
			Group::TYPE_DOCUMENT,
			Group::TYPE_ARCHIVE,
			Group::TYPE_MEDIA,
		] as $type) {
			$byType[$type] = $this->rebuildType($type);
		}

		return [
			'groups' => array_sum($byType),
			'wasted' => $this->groupMapper->sumWasted(),
			'byType' => $byType,
		];
	}

	private function rebuildType(string $type): int {
		$this->db->beginTransaction();
		try {
			$this->removeType($type);
			$candidates = $this->buildCandidates($type);
			$created = 0;
			foreach ($candidates as $candidate) {
				if ($this->insertGroup($type, $candidate['signature'], $candidate['members'])) {
					$created++;
				}
			}
			$this->db->commit();
			return $created;
		} catch (\Throwable $e) {
			$this->db->rollBack();
			$this->logger->error('Duplicate Finder Plus: grouping failed for {type}: {error}', [
				'type' => $type,
				'error' => $e->getMessage(),
			]);
			throw $e;
		}
	}

	private function removeType(string $type): void {
		$ids = $this->groupMapper->findIdsByType($type);
		if ($ids !== []) {
			$this->memberMapper->deleteByGroupIds($ids);
		}
		$this->groupMapper->deleteByType($type);
	}

	/**
	 * @return array<int, array{signature: string, members: array<int, array<string, mixed>>}>
	 */
	private function buildCandidates(string $type): array {
		return match ($type) {
			Group::TYPE_EXACT => $this->buildByHash($type, 'hash_exact'),
			Group::TYPE_ARCHIVE => $this->buildByHash($type, 'hash_archive'),
			Group::TYPE_MEDIA => $this->buildByHash($type, 'hash_media'),
			Group::TYPE_IMAGE => $this->buildByDistance($type, 'hash_image', $this->settings->getInt('image_distance')),
			Group::TYPE_DOCUMENT => $this->buildByDistance($type, 'hash_doc', $this->settings->getInt('doc_distance')),
			default => [],
		};
	}

	/**
	 * @return array<int, array{signature: string, members: array<int, array<string, mixed>>}>
	 */
	private function buildByHash(string $type, string $column): array {
		$groups = [];
		$hashes = $this->fileMapper->findDuplicateHashes($column);
		if ($hashes === []) {
			return [];
		}
		$map = [];
		foreach ($this->fileMapper->findRowsByHash($column, $hashes) as $row) {
			$hash = (string)($row[$column] ?? '');
			if ($hash === '') {
				continue;
			}
			$map[$hash][] = $row;
		}
		foreach ($map as $hash => $members) {
			if (count($members) < 2) {
				continue;
			}
			$groups[] = [
				'signature' => $type . ':' . $hash,
				'members' => $members,
			];
		}
		return $groups;
	}

	/**
	 * Build perceptual groups with banding + union-find. Two 64 bit hashes at a
	 * Hamming distance of 7 or less always share at least one of the eight
	 * 8-bit bands, so banding is a complete candidate filter for our range.
	 *
	 * @return array<int, array{signature: string, members: array<int, array<string, mixed>>}>
	 */
	private function buildByDistance(string $type, string $column, int $threshold): array {
		$rows = [];
		foreach ($this->fileMapper->findHashRows($column) as $row) {
			$hash = (string)($row[$column] ?? '');
			if ($hash === '') {
				continue;
			}
			$row['_hash'] = $hash;
			if ($type === Group::TYPE_IMAGE || $type === Group::TYPE_DOCUMENT) {
				$meta = is_string($row['meta'] ?? null) ? json_decode($row['meta'], true) : [];
				if (is_array($meta)) {
					if ($type === Group::TYPE_IMAGE && (int)($meta['width'] ?? 0) > 0 && (int)($meta['height'] ?? 0) > 0) {
						// Keep images with very different aspect ratios out of each other's
						// candidate set: a straight downscale keeps its aspect ratio, while
						// unrelated images almost never produce a meaningless dHash collision.
						$row['_aspect'] = '|' . round((int)$meta['width'] / (int)$meta['height'], 1);
					}
					if ($type === Group::TYPE_DOCUMENT) {
						$row['_chars'] = (int)($meta['chars'] ?? 0);
						$row['_kind'] = (string)($meta['kind'] ?? '');
					}
				}
			}
			$rows[] = $row;
		}
		$count = count($rows);
		if ($count < 2) {
			return [];
		}

		$parent = range(0, $count - 1);
		$find = static function (int $i) use (&$parent): int {
			while ($parent[$i] !== $i) {
				$parent[$i] = $parent[$parent[$i]];
				$i = $parent[$i];
			}
			return $i;
		};
		$union = static function (int $a, int $b) use (&$parent, $find): void {
			$rootA = $find($a);
			$rootB = $find($b);
			if ($rootA !== $rootB) {
				$parent[$rootB] = $rootA;
			}
		};

		$buckets = [];
		foreach ($rows as $index => $row) {
			$aspect = (string)($row['_aspect'] ?? '');
			foreach (HashMath::bands((string)$row['_hash']) as $key) {
				$buckets[$key . $aspect][] = $index;
			}
		}

		$checks = 0;
		$truncated = false;
		foreach ($buckets as $indices) {
			$size = count($indices);
			if ($size < 2) {
				continue;
			}
			for ($a = 0; $a < $size; $a++) {
				for ($b = $a + 1; $b < $size; $b++) {
					if (++$checks > self::MAX_PAIR_CHECKS) {
						$truncated = true;
						break 3;
					}
					$rowA = $rows[$indices[$a]];
					$rowB = $rows[$indices[$b]];
					if ($type === Group::TYPE_DOCUMENT && !$this->documentsCompatible($rowA, $rowB)) {
						continue;
					}
					$hashA = (string)$rowA['_hash'];
					$hashB = (string)$rowB['_hash'];
					if (HashMath::hamming($hashA, $hashB) <= $threshold) {
						$union($indices[$a], $indices[$b]);
					}
				}
			}
		}
		if ($truncated) {
			$this->logger->warning('Duplicate Finder Plus: perceptual comparison cap reached for {type}, results are partial', ['type' => $type]);
		}

		$components = [];
		for ($i = 0; $i < $count; $i++) {
			$components[$find($i)][] = $i;
		}

		$groups = [];
		foreach ($components as $indices) {
			if (count($indices) < 2) {
				continue;
			}
			$members = [];
			$fileIds = [];
			foreach ($indices as $index) {
				$member = $rows[$index];
				unset($member['_hash'], $member['_aspect'], $member['_chars'], $member['_kind']);
				$members[] = $member;
				$fileIds[] = (int)$member['file_id'];
			}
			sort($fileIds, SORT_NUMERIC);
			$groups[] = [
				'signature' => $type . ':' . substr(sha1(implode(',', $fileIds)), 0, 40),
				'members' => $members,
			];
		}
		return $groups;
	}


	/**
	 * Two text revisions must contain a comparable amount of text and be the same
	 * kind of document (text, spreadsheet, slides) before SimHash may group them.
	 *
	 * @param array<string, mixed> $a
	 * @param array<string, mixed> $b
	 */
	private function documentsCompatible(array $a, array $b): bool {
		$charsA = (int)($a['_chars'] ?? 0);
		$charsB = (int)($b['_chars'] ?? 0);
		if ($charsA <= 0 || $charsB <= 0) {
			return false;
		}
		$ratio = $charsA / $charsB;
		if ($ratio < 0.75 || $ratio > 1.3333) {
			return false;
		}
		$kindA = (string)($a['_kind'] ?? '');
		$kindB = (string)($b['_kind'] ?? '');
		if ($kindA !== '' && $kindB !== '' && $kindA !== $kindB) {
			return false;
		}
		return true;
	}

	/**
	 * @param array<int, array<string, mixed>> $members
	 */
	public function insertGroup(string $type, string $signature, array $members): bool {
		if (count($members) < 2) {
			return false;
		}
		if ($this->isSignatureDismissed($signature)) {
			return false;
		}

		$keeperId = $this->chooseKeeper($type, $members);
		$keeperHash = '';
		$totalSize = 0;
		$keeperSize = 0;
		foreach ($members as $member) {
			$size = max(0, (int)($member['size'] ?? 0));
			$totalSize += $size;
			if ((int)$member['file_id'] === $keeperId) {
				$keeperSize = $size;
				$keeperHash = (string)($member[$this->hashColumn($type)] ?? '');
			}
		}

		$now = time();
		$group = new Group();
		$group->setType($type);
		$group->setSignature($signature);
		$group->setMemberCount(count($members));
		$group->setTotalSize($totalSize);
		$group->setWastedSize(max(0, $totalSize - $keeperSize));
		$group->setKeeperFileId($keeperId);
		$group->setStatus(Group::STATUS_OPEN);
		$group->setCreatedAt($now);
		$group->setUpdatedAt($now);
		$inserted = $this->groupMapper->insert($group);

		$column = $this->hashColumn($type);
		foreach ($members as $member) {
			$fileId = (int)$member['file_id'];
			$distance = 0;
			if ($column !== '' && $keeperHash !== '') {
				$hash = (string)($member[$column] ?? '');
				if ($hash !== '') {
					$distance = HashMath::hamming($hash, $keeperHash);
				}
			}
			$row = new GroupMember();
			$row->setGroupId((int)$inserted->getId());
			$row->setFileId($fileId);
			$row->setDistance($distance);
			$row->setIsKeeper($fileId === $keeperId ? 1 : 0);
			$this->memberMapper->insert($row);
		}

		return true;
	}

	private function hashColumn(string $type): string {
		return match ($type) {
			Group::TYPE_EXACT => 'hash_exact',
			Group::TYPE_IMAGE => 'hash_image',
			Group::TYPE_DOCUMENT => 'hash_doc',
			Group::TYPE_ARCHIVE => 'hash_archive',
			Group::TYPE_MEDIA => 'hash_media',
			default => '',
		};
	}

	/**
	 * @param array<int, array<string, mixed>> $members
	 */
	public function chooseKeeper(string $type, array $members): int {
		$strategy = $this->settings->getString('keep_strategy');
		$best = null;
		$bestKey = null;
		foreach ($members as $member) {
			$key = $this->sortKey($strategy, $type, $member);
			if ($bestKey === null || $this->compareKeys($key, $bestKey) > 0) {
				$bestKey = $key;
				$best = $member;
			}
		}
		return $best !== null ? (int)$best['file_id'] : (int)($members[0]['file_id'] ?? 0);
	}

	/**
	 * Higher is better for every strategy.
	 *
	 * @param array<string, mixed> $member
	 * @return array<int, int>
	 */
	private function sortKey(string $strategy, string $type, array $member): array {
		$size = max(0, (int)($member['size'] ?? 0));
		$mtime = (int)($member['mtime'] ?? 0);
		$pathLength = strlen((string)($member['path'] ?? ''));
		$quality = $this->qualityScore($type, $member);

		return match ($strategy) {
			'newest' => [$mtime, $quality, $size],
			'oldest' => [-$mtime, $size, $quality],
			'largest' => [$size, $mtime, $quality],
			'shortest_path' => [-$pathLength, $quality, $mtime],
			default => [$quality, $mtime, $size, -$pathLength],
		};
	}

	/**
	 * @param array<string, mixed> $member
	 */
	private function qualityScore(string $type, array $member): int {
		$meta = [];
		if (isset($member['meta']) && is_string($member['meta']) && $member['meta'] !== '') {
			$decoded = json_decode($member['meta'], true);
			$meta = is_array($decoded) ? $decoded : [];
		}
		$size = max(0, (int)($member['size'] ?? 0));
		$score = match ($type) {
			Group::TYPE_IMAGE => (int)($meta['width'] ?? 0) * (int)($meta['height'] ?? 0),
			Group::TYPE_DOCUMENT => (int)($meta['chars'] ?? 0),
			Group::TYPE_MEDIA => (int)($meta['duration'] ?? 0) * 1000000 + (int)($meta['width'] ?? 0) * (int)($meta['height'] ?? 0),
			default => 0,
		};
		return $score > 0 ? $score : $size;
	}

	/**
	 * @param array<int, int> $a
	 * @param array<int, int> $b
	 */
	private function compareKeys(array $a, array $b): int {
		$length = min(count($a), count($b));
		for ($i = 0; $i < $length; $i++) {
			if ($a[$i] === $b[$i]) {
				continue;
			}
			return $a[$i] <=> $b[$i];
		}
		return count($a) <=> count($b);
	}

	/**
	 * Recompute a group after duplicates were removed. Returns the same group id,
	 * or null when fewer than two copies are left.
	 */
	public function refreshGroup(int $groupId): ?int {
		$group = $this->groupMapper->find($groupId);
		if ($group === null) {
			return null;
		}

		$type = $group->getType();
		$fileIds = array_map(static fn (GroupMember $m) => (int)$m->getFileId(), $this->memberMapper->findByGroup($groupId));
		$this->memberMapper->deleteByGroup($groupId);

		$entries = $this->fileMapper->findByIds($fileIds);
		$members = [];
		foreach ($fileIds as $fileId) {
			$entry = $entries[$fileId] ?? null;
			if (!$entry instanceof FileEntry) {
				continue;
			}
			$members[] = [
				'file_id' => $fileId,
				'user_id' => $entry->getUserId(),
				'path' => $entry->getPath(),
				'name' => $entry->getName(),
				'size' => (int)$entry->getSize(),
				'mtime' => (int)$entry->getMtime(),
				'meta' => $entry->getMeta(),
				$this->hashColumn($type) => match ($type) {
					Group::TYPE_EXACT => $entry->getHashExact(),
					Group::TYPE_IMAGE => $entry->getHashImage(),
					Group::TYPE_DOCUMENT => $entry->getHashDoc(),
					Group::TYPE_ARCHIVE => $entry->getHashArchive(),
					Group::TYPE_MEDIA => $entry->getHashMedia(),
					default => null,
				},
			];
		}
		if (count($members) < 2) {
			$this->groupMapper->deleteById($groupId);
			return null;
		}

		$signature = $this->signatureFor($type, $members);
		if ($this->isSignatureDismissed($signature)) {
			$this->groupMapper->deleteById($groupId);
			return null;
		}

		$keeperId = $this->chooseKeeper($type, $members);
		$keeperHash = '';
		$totalSize = 0;
		$keeperSize = 0;
		$column = $this->hashColumn($type);
		foreach ($members as $member) {
			$size = max(0, (int)($member['size'] ?? 0));
			$totalSize += $size;
			if ((int)$member['file_id'] === $keeperId) {
				$keeperSize = $size;
				$keeperHash = (string)($member[$column] ?? '');
			}
		}

		$group->setSignature($signature);
		$group->setMemberCount(count($members));
		$group->setTotalSize($totalSize);
		$group->setWastedSize(max(0, $totalSize - $keeperSize));
		$group->setKeeperFileId($keeperId);
		$group->setUpdatedAt(time());
		$this->groupMapper->update($group);

		foreach ($members as $member) {
			$fileId = (int)$member['file_id'];
			$distance = 0;
			if ($column !== '' && $keeperHash !== '') {
				$hash = (string)($member[$column] ?? '');
				if ($hash !== '') {
					$distance = HashMath::hamming($hash, $keeperHash);
				}
			}
			$row = new GroupMember();
			$row->setGroupId($groupId);
			$row->setFileId($fileId);
			$row->setDistance($distance);
			$row->setIsKeeper($fileId === $keeperId ? 1 : 0);
			$this->memberMapper->insert($row);
		}

		return $groupId;
	}

	/**
	 * @param array<int, array<string, mixed>> $members
	 */
	private function signatureFor(string $type, array $members): string {
		$column = $this->hashColumn($type);
		if (in_array($type, [Group::TYPE_EXACT, Group::TYPE_ARCHIVE, Group::TYPE_MEDIA], true)) {
			$hash = (string)($members[0][$column] ?? '');
			if ($hash !== '') {
				return $type . ':' . $hash;
			}
		}
		$fileIds = array_map(static fn (array $member) => (int)$member['file_id'], $members);
		sort($fileIds, SORT_NUMERIC);
		return $type . ':' . substr(sha1(implode(',', $fileIds)), 0, 40);
	}

	public function ignoreGroup(Group $group): void {
		$this->dismissedMapper->add($group->getType(), $group->getSignature());
		$this->dismissedCache = null;
		$this->memberMapper->deleteByGroup((int)$group->getId());
		$this->groupMapper->deleteById((int)$group->getId());
	}

	private function isSignatureDismissed(string $signature): bool {
		if ($this->dismissedCache === null) {
			$this->dismissedCache = $this->dismissedMapper->getAllSignatures();
		}
		return isset($this->dismissedCache[$signature]);
	}

	public function setKeeper(int $groupId, int $fileId): ?Group {
		$group = $this->groupMapper->find($groupId);
		if ($group === null) {
			return null;
		}
		$members = $this->memberMapper->findByGroup($groupId);
		$found = false;
		foreach ($members as $member) {
			$isKeeper = (int)$member->getFileId() === $fileId;
			if ($isKeeper) {
				$found = true;
			}
			if ((int)$member->getIsKeeper() !== ($isKeeper ? 1 : 0)) {
				$member->setIsKeeper($isKeeper ? 1 : 0);
				$this->memberMapper->update($member);
			}
		}
		if (!$found) {
			throw new \InvalidArgumentException('The file is not part of this group');
		}
		$group->setKeeperFileId($fileId);
		$group->setUpdatedAt(time());
		$this->groupMapper->update($group);
		return $group;
	}

	/**
	 * @return array{groups: int, duplicateFiles: int, reclaimable: int, byType: array<string, int>}
	 */
	public function stats(): array {
		$memberCount = $this->groupMapper->sumMemberCount();
		$groups = $this->groupMapper->countOpen();
		return [
			'groups' => $groups,
			'duplicateFiles' => max(0, $memberCount - $groups),
			'reclaimable' => $this->groupMapper->sumWasted(),
			'byType' => $this->groupMapper->countsByType(),
		];
	}
}
