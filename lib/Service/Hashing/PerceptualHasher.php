<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DupFinderPlus\Service\Hashing;

/**
 * Difference hash (dHash) with a 9x8 grayscale grid -> 64 bit fingerprint.
 * Orientation is normalised through Imagick's autoOrient when available.
 */
class PerceptualHasher {
	private const GRID_WIDTH = 9;
	private const GRID_HEIGHT = 8;
	private const MAX_PIXELS = 50000000;

	/**
	 * @return array{hash: string, width: int, height: int}|null
	 */
	public function fromBytes(string $bytes): ?array {
		if ($bytes === '') {
			return null;
		}
		$info = @getimagesizefromstring($bytes);
		if (is_array($info) && isset($info[0], $info[1]) && ((int)$info[0] * (int)$info[1]) > self::MAX_PIXELS) {
			// Avoid decoding a gigapixel image into memory just to build a 64 bit hash.
			return null;
		}
		if (class_exists(\Imagick::class)) {
			$result = $this->fromImagick($bytes);
			if ($result !== null) {
				return $result;
			}
		}
		return $this->fromGd($bytes);
	}

	/**
	 * @return array{hash: string, width: int, height: int}|null
	 */
	private function fromImagick(string $bytes): ?array {
		$image = null;
		try {
			$image = new \Imagick();
			$image->readImageBlob($bytes);
			if ($image->getNumberImages() > 1) {
				$image->setIteratorIndex(0);
			}
			try {
				$image->autoOrientImage();
			} catch (\Throwable) {
				// Older Imagick builds may not have the method; orientation is best effort.
			}
			$width = $image->getImageWidth();
			$height = $image->getImageHeight();
			if ($width < 1 || $height < 1) {
				return null;
			}
			$image->setImageColorspace(\Imagick::COLORSPACE_GRAY);
			$image->resizeImage(self::GRID_WIDTH, self::GRID_HEIGHT, \Imagick::FILTER_TRIANGLE, 1);
			$pixels = $image->exportImagePixels(0, 0, self::GRID_WIDTH, self::GRID_HEIGHT, 'I', \Imagick::PIXEL_CHAR);
			if (!is_array($pixels) || count($pixels) < self::GRID_WIDTH * self::GRID_HEIGHT) {
				return null;
			}
			return [
				'hash' => $this->pixelsToHash(array_map('intval', $pixels)),
				'width' => $width,
				'height' => $height,
			];
		} catch (\Throwable) {
			return null;
		} finally {
			if ($image instanceof \Imagick) {
				try {
					$image->clear();
				} catch (\Throwable) {
				}
			}
		}
	}

	/**
	 * @return array{hash: string, width: int, height: int}|null
	 */
	private function fromGd(string $bytes): ?array {
		if (!function_exists('imagecreatefromstring')) {
			return null;
		}
		$source = @imagecreatefromstring($bytes);
		if ($source === false) {
			return null;
		}
		$width = imagesx($source);
		$height = imagesy($source);
		if ($width < 1 || $height < 1) {
			imagedestroy($source);
			return null;
		}
		$target = imagecreatetruecolor(self::GRID_WIDTH, self::GRID_HEIGHT);
		if ($target === false) {
			imagedestroy($source);
			return null;
		}
		imagecopyresampled($target, $source, 0, 0, 0, 0, self::GRID_WIDTH, self::GRID_HEIGHT, $width, $height);
		$pixels = [];
		for ($y = 0; $y < self::GRID_HEIGHT; $y++) {
			for ($x = 0; $x < self::GRID_WIDTH; $x++) {
				$rgb = imagecolorat($target, $x, $y);
				$r = ($rgb >> 16) & 0xFF;
				$g = ($rgb >> 8) & 0xFF;
				$b = $rgb & 0xFF;
				$pixels[] = (int)round(0.299 * $r + 0.587 * $g + 0.114 * $b);
			}
		}
		imagedestroy($target);
		imagedestroy($source);
		return [
			'hash' => $this->pixelsToHash($pixels),
			'width' => $width,
			'height' => $height,
		];
	}

	/**
	 * @param int[] $pixels row major 9x8 grayscale values
	 */
	private function pixelsToHash(array $pixels): string {
		$high = 0;
		$low = 0;
		$bit = 0;
		for ($y = 0; $y < self::GRID_HEIGHT; $y++) {
			for ($x = 0; $x < self::GRID_WIDTH - 1; $x++) {
				$left = $pixels[$y * self::GRID_WIDTH + $x];
				$right = $pixels[$y * self::GRID_WIDTH + $x + 1];
				if ($right > $left) {
					if ($bit < 32) {
						$high |= (1 << $bit);
					} else {
						$low |= (1 << ($bit - 32));
					}
				}
				$bit++;
			}
		}
		return HashMath::bitsToHex($high, $low);
	}
}
