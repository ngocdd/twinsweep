<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DupFinderPlus\Controller;

use OCA\DupFinderPlus\Db\AuditMapper;
use OCA\DupFinderPlus\Db\FileEntry;
use OCA\DupFinderPlus\Db\FileEntryMapper;
use OCA\DupFinderPlus\Db\Group;
use OCA\DupFinderPlus\Db\GroupMapper;
use OCA\DupFinderPlus\Db\GroupMember;
use OCA\DupFinderPlus\Db\GroupMemberMapper;
use OCA\DupFinderPlus\Db\ScanMapper;
use OCA\DupFinderPlus\Service\DedupeService;
use OCA\DupFinderPlus\Service\GroupingService;
use OCA\DupFinderPlus\Service\ScanRunner;
use OCA\DupFinderPlus\Service\SettingsService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\IUserSession;

class ApiController extends Controller {
	/** @var array<string, string> */
	private array $displayNames = [];

	public function __construct(
		string $appName,
		IRequest $request,
		private FileEntryMapper $fileMapper,
		private GroupMapper $groupMapper,
		private GroupMemberMapper $memberMapper,
		private ScanMapper $scanMapper,
		private ScanRunner $scanRunner,
		private GroupingService $groupingService,
		private DedupeService $dedupeService,
		private AuditMapper $auditMapper,
		private IUserManager $userManager,
		private IUserSession $userSession,
		private IURLGenerator $urlGenerator,
		private SettingsService $settings,
	) {
		parent::__construct($appName, $request);
	}

	public function stats(): JSONResponse {
		$active = array_map(
			fn ($scan) => $this->scanRunner->serializeScan($scan),
			$this->scanMapper->findActive()
		);
		return new JSONResponse([
			'stats' => $this->scanRunner->stats(),
			'activeScans' => $active,
		]);
	}

	public function groups(): JSONResponse {
		$type = (string)$this->request->getParam('type', '');
		if (!in_array($type, ['', Group::TYPE_EXACT, Group::TYPE_IMAGE, Group::TYPE_DOCUMENT, Group::TYPE_ARCHIVE, Group::TYPE_MEDIA], true)) {
			$type = '';
		}
		$page = max(1, (int)$this->request->getParam('page', 1));
		$limit = min(100, max(1, (int)$this->request->getParam('limit', 20)));
		$offset = ($page - 1) * $limit;

		$groups = $this->groupMapper->findOpen($type !== '' ? $type : null, $limit, $offset);
		$total = $this->groupMapper->countOpen($type !== '' ? $type : null);

		return new JSONResponse([
			'groups' => $this->serializeGroups($groups, false),
			'total' => $total,
			'page' => $page,
			'limit' => $limit,
			'typeCounts' => $this->groupMapper->countsByType(),
			'thresholds' => [
				'image' => $this->settings->getInt('image_distance'),
				'document' => $this->settings->getInt('doc_distance'),
			],
		]);
	}

	public function group(int $id): JSONResponse {
		$group = $this->groupMapper->find($id);
		if ($group === null) {
			return new JSONResponse(['error' => 'Group not found'], Http::STATUS_NOT_FOUND);
		}
		return new JSONResponse([
			'group' => $this->serializeGroups([$group], true)[0],
			'keepStrategy' => $this->settings->getString('keep_strategy'),
		]);
	}

	public function ignore(int $id): JSONResponse {
		$group = $this->groupMapper->find($id);
		if ($group === null) {
			return new JSONResponse(['error' => 'Group not found'], Http::STATUS_NOT_FOUND);
		}
		$this->dedupeService->ignoreGroup($group, $this->actor());
		return new JSONResponse(['ignored' => true, 'groupId' => $id]);
	}

	public function keep(int $id): JSONResponse {
		$fileId = (int)$this->request->getParam('fileId', 0);
		if ($fileId <= 0) {
			return new JSONResponse(['error' => 'fileId is required'], Http::STATUS_BAD_REQUEST);
		}
		try {
			$group = $this->groupingService->setKeeper($id, $fileId);
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
		if ($group === null) {
			return new JSONResponse(['error' => 'Group not found'], Http::STATUS_NOT_FOUND);
		}
		return new JSONResponse(['group' => $this->serializeGroups([$group], true)[0]]);
	}

	public function dedupe(int $id): JSONResponse {
		$fileIds = $this->intArray($this->request->getParam('fileIds', []));
		$excludeFileIds = $this->intArray($this->request->getParam('excludeFileIds', []));
		$keepFileId = $this->request->getParam('keepFileId');
		$keepFileId = $keepFileId !== null && $keepFileId !== '' ? (int)$keepFileId : null;
		$dryRun = $this->toBool($this->request->getParam('dryRun', false));

		try {
			$summary = $this->dedupeService->dedupeGroup($id, $fileIds, $keepFileId, $this->actor(), $dryRun, $excludeFileIds);
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}

		return new JSONResponse([
			'summary' => $summary,
			'stats' => $this->scanRunner->stats(),
		]);
	}

	public function dedupeBulk(): JSONResponse {
		$groupIds = $this->intArray($this->request->getParam('groupIds', []));
		$dryRun = $this->toBool($this->request->getParam('dryRun', false));
		if ($groupIds === []) {
			return new JSONResponse(['error' => 'groupIds is required'], Http::STATUS_BAD_REQUEST);
		}
		$groupIds = array_slice(array_values(array_unique($groupIds)), 0, 25);

		$results = [];
		$deleted = 0;
		$freed = 0;
		$errors = [];
		foreach ($groupIds as $groupId) {
			try {
				$summary = $this->dedupeService->dedupeGroup($groupId, [], null, $this->actor(), $dryRun);
				$results[] = $summary;
				$deleted += count($summary['deleted']);
				$freed += (int)$summary['bytesFreed'];
				foreach ($summary['errors'] as $error) {
					$errors[] = ['groupId' => $groupId] + $error;
				}
			} catch (\Throwable $e) {
				$errors[] = ['groupId' => $groupId, 'error' => $e->getMessage()];
			}
		}

		return new JSONResponse([
			'results' => $results,
			'deleted' => $deleted,
			'bytesFreed' => $freed,
			'dryRun' => $dryRun,
			'errors' => $errors,
			'stats' => $this->scanRunner->stats(),
		]);
	}

	public function ignoreBulk(): JSONResponse {
		$groupIds = $this->intArray($this->request->getParam('groupIds', []));
		if ($groupIds === []) {
			return new JSONResponse(['error' => 'groupIds is required'], Http::STATUS_BAD_REQUEST);
		}
		$groupIds = array_slice(array_values(array_unique($groupIds)), 0, 200);
		$ignored = 0;
		foreach ($groupIds as $groupId) {
			$group = $this->groupMapper->find($groupId);
			if ($group !== null) {
				$this->dedupeService->ignoreGroup($group, $this->actor());
				$ignored++;
			}
		}
		return new JSONResponse(['ignored' => $ignored, 'stats' => $this->scanRunner->stats()]);
	}

	public function audit(): JSONResponse {
		$limit = min(500, max(1, (int)$this->request->getParam('limit', 100)));
		$entries = [];
		foreach ($this->auditMapper->findRecent($limit) as $entry) {
			$details = null;
			if (is_string($entry->getDetails()) && $entry->getDetails() !== '') {
				$decoded = json_decode($entry->getDetails(), true);
				$details = is_array($decoded) ? $decoded : null;
			}
			$entries[] = [
				'id' => (int)$entry->getId(),
				'action' => $entry->getAction(),
				'groupId' => $entry->getGroupId(),
				'fileId' => $entry->getFileId(),
				'keeperFileId' => $entry->getKeeperFileId(),
				'actor' => $entry->getActor(),
				'details' => $details,
				'hash' => $entry->getHash(),
				'prevHash' => $entry->getPrevHash(),
				'createdAt' => (int)$entry->getCreatedAt(),
			];
		}
		return new JSONResponse(['entries' => $entries, 'total' => $this->auditMapper->count()]);
	}

	public function users(): JSONResponse {
		$search = (string)$this->request->getParam('search', '');
		$users = method_exists($this->userManager, 'searchDisplayName')
			? $this->userManager->searchDisplayName($search, 100, 0)
			: $this->userManager->search($search, 100, 0);
		$result = [];
		foreach ($users as $user) {
			$result[] = [
				'id' => $user->getUID(),
				'displayName' => $user->getDisplayName(),
				'disabled' => method_exists($user, 'isEnabled') ? !$user->isEnabled() : false,
			];
		}
		return new JSONResponse(['users' => $result]);
	}

	/**
	 * @param Group[] $groups
	 * @return array<int, array<string, mixed>>
	 */
	private function serializeGroups(array $groups, bool $full): array {
		$groupIds = array_map(static fn (Group $group) => (int)$group->getId(), $groups);
		$membersByGroup = $groupIds !== [] ? $this->memberMapper->findByGroupIds($groupIds) : [];

		$fileIds = [];
		foreach ($membersByGroup as $members) {
			foreach ($members as $member) {
				$fileIds[] = (int)$member->getFileId();
			}
		}
		$entries = $fileIds !== [] ? $this->fileMapper->findByIds(array_values(array_unique($fileIds))) : [];

		$result = [];
		foreach ($groups as $group) {
			$groupId = (int)$group->getId();
			$members = $membersByGroup[$groupId] ?? [];
			usort($members, static function (GroupMember $a, GroupMember $b) use ($group): int {
				$aKeeper = (int)$a->getFileId() === (int)$group->getKeeperFileId();
				$bKeeper = (int)$b->getFileId() === (int)$group->getKeeperFileId();
				if ($aKeeper !== $bKeeper) {
					return $aKeeper ? -1 : 1;
				}
				return $a->getDistance() <=> $b->getDistance();
			});

			$totalMembers = count($members);
			if (!$full && $totalMembers > 12) {
				$members = array_slice($members, 0, 12);
			}

			$serializedMembers = [];
			foreach ($members as $member) {
				$entry = $entries[(int)$member->getFileId()] ?? null;
				$serializedMembers[] = $this->serializeMember($member, $entry, (int)$group->getKeeperFileId());
			}

			$result[] = [
				'id' => $groupId,
				'type' => $group->getType(),
				'memberCount' => (int)$group->getMemberCount(),
				'totalSize' => (int)$group->getTotalSize(),
				'wastedSize' => (int)$group->getWastedSize(),
				'keeperFileId' => (int)$group->getKeeperFileId(),
				'members' => $serializedMembers,
				'membersTotal' => $totalMembers,
			];
		}
		return $result;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function serializeMember(GroupMember $member, ?FileEntry $entry, int $keeperId): array {
		$fileId = (int)$member->getFileId();
		$userId = $entry?->getUserId();
		return [
			'fileId' => $fileId,
			'name' => $entry?->getName(),
			'path' => $entry?->getPath(),
			'user' => $userId,
			'displayUser' => $userId !== null ? $this->displayName($userId) : null,
			'size' => (int)($entry?->getSize() ?? 0),
			'mtime' => (int)($entry?->getMtime() ?? 0),
			'mime' => $entry?->getMime(),
			'distance' => (int)$member->getDistance(),
			'isKeeper' => $fileId === $keeperId,
			'previewUrl' => $this->urlGenerator->linkToRoute('dupfinderplus.page.preview', ['fileId' => $fileId]),
		];
	}

	private function displayName(string $userId): string {
		if (!isset($this->displayNames[$userId])) {
			$user = $this->userManager->get($userId);
			$this->displayNames[$userId] = $user !== null ? $user->getDisplayName() : $userId;
		}
		return $this->displayNames[$userId];
	}

	/**
	 * @return int[]
	 */
	private function intArray(mixed $value): array {
		if (!is_array($value)) {
			return [];
		}
		$result = [];
		foreach ($value as $item) {
			if (is_numeric($item)) {
				$result[] = (int)$item;
			}
		}
		return $result;
	}

	private function toBool(mixed $value): bool {
		if (is_bool($value)) {
			return $value;
		}
		return in_array(strtolower((string)$value), ['1', 'true', 'yes', 'on'], true);
	}

	private function actor(): string {
		$user = $this->userSession->getUser();
		return $user !== null ? $user->getUID() : 'system';
	}
}
