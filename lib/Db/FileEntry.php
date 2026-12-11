<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DupFinderPlus\Db;

use OCP\AppFramework\Db\Entity;

/**
 * A file known to the duplicate index.
 *
 * @method int getId()
 * @method void setId(int $id)
 * @method int getFileId()
 * @method void setFileId(int $fileId)
 * @method ?string getUserId()
 * @method void setUserId(?string $userId)
 * @method int getStorageId()
 * @method void setStorageId(int $storageId)
 * @method ?string getPath()
 * @method void setPath(?string $path)
 * @method ?string getName()
 * @method void setName(?string $name)
 * @method ?string getMime()
 * @method void setMime(?string $mime)
 * @method int getSize()
 * @method void setSize(int $size)
 * @method int getMtime()
 * @method void setMtime(int $mtime)
 * @method ?string getHashExact()
 * @method void setHashExact(?string $hash)
 * @method ?string getHashImage()
 * @method void setHashImage(?string $hash)
 * @method ?string getHashDoc()
 * @method void setHashDoc(?string $hash)
 * @method ?string getHashArchive()
 * @method void setHashArchive(?string $hash)
 * @method ?string getHashMedia()
 * @method void setHashMedia(?string $hash)
 * @method ?string getMeta()
 * @method void setMeta(?string $meta)
 * @method string getStatus()
 * @method void setStatus(string $status)
 * @method ?string getError()
 * @method void setError(?string $error)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $updatedAt)
 */
class FileEntry extends Entity {
	public const STATUS_PENDING = 'pending';
	public const STATUS_READY = 'ready';
	public const STATUS_ERROR = 'error';
	public const STATUS_SKIPPED = 'skipped';

	protected $fileId;
	protected $userId;
	protected $storageId;
	protected $path;
	protected $name;
	protected $mime;
	protected $size;
	protected $mtime;
	protected $hashExact;
	protected $hashImage;
	protected $hashDoc;
	protected $hashArchive;
	protected $hashMedia;
	protected $meta;
	protected $status;
	protected $error;
	protected $createdAt;
	protected $updatedAt;

	public function __construct() {
		$this->addType('fileId', 'integer');
		$this->addType('storageId', 'integer');
		$this->addType('size', 'integer');
		$this->addType('mtime', 'integer');
		$this->addType('createdAt', 'integer');
		$this->addType('updatedAt', 'integer');
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getMetaArray(): array {
		if ($this->meta === null || $this->meta === '') {
			return [];
		}
		$decoded = json_decode($this->meta, true);
		return is_array($decoded) ? $decoded : [];
	}

	/**
	 * @param array<string, mixed> $meta
	 */
	public function setMetaArray(array $meta): void {
		$this->setMeta($meta === [] ? null : json_encode($meta, JSON_UNESCAPED_SLASHES));
	}
}
