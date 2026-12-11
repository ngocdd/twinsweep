<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DupFinderPlus\Service;

use OCA\DupFinderPlus\Db\AuditEntry;
use OCA\DupFinderPlus\Db\AuditMapper;

class AuditService {
	public function __construct(
		private AuditMapper $auditMapper,
		private SettingsService $settings,
	) {
	}

	/**
	 * Append an entry to the SHA-256 chained audit log.
	 *
	 * @param array<string, mixed> $details
	 */
	public function log(
		string $action,
		?int $groupId,
		?int $fileId,
		?int $keeperFileId,
		string $actor,
		array $details = [],
	): void {
		if (!$this->settings->getBool('audit_enabled')) {
			return;
		}
		$now = time();
		$payload = json_encode([
			'action' => $action,
			'group' => $groupId,
			'file' => $fileId,
			'keeper' => $keeperFileId,
			'actor' => $actor,
			'details' => $details,
			'time' => $now,
		], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
		if ($payload === false) {
			return;
		}

		$previous = $this->auditMapper->getLastHash();
		$entry = new AuditEntry();
		$entry->setAction(mb_substr($action, 0, 32));
		$entry->setGroupId($groupId);
		$entry->setFileId($fileId);
		$entry->setKeeperFileId($keeperFileId);
		$entry->setActor(mb_substr($actor !== '' ? $actor : 'system', 0, 64));
		$entry->setDetails($payload);
		$entry->setPrevHash($previous);
		$entry->setHash(hash('sha256', $previous . $payload));
		$entry->setCreatedAt($now);
		try {
			$this->auditMapper->insert($entry);
		} catch (\Throwable) {
			// Never let audit persistence break a cleanup operation.
		}
	}
}
