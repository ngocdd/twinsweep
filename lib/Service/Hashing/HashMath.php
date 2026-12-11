<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DupFinderPlus\Service\Hashing;

final class HashMath {
	public const BITS = 64;

	public static function hamming(string $a, string $b): int {
		if ($a === $b) {
			return 0;
		}
		$lengthA = strlen($a);
		$lengthB = strlen($b);
		$min = min($lengthA, $lengthB);
		$distance = abs($lengthA - $lengthB) * 4;

		$full = $min - ($min % 8);
		for ($i = 0; $i < $full; $i += 8) {
			$x = hexdec(substr($a, $i, 8)) ^ hexdec(substr($b, $i, 8));
			$distance += self::popCount((int)$x);
		}
		for ($i = $full; $i < $min; $i++) {
			$distance += self::popCount((int)(hexdec($a[$i]) ^ hexdec($b[$i])));
		}
		return $distance;
	}

	public static function popCount(int $value): int {
		if ($value < 0) {
			// 64-bit two's complement fallback.
			$value = ~$value;
			return 64 - substr_count(decbin($value), '1');
		}
		return substr_count(decbin($value), '1');
	}

	/**
	 * Split a 64 bit hex hash into 8 bands of 8 bits. Two hashes within a
	 * Hamming distance of at most 7 always share at least one identical band,
	 * which makes banding a complete candidate filter for our thresholds.
	 *
	 * @return string[] 8 band keys
	 */
	public static function bands(string $hash): array {
		if ($hash === '') {
			return [];
		}
		$hash = substr($hash, 0, 16);
		$bands = [];
		for ($i = 0; $i < 8; $i++) {
			$bands[$i] = $i . ':' . substr($hash, $i * 2, 2);
		}
		return $bands;
	}

	public static function bitsToHex(int $high, int $low): string {
		$high &= 0xFFFFFFFF;
		$low &= 0xFFFFFFFF;
		return sprintf('%08x%08x', $high, $low);
	}
}
