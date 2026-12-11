<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Standalone self-check for the pure hashing primitives. It has no Nextcloud
 * dependency, so it can be run anywhere PHP is available:
 *
 *   php tests/algorithm-check.php
 */

require __DIR__ . '/../lib/Service/Hashing/HashMath.php';
require __DIR__ . '/../lib/Service/Hashing/SimHash.php';
require __DIR__ . '/../lib/Service/Hashing/PerceptualHasher.php';
require __DIR__ . '/../lib/Service/Hashing/ArchiveHasher.php';

use OCA\DupFinderPlus\Service\Hashing\ArchiveHasher;
use OCA\DupFinderPlus\Service\Hashing\HashMath;
use OCA\DupFinderPlus\Service\Hashing\PerceptualHasher;
use OCA\DupFinderPlus\Service\Hashing\SimHash;

$failures = 0;

function check(bool $condition, string $message): void {
	global $failures;
	if ($condition) {
		echo "  ok   {$message}\n";
		return;
	}
	$failures++;
	echo "  FAIL {$message}\n";
}

echo "HashMath\n";
check(HashMath::hamming('0000000000000000', '0000000000000000') === 0, 'identical hashes have distance 0');
check(HashMath::hamming('0000000000000000', 'ffffffffffffffff') === 64, 'opposite hashes have distance 64');
check(HashMath::hamming('0000000000000001', '0000000000000003') === 1, 'single bit difference has distance 1');
check(HashMath::bitsToHex(0xFFFFFFFF, 0x00000000) === 'ffffffff00000000', 'bitsToHex keeps 32 bit halves unsigned');

$bandProperty = true;
for ($sample = 0; $sample < 200; $sample++) {
	$hash = sprintf('%08x%08x', random_int(0, 0xFFFFFFFF), random_int(0, 0xFFFFFFFF));
	$mutated = $hash;
	$flips = random_int(0, 7);
	for ($i = 0; $i < $flips; $i++) {
		$bit = random_int(0, 63);
		$value = hexdec($mutated[$bit >> 2]);
		$value ^= (1 << (3 - ($bit % 4)));
		$mutated = substr_replace($mutated, dechex((int)$value), $bit >> 2, 1);
	}
	$shared = array_intersect(HashMath::bands($hash), HashMath::bands($mutated));
	if ($shared === []) {
		$bandProperty = false;
		break;
	}
}
check($bandProperty, '8-band filter never loses a pair within Hamming distance 7');

echo "SimHash\n";
$original = 'Nextcloud is a suite of client-server software for creating and using file hosting services. '
	. 'It provides functionality similar to cloud storage services such as Dropbox or Google Drive. '
	. 'The duplicate finder hashes every file, groups exact copies, and compares documents with SimHash. '
	. 'Administrators can review each group and move redundant files to the trash.';
$edited = str_replace('move redundant files to the trash', 'move redundant files to the Nextcloud trash', $original);

$hashA = SimHash::hash($original);
$hashB = SimHash::hash($original);
$hashC = SimHash::hash($edited);
$hashD = SimHash::hash('Completely unrelated text about gardening, tomatoes, soil and watering schedules in summer.');

check(preg_match('/^[0-9a-f]{16}$/', $hashA) === 1, 'hash is 16 hex characters');
check($hashA === $hashB, 'hash is deterministic');
$nearDistance = HashMath::hamming($hashA, $hashC);
$farDistance = HashMath::hamming($hashA, $hashD);
check($nearDistance <= 20, "near-identical text distance is small (got {$nearDistance})");
check($farDistance > $nearDistance, "unrelated text is further away (got {$farDistance})");
check(SimHash::hash('') === '', 'empty text produces an empty hash');

echo "Perceptual dHash\n";
$perceptual = new PerceptualHasher();
$png = null;
if (function_exists('imagecreatetruecolor')) {
	$image = imagecreatetruecolor(20, 20);
	$black = imagecolorallocate($image, 0, 0, 0);
	$white = imagecolorallocate($image, 255, 255, 255);
	imagefilledrectangle($image, 0, 0, 9, 19, $black);
	imagefilledrectangle($image, 10, 0, 19, 19, $white);
	ob_start();
	imagepng($image);
	$png = ob_get_clean();
	imagedestroy($image);
}
if (is_string($png) && $png !== '') {
	$first = $perceptual->fromBytes($png);
	$second = $perceptual->fromBytes($png);
	check(is_array($first) && isset($first['hash']), 'dHash is produced from image bytes');
	check($first['hash'] === $second['hash'], 'dHash is deterministic');
	check($first['width'] === 20 && $first['height'] === 20, 'original dimensions are returned');
	check(preg_match('/^[0-9a-f]{16}$/', (string)$first['hash']) === 1, 'dHash is 16 hex characters');
} else {
	echo "  skip no GD/Imagick available\n";
}

echo "Archive CRC32 signature\n";
if (class_exists(ZipArchive::class)) {
	$archiveHasher = new ArchiveHasher();
	$base = sys_get_temp_dir() . '/df-check-' . bin2hex(random_bytes(6));
	$zipA = $base . '-a.zip';
	$zipB = $base . '-b.zip';
	$zipC = $base . '-c.zip';

	$zip = new ZipArchive();
	$zip->open($zipA, ZipArchive::CREATE);
	$zip->addFromString('docs/one.txt', str_repeat('alpha ', 500));
	$zip->addFromString('docs/two.txt', str_repeat('beta ', 500));
	$zip->close();

	$zip = new ZipArchive();
	$zip->open($zipB, ZipArchive::CREATE);
	$zip->addFromString('docs/two.txt', str_repeat('beta ', 500));
	$zip->addFromString('docs/one.txt', str_repeat('alpha ', 500));
	$zip->close();

	$zip = new ZipArchive();
	$zip->open($zipC, ZipArchive::CREATE);
	$zip->addFromString('docs/one.txt', str_repeat('alpha ', 500));
	$zip->addFromString('docs/two.txt', 'different content');
	$zip->close();

	$hashA = $archiveHasher->hashFile($zipA, 'a.zip', 'application/zip');
	$hashB = $archiveHasher->hashFile($zipB, 'b.zip', 'application/zip');
	$hashC = $archiveHasher->hashFile($zipC, 'c.zip', 'application/zip');

	check(is_string($hashA) && $hashA !== '', 'ZIP signature is produced');
	check($hashA === $hashB, 'entry order does not change the ZIP signature');
	check($hashA !== $hashC, 'different entries produce a different ZIP signature');
	check($archiveHasher->supports('archive.tar.gz', 'application/gzip'), 'supports tar.gz');
	check(!$archiveHasher->supports('photo.jpg', 'image/jpeg'), 'does not claim images');

	@unlink($zipA);
	@unlink($zipB);
	@unlink($zipC);

	$buildTar = static function (array $files): string {
		$tar = '';
		foreach ($files as $name => $content) {
			$header = str_pad($name, 100, "\0");
			$header .= str_pad('0000644', 8, "\0");
			$header .= str_pad('0000000', 8, "\0");
			$header .= str_pad('0000000', 8, "\0");
			$header .= sprintf('%011o', strlen($content)) . "\0";
			$header .= sprintf('%011o', 1700000000) . "\0";
			$header .= str_repeat(' ', 8);
			$header .= '0';
			$header = str_pad($header, 512, "\0");
			$tar .= $header . $content;
			$padding = (512 - (strlen($content) % 512)) % 512;
			$tar .= str_repeat("\0", $padding);
		}
		return $tar . str_repeat("\0", 1024);
	};

	$tarA = $base . '-a.tar';
	$tarB = $base . '-b.tar';
	$tarC = $base . '-c.tar';
	file_put_contents($tarA, $buildTar(['one.txt' => str_repeat('alpha ', 500), 'two.txt' => 'beta']));
	file_put_contents($tarB, $buildTar(['renamed-one.txt' => str_repeat('alpha ', 500), 'renamed-two.txt' => 'beta']));
	file_put_contents($tarC, $buildTar(['one.txt' => str_repeat('alpha ', 500), 'two.txt' => 'different']));

	$tarHashA = $archiveHasher->hashFile($tarA, 'a.tar', 'application/x-tar');
	$tarHashB = $archiveHasher->hashFile($tarB, 'b.tar', 'application/x-tar');
	$tarHashC = $archiveHasher->hashFile($tarC, 'c.tar', 'application/x-tar');
	check(is_string($tarHashA) && $tarHashA !== '', 'TAR signature is produced');
	check($tarHashA === $tarHashB, 'TAR entry names do not change the signature');
	check($tarHashA !== $tarHashC, 'different TAR content changes the signature');

	$tgzA = $base . '-a.tar.gz';
	file_put_contents($tgzA, gzencode((string)file_get_contents($tarA)));
	$tgzHashA = $archiveHasher->hashFile($tgzA, 'a.tar.gz', 'application/gzip');
	check($tgzHashA === $tarHashA, 'gzipped TAR produces the same signature');

	@unlink($tarA);
	@unlink($tarB);
	@unlink($tarC);
	@unlink($tgzA);
} else {
	echo "  skip no ZipArchive available\n";
}

echo "\n" . ($failures === 0 ? "All checks passed.\n" : "{$failures} check(s) failed.\n");
exit($failures === 0 ? 0 : 1);
