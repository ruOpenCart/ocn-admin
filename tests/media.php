<?php
// php ocn/admin/tests/media.php — CLI-only fixtures, no store or HTTP server.
namespace Opencart\Admin\Model\Extension\OcnAdmin\Other;

use Opencart\System\Engine;
use RuntimeException;

if (PHP_SAPI !== 'cli') {
	exit;
}

require dirname(__DIR__, 3) . '/upload/system/engine/registry.php';
require dirname(__DIR__, 3) . '/upload/system/engine/config.php';
require dirname(__DIR__, 3) . '/upload/system/engine/model.php';
require __DIR__ . '/../ocn_admin.ocmod/admin/model/other/media.php';

// Supply only the fixture as the trusted PHP multipart upload in this process.
function is_uploaded_file(string $path): bool {
	return $path === $GLOBALS['source'];
}

function check(bool $ok, string $message): void {
	if (!$ok) {
		throw new RuntimeException($message);
	}
}

function rejects(callable $action, string $reason): void {
	try {
		$action();
	} catch (RuntimeException $e) {
		check($reason === $e->getMessage(), 'Expected ' . $reason . ', got ' . $e->getMessage());
		return;
	}
	throw new RuntimeException('Expected ' . $reason);
}

$registry = new Engine\Registry();
$registry->config = new Engine\Config();
$registry->config->set('config_file_max_size', '1');
$media = new Media($registry);
$base = sys_get_temp_dir() . '/ocn-media-' . bin2hex(random_bytes(8)) . '/';
check(mkdir($base, 0700), 'Temporary directory');
define('DIR_STORAGE', $base);
require __DIR__ . '/../ocn_admin.ocmod/admin/model/other/upload_attempt.php';
$source = $base . 'fixture.tmp';
$upload = function(string $name, bool $translit = false, bool $webp = false) use ($media, $base, $source): string {
	clearstatcache(true, $source);
	// OpenCart passes string error codes. Client-supplied MIME and size are not trusted.
	return $media->upload($base, ['tmp_name' => $source, 'name' => $name, 'error' => '0', 'size' => '1', 'type' => 'image/png'], $translit, $webp);
};

try {
	check($media->folder($base, 'Новые товары', true) === 'novye-tovary', 'Folder transliteration');
	check(is_file($base . 'novye-tovary/index.html'), 'Missing directory index');
	check($media->folder($base, 'Фото', false) === 'Фото', 'Folder name');
	rejects(fn() => $media->folder($base, 'Новые товары', true), 'error_exists');
	foreach (['../bad', '..', 'a/b', 'a\\b', '.hidden', 'ab', 'NUL', 'a&amp;b', str_repeat('x', 129)] as $invalid) {
		rejects(fn() => $media->folder($base, $invalid, false), 'error_folder');
	}

	rejects(fn() => $media->upload($base, ['tmp_name' => __FILE__, 'error' => 0, 'name' => 'fake.gif'], false, false), 'error_upload');
	rejects(fn() => $media->upload($base, ['error' => '1'], false, false), 'error_upload_size');
	rejects(fn() => $media->upload($base, ['error' => '3'], false, false), 'error_upload_partial');
	file_put_contents($source, 'not an image');
	rejects(fn() => $upload('fake.png'), 'error_file_type');
	file_put_contents($source, str_repeat('x', 1048577));
	rejects(fn() => $upload('large.jpg'), 'error_upload_size');

	$image = imagecreatetruecolor(12, 10);
	imagealphablending($image, false);
	imagesavealpha($image, true);
	imagefill($image, 0, 0, imagecolorallocatealpha($image, 180, 80, 220, 64));
	imagepng($image, $source);
	foreach (['../file.png', 'a\b.png', '.hidden.png', 'CON.png', str_repeat('x', 252) . '.png'] as $invalid) {
		rejects(fn() => $upload($invalid), 'error_filename');
	}
	foreach (['other.jpg', 'other.webp', 'other.php', 'other.svg', 'other.ico'] as $invalid) {
		rejects(fn() => $upload($invalid), 'error_file_type');
	}
	check($upload('Мой файл.PNG') === 'Мой-файл.png', 'Replace spaces even without transliteration');
	check($media->renamed('Изображение  номер 1.png', 'png', true, '_') === 'izobrazhenie_nomer_1.png', 'Separator');
	rejects(fn() => $media->renamed('one.jpg', 'png', true, '_'), 'error_filename');
	rejects(fn() => $media->renamed('one.png', 'png', true, '/'), 'error_filename');
	check($upload('Деталь.2026.png', true) === 'detal-2026.png', 'Russian transliteration');
	check($upload('test.php.png') === 'test-php.png', 'Multiple extensions');

	$attempts = new UploadAttempt($registry);
	$newId = static fn(int $age = 0): string => (time() - $age) . '-' . bin2hex(random_bytes(16));
	$id = $newId();
	$scope = [7, 'test-session', '', 'replay.png', false, false, '-'];
	$unexpected = static fn() => throw new \LogicException('Upload ran again');
	$initial = $attempts->run($id, $scope, fn() => $upload('replay.png'));
	check($initial === ['path' => 'replay.png'], 'Initial receipt');
	check(copy($base . 'replay.png', $base . 'moved.png') && unlink($base . 'replay.png'), 'Simulate move after lost response');
	check($attempts->run($id, $scope, $unexpected) === $initial, 'Lost response must replay the receipt');
	check(!file_exists($base . 'replay.png'), 'A retry recreated the moved file');
	$otherScope = $scope;
	$otherScope[0] = 8;
	check($attempts->run($id, $otherScope, $unexpected)['unconfirmed'] === true, 'Receipt crossed administrator scopes');
	$otherScope = $scope;
	$otherScope[2] = 'other-folder';
	check($attempts->run($id, $otherScope, $unexpected)['unconfirmed'] === true, 'Receipt crossed folders');
	check($attempts->run($newId(86401), $scope, $unexpected)['error'] === 'error_upload_expired', 'Expired retry was accepted');

	$id = $newId();
	$partial = fn() => $media->upload($base, ['error' => '3'], false, false);
	check($attempts->run($id, $scope, $partial)['retryable'] === true, 'Partial transfer should allow retry');
	check($attempts->run($id, $scope, fn() => $upload('replay.png')) === $initial, 'Retry should save a missing file');
	check($attempts->run($id, $scope, $unexpected) === $initial, 'Successful retry should be idempotent');
	$conflict = $attempts->run($newId(), $scope, fn() => $upload('replay.png'));
	check($conflict['error'] === 'error_exists' && !$conflict['retryable'], 'A name conflict must not be retryable');
	check(file_get_contents($base . 'replay.png') === file_get_contents($source), 'A conflict changed the saved file');

	$id = $newId();
	try {
		$attempts->run($id, $scope, function () use ($attempts, $id, $scope, $unexpected, $upload): string {
			$parallel = $attempts->run($id, $scope, $unexpected);
			check($parallel['error'] === 'error_busy' && $parallel['retryable'], 'Parallel request should wait for the first');
			$upload('interrupted.png');
			throw new \LogicException('Simulated interruption after writing');
		});
		throw new \UnexpectedValueException('Interrupt fixture did not run');
	} catch (\LogicException $e) {
		check($e->getMessage() === 'Simulated interruption after writing', $e->getMessage());
	}
	$interrupted = $attempts->run($id, $scope, $unexpected);
	check($interrupted['unconfirmed'] && empty($interrupted['retryable']), 'An interrupted filesystem write must not be replayed');
	check(is_file($base . 'interrupted.png'), 'Retry changed the interrupted write');

	$png = file_get_contents($source);
	check(file_get_contents($base . 'Мой-файл.png') === $png, 'Unmodified PNG');
	$ico = pack('vvvCCCCvvVV', 0, 1, 1, 12, 10, 0, 0, 1, 32, strlen($png), 22) . $png;
	file_put_contents($source, $ico);
	check($upload('favicon.ico', false, true) === 'favicon.ico' && file_get_contents($base . 'favicon.ico') === $ico, 'ICO');
	file_put_contents($source, substr($ico, 0, 23));
	rejects(fn() => $upload('broken.ico'), 'error_file_type');
	file_put_contents($source, substr_replace($png, pack('NN', 16000, 16000), 16, 8));
	rejects(fn() => $upload('oversized.png'), 'error_memory');
	check(!file_exists($base . 'oversized.png'), 'Oversized image was written');
	file_put_contents($source, substr($png, 0, 26));
	rejects(fn() => $upload('truncated.png'), 'error_file_type');
	imagegif($image, $source);
	check($upload('demo.gif', true, true) === 'demo.gif' && file_get_contents($base . 'demo.gif') === file_get_contents($source), 'GIF unchanged');
	imagejpeg($image, $source);
	check($upload('demo.jpeg') === 'demo.jpeg', 'JPEG');
	if (function_exists('imagewebp') && function_exists('imagecreatefromwebp')) {
		// Batch preview returns bytes without changing the source. Include both
		// byte orders of the orientation tag even when PHP EXIF is not loaded.
		$jpeg = file_get_contents($base . 'demo.jpeg');
		foreach (['II' => 'vVv', 'MM' => 'nNn'] as $order => $format) {
			foreach ([1, 6] as $orientation) {
				$tiff = $order . pack($format, 42, 8, 1) . pack($order === 'II' ? 'vvVvvV' : 'nnNnnN', 274, 3, 1, $orientation, 0, 0);
				$exif = "Exif\0\0" . $tiff;
				$fixture = substr($jpeg, 0, 2) . "\xff\xe1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2);
				$file = $base . 'orientation.jpg';
				file_put_contents($file, $fixture);
				if ($orientation === 1) {
					$encoded = $media->encodeWebp($file);
					check(strlen($encoded) < strlen($fixture) && getimagesizefromstring($encoded)[2] === IMAGETYPE_WEBP, 'WebP preview');
				} else {
					rejects(fn() => $media->encodeWebp($file), 'error_unsupported');
				}
				check(file_get_contents($file) === $fixture, 'Preview modified its source');
			}
		}
		$animation = $base . 'animated.png';
		file_put_contents($animation, substr_replace($png, pack('N', 8) . 'acTL' . pack('NNN', 2, 0, 0), 33, 0));
		rejects(fn() => $media->encodeWebp($animation), 'error_animation');
		check($upload('photo.JPEG', true, true) === 'photo.webp', 'JPEG conversion');
		$previous = file_get_contents($base . 'photo.webp');
		file_put_contents($source, $png);
		rejects(fn() => $upload('photo.png', false, true), 'error_exists');
		check(file_get_contents($base . 'photo.webp') === $previous, 'Existing file changed');
		check($upload('Ёлка.png', true, true) === 'yolka.webp', 'PNG conversion');
		$webp = imagecreatefromwebp($base . 'yolka.webp');
		check(abs((imagecolorat($webp, 1, 1) >> 24) - 64) <= 1, 'PNG transparency lost');
		imagewebp($image, $source);
		check($upload('keep.webp', true, true) === 'keep.webp' && file_get_contents($base . 'keep.webp') === file_get_contents($source), 'WebP unchanged');
	} else {
		rejects(fn() => $upload('photo.jpg', false, true), 'error_webp');
		check(!file_exists($base . 'photo.webp'), 'Partial output');
	}
	echo "OK: media validation, WebP, collisions, retry receipts, parallel and interrupted writes\n";
} finally {
	foreach (new \FilesystemIterator($base) as $entry) {
		if ($entry->isDir()) {
			if ($entry->getFilename() === 'ocn_image_uploads') {
				foreach (new \FilesystemIterator($entry->getPathname()) as $receipt) {
					unlink($receipt->getPathname());
				}
			}
			if (is_file($entry->getPathname() . '/index.html')) {
				unlink($entry->getPathname() . '/index.html');
			}
			rmdir($entry->getPathname());
		} else {
			unlink($entry->getPathname());
		}
	}
	rmdir($base);
}
