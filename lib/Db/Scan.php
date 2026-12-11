<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DupFinderPlus\Db;

use OCP\AppFramework\Db\Entity;

/**
 * A resumable scan run.
 *
 * @method int getId()
 * @method void setId(int $id)
 * @method string getScope()
 * @method void setScope(string $scope)
 * @method ?string getUserId()
 * @method void setUserId(?string $userId)
 * @method string getStatus()
 * @method void setStatus(string $status)
 * @method ?string getOptions()
 * @method void setOptions(?string $options)
 * @method int getCursor()
 * @method void setCursor(int $cursor)
 * @method int getTotalFiles()
 * @method void setTotalFiles(int $totalFiles)
 * @method int getProcessedFiles()
 * @method void setProcessedFiles(int $processedFiles)
 * @method int getHashedFiles()
 * @method void setHashedFiles(int $hashedFiles)
 * @method int getErrorFiles()
 * @method void setErrorFiles(int $errorFiles)
 * @method int getGroupCount()
 * @method void setGroupCount(int $groupCount)
 * @method int getReclaimable()
 * @method void setReclaimable(int $reclaimable)
 * @method ?string getMessage()
 * @method void setMessage(?string $message)
 * @method ?int getStartedAt()
 * @method void setStartedAt(?int $startedAt)
 * @method ?int getFinishedAt()
 * @method void setFinishedAt(?int $finishedAt)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $updatedAt)
 */
class Scan extends Entity {
	public const STATUS_QUEUED = 'queued';
	public const STATUS_COLLECTING = 'collecting';
	public const STATUS_HASHING = 'hashing';
	public const STATUS_GROUPING = 'grouping';
	public const STATUS_DONE = 'done';
	public const STATUS_FAILED = 'failed';
	public const STATUS_CANCELLED = 'cancelled';

	protected $scope;
	protected $userId;
	protected $status;
	protected $options;
	protected $cursor;
	protected $totalFiles;
	protected $processedFiles;
	protected $hashedFiles;
	protected $errorFiles;
	protected $groupCount;
	protected $reclaimable;
	protected $message;
	protected $startedAt;
	protected $finishedAt;
	protected $createdAt;
	protected $updatedAt;

	public function __construct() {
		$this->addType('cursor', 'integer');
		$this->addType('totalFiles', 'integer');
		$this->addType('processedFiles', 'integer');
		$this->addType('hashedFiles', 'integer');
		$this->addType('errorFiles', 'integer');
		$this->addType('groupCount', 'integer');
		$this->addType('reclaimable', 'integer');
		$this->addType('startedAt', 'integer');
		$this->addType('finishedAt', 'integer');
		$this->addType('createdAt', 'integer');
		$this->addType('updatedAt', 'integer');
	}

	public function isActive(): bool {
		return in_array($this->status, [
			self::STATUS_QUEUED,
			self::STATUS_COLLECTING,
			self::STATUS_HASHING,
			self::STATUS_GROUPING,
		], true);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getOptionsArray(): array {
		if ($this->options === null || $this->options === '') {
			return [];
		}
		$decoded = json_decode($this->options, true);
		return is_array($decoded) ? $decoded : [];
	}

	/**
	 * @param array<string, mixed> $options
	 */
	public function setOptionsArray(array $options): void {
		$this->setOptions(json_encode($options, JSON_UNESCAPED_SLASHES));
	}
}
