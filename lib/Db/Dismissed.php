<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DupFinderPlus\Db;

use OCP\AppFramework\Db\Entity;

/**
 * A group signature that the administrator chose to ignore.
 *
 * @method int getId()
 * @method void setId(int $id)
 * @method string getType()
 * @method void setType(string $type)
 * @method string getSignature()
 * @method void setSignature(string $signature)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class Dismissed extends Entity {
	protected $type;
	protected $signature;
	protected $createdAt;

	public function __construct() {
		$this->addType('createdAt', 'integer');
	}
}
