<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DupFinderPlus\Db;

use OCP\AppFramework\Db\Entity;

/**
 * A group of duplicate or near-duplicate files.
 *
 * @method int getId()
 * @method void setId(int $id)
 * @method string getType()
 * @method void setType(string $type)
 * @method string getSignature()
 * @method void setSignature(string $signature)
 * @method int getMemberCount()
 * @method void setMemberCount(int $memberCount)
 * @method int getTotalSize()
 * @method void setTotalSize(int $totalSize)
 * @method int getWastedSize()
 * @method void setWastedSize(int $wastedSize)
 * @method ?int getKeeperFileId()
 * @method void setKeeperFileId(?int $keeperFileId)
 * @method string getStatus()
 * @method void setStatus(string $status)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $updatedAt)
 */
class Group extends Entity {
	public const TYPE_EXACT = 'exact';
	public const TYPE_IMAGE = 'image';
	public const TYPE_DOCUMENT = 'document';
	public const TYPE_ARCHIVE = 'archive';
	public const TYPE_MEDIA = 'media';

	public const STATUS_OPEN = 'open';
	public const STATUS_IGNORED = 'ignored';
	public const STATUS_RESOLVED = 'resolved';

	protected $type;
	protected $signature;
	protected $memberCount;
	protected $totalSize;
	protected $wastedSize;
	protected $keeperFileId;
	protected $status;
	protected $createdAt;
	protected $updatedAt;

	public function __construct() {
		$this->addType('memberCount', 'integer');
		$this->addType('totalSize', 'integer');
		$this->addType('wastedSize', 'integer');
		$this->addType('keeperFileId', 'integer');
		$this->addType('createdAt', 'integer');
		$this->addType('updatedAt', 'integer');
	}
}
