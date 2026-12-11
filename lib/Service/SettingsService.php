<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DupFinderPlus\Service;

use InvalidArgumentException;
use OCP\IConfig;

class SettingsService {
	public const APP_ID = 'dupfinderplus';

	/** @var array<string, array{type: string, default: mixed}> */
	private const DEFINITIONS = [
		'scan_groupfolders' => ['type' => 'bool', 'default' => true],
		'scan_external' => ['type' => 'bool', 'default' => false],
		'scan_images' => ['type' => 'bool', 'default' => true],
		'scan_documents' => ['type' => 'bool', 'default' => true],
		'scan_archives' => ['type' => 'bool', 'default' => true],
		'scan_media' => ['type' => 'bool', 'default' => true],
		'min_size' => ['type' => 'int', 'default' => 1],
		'retention_days' => ['type' => 'int', 'default' => 0],
		'keep_strategy' => ['type' => 'enum', 'default' => 'best_quality', 'values' => ['best_quality', 'newest', 'oldest', 'largest', 'shortest_path']],
		'image_distance' => ['type' => 'int', 'default' => 6],
		'doc_distance' => ['type' => 'int', 'default' => 3],
		'max_image_bytes' => ['type' => 'int', 'default' => 33554432],
		'max_doc_bytes' => ['type' => 'int', 'default' => 52428800],
		'max_archive_bytes' => ['type' => 'int', 'default' => 2147483648],
		'max_media_bytes' => ['type' => 'int', 'default' => 4294967296],
		'max_exact_bytes' => ['type' => 'int', 'default' => 8589934592],
		'transfer_shares' => ['type' => 'bool', 'default' => true],
		'transfer_tags' => ['type' => 'bool', 'default' => true],
		'audit_enabled' => ['type' => 'bool', 'default' => true],
		'auto_scan' => ['type' => 'enum', 'default' => 'off', 'values' => ['off', 'daily', 'weekly']],
		'batch_seconds' => ['type' => 'int', 'default' => 50],
		'batch_files' => ['type' => 'int', 'default' => 400],
		'ffprobe_path' => ['type' => 'string', 'default' => ''],
		'pdftotext_path' => ['type' => 'string', 'default' => ''],
	];

	public function __construct(private IConfig $config) {
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getAll(): array {
		$result = [];
		foreach (array_keys(self::DEFINITIONS) as $key) {
			$result[$key] = $this->get($key);
		}
		return $result;
	}

	public function get(string $key): mixed {
		$def = self::DEFINITIONS[$key] ?? null;
		if ($def === null) {
			throw new InvalidArgumentException('Unknown setting ' . $key);
		}
		$raw = $this->config->getAppValue(self::APP_ID, $key, $this->serialize($def['default']));
		return match ($def['type']) {
			'bool' => $raw === '1' || strtolower($raw) === 'true',
			'int' => (int)$raw,
			default => (string)$raw,
		};
	}

	public function getBool(string $key): bool {
		return (bool)$this->get($key);
	}

	public function getInt(string $key): int {
		return (int)$this->get($key);
	}

	public function getString(string $key): string {
		return (string)$this->get($key);
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed> the stored settings
	 */
	public function save(array $input): array {
		foreach ($input as $key => $value) {
			$def = self::DEFINITIONS[$key] ?? null;
			if ($def === null) {
				continue;
			}
			$value = match ($def['type']) {
				'bool' => (bool)$value,
				'int' => $this->clampInt($key, (int)$value),
				'enum' => in_array((string)$value, $def['values'], true) ? (string)$value : $def['default'],
				default => trim((string)$value),
			};
			$this->config->setAppValue(self::APP_ID, $key, $this->serialize($value));
		}
		return $this->getAll();
	}

	private function serialize(mixed $value): string {
		if (is_bool($value)) {
			return $value ? '1' : '0';
		}
		return (string)$value;
	}

	private function clampInt(string $key, int $value): int {
		return match ($key) {
			'min_size' => max(0, $value),
			'retention_days' => max(0, min(3650, $value)),
			'image_distance', 'doc_distance' => max(0, min(7, $value)),
			'batch_seconds' => max(10, min(600, $value)),
			'batch_files' => max(20, min(5000, $value)),
			'max_image_bytes', 'max_doc_bytes', 'max_archive_bytes', 'max_media_bytes', 'max_exact_bytes' => max(1048576, min(1099511627776, $value)),
			default => $value,
		};
	}

	/**
	 * Configuration handed to the browser.
	 *
	 * @return array<string, mixed>
	 */
	public function getClientConfig(): array {
		return [
			'imageDistance' => $this->getInt('image_distance'),
			'docDistance' => $this->getInt('doc_distance'),
			'keepStrategy' => $this->getString('keep_strategy'),
			'keepStrategies' => ['best_quality', 'newest', 'oldest', 'largest', 'shortest_path'],
			'autoScan' => $this->getString('auto_scan'),
		];
	}
}
