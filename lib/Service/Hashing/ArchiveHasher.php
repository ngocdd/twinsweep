<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DupFinderPlus\Service\Hashing;

/**
 * Archive signature from the central directory / tar headers: the CRC and
 * uncompressed size of every entry, sorted. Re-zipping the same content with a
 * different compression level or file order produces the same signature. No
 * file is ever extracted.
 */
class ArchiveHasher {
	private const TAR_BLOCK = 512;
	private const MAX_UNCOMPRESSED = 2147483648;

	public function supports(string $name, string $mime): bool {
		$lower = strtolower($name);
		return str_ends_with($lower, '.zip')
			|| str_ends_with($lower, '.tar')
			|| str_ends_with($lower, '.tar.gz')
			|| str_ends_with($lower, '.tgz')
			|| in_array($mime, ['application/zip', 'application/x-tar', 'application/gzip'], true);
	}

	public function hashFile(string $path, string $name, string $mime): ?string {
		$lower = strtolower($name);
		if (str_ends_with($lower, '.zip') || $mime === 'application/zip') {
			$signature = $this->zipSignature($path);
			return $signature !== null ? sha1('zip|' . $signature) : null;
		}
		if (str_ends_with($lower, '.tar.gz') || str_ends_with($lower, '.tgz') || $mime === 'application/gzip') {
			$signature = $this->gzipTarSignature($path);
			return $signature !== null ? sha1('tar|' . $signature) : null;
		}
		if (str_ends_with($lower, '.tar') || $mime === 'application/x-tar') {
			$signature = $this->tarSignature($path);
			return $signature !== null ? sha1('tar|' . $signature) : null;
		}
		return null;
	}

	private function zipSignature(string $path): ?string {
		if (!class_exists(\ZipArchive::class)) {
			return null;
		}
		$zip = new \ZipArchive();
		if ($zip->open($path) !== true) {
			return null;
		}
		$entries = [];
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$stat = $zip->statIndex($i);
			if (!is_array($stat)) {
				continue;
			}
			if (str_ends_with((string)$stat['name'], '/')) {
				continue;
			}
			$entries[] = (string)$stat['crc'] . ':' . (string)$stat['size'];
		}
		$zip->close();
		if ($entries === []) {
			return null;
		}
		sort($entries, SORT_STRING);
		return implode('|', $entries);
	}

	private function tarSignature(string $path): ?string {
		$handle = @fopen($path, 'rb');
		if ($handle === false) {
			return null;
		}
		$entries = [];
		try {
			while (!feof($handle)) {
				$header = fread($handle, self::TAR_BLOCK);
				if (!is_string($header) || strlen($header) < self::TAR_BLOCK) {
					break;
				}
				if (trim($header, "\0 ") === '') {
					break;
				}
				$sizeField = trim(substr($header, 124, 12), "\0 ");
				$type = $header[156] ?? '0';
				$size = $sizeField === '' ? 0 : (int)octdec($sizeField);
				$blocks = (int)ceil($size / self::TAR_BLOCK);
				if ($type === '0' || $type === "\0" || $type === '7') {
					// Content signature, not the header checksum: header checksums
					// include names and mtimes, which would defeat re-archiving.
					$context = hash_init('crc32b');
					$remaining = $size;
					while ($remaining > 0) {
						$chunk = fread($handle, min(1048576, $remaining));
						if (!is_string($chunk) || $chunk === '') {
							break;
						}
						hash_update($context, $chunk);
						$remaining -= strlen($chunk);
					}
					$entries[] = hash_final($context) . ':' . $size;
					$padding = (self::TAR_BLOCK - ($size % self::TAR_BLOCK)) % self::TAR_BLOCK;
					if ($padding > 0) {
						fseek($handle, $padding, SEEK_CUR);
					}
					continue;
				}
				if ($blocks > 0) {
					fseek($handle, $blocks * self::TAR_BLOCK, SEEK_CUR);
				}
			}
		} finally {
			fclose($handle);
		}
		if ($entries === []) {
			return null;
		}
		sort($entries, SORT_STRING);
		return implode('|', $entries);
	}

	private function gzipTarSignature(string $path): ?string {
		$handle = @gzopen($path, 'rb');
		if ($handle === false) {
			return null;
		}
		$temporary = @tempnam(sys_get_temp_dir(), 'df-tar');
		if ($temporary === false) {
			gzclose($handle);
			return null;
		}
		$out = @fopen($temporary, 'wb');
		if ($out === false) {
			gzclose($handle);
			@unlink($temporary);
			return null;
		}
		$written = 0;
		$tooLarge = false;
		try {
			while (!gzeof($handle)) {
				$chunk = gzread($handle, 1048576);
				if (!is_string($chunk) || $chunk === '') {
					break;
				}
				$written += strlen($chunk);
				if ($written > self::MAX_UNCOMPRESSED) {
					$tooLarge = true;
					break;
				}
				if (fwrite($out, $chunk) !== strlen($chunk)) {
					$tooLarge = true;
					break;
				}
			}
		} finally {
			gzclose($handle);
			fclose($out);
		}
		try {
			if ($tooLarge) {
				return null;
			}
			return $this->tarSignature($temporary);
		} finally {
			@unlink($temporary);
		}
	}
}
