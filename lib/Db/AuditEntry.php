<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DupFinderPlus\Db;

use OCP\AppFramework\Db\Entity;

/**
 * One link in the tamper-evident audit chain.
 *
 * @method int getId()
 * @method void setId(int $id)
 * @method string getAction()
 * @method void setAction(string $action)
 * @method ?int getGroupId()
 * @method void setGroupId(?int $groupId)
 * @method ?int getFileId()
 * @method void setFileId(?int $fileId)
 * @method ?int getKeeperFileId()
 * @method void setKeeperFileId(?int $keeperFileId)
 * @method string getActor()
 * @method void setActor(string $actor)
 * @method ?string getDetails()
 * @method void setDetails(?string $details)
 * @method string getPrevHash()
 * @method void setPrevHash(string $prevHash)
 * @method string getHash()
 * @method void setHash(string $hash)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class AuditEntry extends Entity {
	protected $action;
	protected $groupId;
	protected $fileId;
	protected $keeperFileId;
	protected $actor;
	protected $details;
	protected $prevHash;
	protected $hash;
	protected $createdAt;

	public function __construct() {
		$this->addType('groupId', 'integer');
		$this->addType('fileId', 'integer');
		$this->addType('keeperFileId', 'integer');
		$this->addType('createdAt', 'integer');
	}
}
