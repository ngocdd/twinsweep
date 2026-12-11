<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DupFinderPlus\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Membership of a file in a duplicate group.
 *
 * @method int getId()
 * @method void setId(int $id)
 * @method int getGroupId()
 * @method void setGroupId(int $groupId)
 * @method int getFileId()
 * @method void setFileId(int $fileId)
 * @method int getDistance()
 * @method void setDistance(int $distance)
 * @method int getIsKeeper()
 * @method void setIsKeeper(int $isKeeper)
 */
class GroupMember extends Entity {
	protected $groupId;
	protected $fileId;
	protected $distance;
	protected $isKeeper;

	public function __construct() {
		$this->addType('groupId', 'integer');
		$this->addType('fileId', 'integer');
		$this->addType('distance', 'integer');
		$this->addType('isKeeper', 'integer');
	}
}
