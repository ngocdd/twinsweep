<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DupFinderPlus\Service;

use OCA\DupFinderPlus\Db\FileEntry;
use OCA\DupFinderPlus\Service\Hashing\ArchiveHasher;
use OCA\DupFinderPlus\Service\Hashing\DocumentHasher;
use OCA\DupFinderPlus\Service\Hashing\MediaHasher;
use OCA\DupFinderPlus\Service\Hashing\PerceptualHasher;
use OCP\Files\File;
use OCP\ITempManager;
use Psr\Log\LoggerInterface;

class HashService {
	private const CHUNK = 1048576;

	public function __construct(
		private SettingsService $settings,
		private PerceptualHasher $perceptualHasher,
		private DocumentHasher $documentHasher,
		private ArchiveHasher $archiveHasher,
		private MediaHasher $mediaHasher,
		private ITempManager $tempManager,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @return array{
	 *   hashExact: ?string, hashImage: ?string, hashDoc: ?string,
	 *   hashArchive: ?string, hashMedia: ?string,
	 *   meta: array<string, mixed>, size: int, mtime: int, error: ?string
	 * }
	 */
	public function hashEntry(FileEntry $entry, File $node): array {
		$size = max(0, (int)$node->getSize());
		$mtime = (int)$node->getMTime();
		$mime = (string)($entry->getMime() ?? '');
		$name = (string)($entry->getName() ?? '');

		$result = [
			'hashExact' => null,
			'hashImage' => null,
			'hashDoc' => null,
			'hashArchive' => null,
			'hashMedia' => null,
			'meta' => [],
			'size' => $size,
			'mtime' => $mtime,
			'error' => null,
		];

		if ($size <= 0) {
			return $result;
		}

		$useImage = $this->settings->getBool('scan_images')
			&& str_starts_with($mime, 'image/')
			&& $size <= $this->settings->getInt('max_image_bytes');
		$useDoc = $this->settings->getBool('scan_documents')
			&& $this->documentHasher->supports($name, $mime)
			&& $size <= $this->settings->getInt('max_doc_bytes');
		$useArchive = $this->settings->getBool('scan_archives')
			&& $this->archiveHasher->supports($name, $mime)
			&& $size <= $this->settings->getInt('max_archive_bytes');
		$useMedia = $this->settings->getBool('scan_media')
			&& $this->mediaHasher->supports($mime)
			&& $size <= $this->settings->getInt('max_media_bytes');
		$doExact = $size <= $this->settings->getInt('max_exact_bytes');

		$needTemp = $useDoc || $useArchive || $useMedia;
		if (!$needTemp && !$useImage && !$doExact) {
			return $result;
		}

		$tempPath = null;
		if ($needTemp) {
			try {
				$temporary = $this->tempManager->getTemporaryFile('dupfinder');
				if (!is_string($temporary) || $temporary === '') {
					throw new \RuntimeException('No temporary file available');
				}
				$tempPath = $temporary;
				$free = @disk_free_space(dirname($tempPath));
				if ($free !== false && $free < $size * 1.5) {
					// Not enough scratch space: keep the index safe and only hash exactly.
					@unlink($tempPath);
					$tempPath = null;
					$needTemp = false;
					$useDoc = $useArchive = $useMedia = false;
					$this->logger->debug('Duplicate Finder Plus: skipping temp based hashing for {file}, not enough disk space', ['file' => $name]);
				}
			} catch (\Throwable $e) {
				$tempPath = null;
				$useDoc = $useArchive = $useMedia = false;
				$needTemp = false;
				$this->logger->debug('Duplicate Finder Plus: temp file failed: {error}', ['error' => $e->getMessage()]);
			}
		}

		$stream = null;
		try {
			$stream = $node->fopen('r');
			if (!is_resource($stream)) {
				throw new \RuntimeException('Unable to open file stream');
			}

			if ($needTemp && $tempPath !== null) {
				$out = fopen($tempPath, 'wb');
				if ($out === false) {
					throw new \RuntimeException('Unable to write temporary file');
				}
				$context = hash_init('sha256');
				try {
					while (!feof($stream)) {
						$chunk = fread($stream, self::CHUNK);
						if ($chunk === false) {
							throw new \RuntimeException('Read error');
						}
						if ($chunk === '') {
							continue;
						}
						if (fwrite($out, $chunk) !== strlen($chunk)) {
							throw new \RuntimeException('Write error');
						}
						hash_update($context, $chunk);
					}
				} finally {
					fclose($out);
				}
				$exact = hash_final($context);
				if ($doExact) {
					$result['hashExact'] = $exact;
				}

				if ($useDoc) {
					try {
						$doc = $this->documentHasher->hashFile($tempPath, $name, $mime);
						if (is_array($doc)) {
							$result['hashDoc'] = $doc['hash'];
							$result['meta']['chars'] = $doc['chars'];
							$result['meta']['kind'] = $doc['kind'];
						}
					} catch (\Throwable $e) {
						$this->logger->debug('Duplicate Finder Plus: document hash failed for {file}: {error}', ['file' => $name, 'error' => $e->getMessage()]);
					}
				}
				if ($useArchive) {
					try {
						$result['hashArchive'] = $this->archiveHasher->hashFile($tempPath, $name, $mime);
					} catch (\Throwable $e) {
						$this->logger->debug('Duplicate Finder Plus: archive hash failed for {file}: {error}', ['file' => $name, 'error' => $e->getMessage()]);
					}
				}
				if ($useMedia) {
					try {
						$media = $this->mediaHasher->hashFile($tempPath);
						if (is_array($media)) {
							$result['hashMedia'] = $media['hash'];
							$result['meta'] = array_merge($result['meta'], $media['meta']);
						}
					} catch (\Throwable $e) {
						$this->logger->debug('Duplicate Finder Plus: media hash failed for {file}: {error}', ['file' => $name, 'error' => $e->getMessage()]);
					}
				}
			} elseif ($useImage) {
				$data = stream_get_contents($stream);
				if (!is_string($data)) {
					throw new \RuntimeException('Read error');
				}
				if ($doExact) {
					$result['hashExact'] = hash('sha256', $data);
				}
				try {
					$image = $this->perceptualHasher->fromBytes($data);
					if (is_array($image)) {
						$result['hashImage'] = $image['hash'];
						$result['meta']['width'] = $image['width'];
						$result['meta']['height'] = $image['height'];
					}
				} catch (\Throwable $e) {
					$this->logger->debug('Duplicate Finder Plus: image hash failed for {file}: {error}', ['file' => $name, 'error' => $e->getMessage()]);
				}
			} elseif ($doExact) {
				$context = hash_init('sha256');
				$updated = hash_update_stream($context, $stream);
				if ($updated === false) {
					throw new \RuntimeException('Read error');
				}
				$result['hashExact'] = hash_final($context);
			}
		} catch (\Throwable $e) {
			$message = $e->getMessage();
			$result['error'] = mb_substr($message !== '' ? $message : 'Unknown read error', 0, 900);
			$this->logger->warning('Duplicate Finder Plus: hashing failed for file {file}: {error}', [
				'file' => $entry->getFileId(),
				'error' => $message,
			]);
		} finally {
			if (is_resource($stream)) {
				fclose($stream);
			}
			if ($tempPath !== null) {
				@unlink($tempPath);
			}
		}

		return $result;
	}
}
