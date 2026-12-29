<?php
namespace Opencart\Admin\Model\Extension\OcnAdmin\Other;

use RuntimeException;

class Media extends \Opencart\System\Engine\Model {
	// Like common/filemanager, use an image-only allowlist. SVG requires a separate sanitiser.
	private const TYPES = [
		'jpg'  => IMAGETYPE_JPEG,
		'jpeg' => IMAGETYPE_JPEG,
		'png'  => IMAGETYPE_PNG,
		'gif'  => IMAGETYPE_GIF,
		'webp' => IMAGETYPE_WEBP,
		'ico'  => IMAGETYPE_ICO
	];

	private const TRANSLIT = [
		'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'е' => 'e', 'ё' => 'yo',
		'ж' => 'zh', 'з' => 'z', 'и' => 'i', 'й' => 'y', 'к' => 'k', 'л' => 'l', 'м' => 'm',
		'н' => 'n', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'у' => 'u',
		'ф' => 'f', 'х' => 'kh', 'ц' => 'ts', 'ч' => 'ch', 'ш' => 'sh', 'щ' => 'shch',
		'ъ' => '', 'ы' => 'y', 'ь' => '', 'э' => 'e', 'ю' => 'yu', 'я' => 'ya'
	];

	/** The caller resolves and authorises the destination directory, including its trailing slash. */
	public function upload(string $directory, array $file, bool $translit, bool $webp, string $separator = '-'): string {
		// OpenCart's Request::clean converts integer upload error codes to strings.
		$error = $file['error'] ?? null;
		if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE, '1', '2'], true)) {
			throw new RuntimeException('error_upload_size');
		}
		if (in_array($error, [UPLOAD_ERR_PARTIAL, '3'], true)) {
			throw new RuntimeException('error_upload_partial');
		}

		$source = $file['tmp_name'] ?? null;
		if (!in_array($error, [UPLOAD_ERR_OK, '0'], true) || !is_string($source) || !is_uploaded_file($source) || !is_string($file['name'] ?? null)) {
			throw new RuntimeException('error_upload');
		}

		$size = @filesize($source);
		$limit = (int)$this->config->get('config_file_max_size') * 1024 * 1024;
		if (!$size) {
			throw new RuntimeException('error_upload');
		}
		if ($size > $limit) {
			throw new RuntimeException('error_upload_size');
		}

		$raw = html_entity_decode($file['name'], ENT_QUOTES, 'UTF-8');
		$dot = strrpos($raw, '.');
		$extension = $dot === false ? '' : strtolower(substr($raw, $dot + 1));
		if (!isset(self::TYPES[$extension])) {
			throw new RuntimeException('error_file_type');
		}

		$convert = $webp && in_array($extension, ['jpg', 'jpeg', 'png'], true);
		$name = $this->name(substr($raw, 0, $dot), $translit, false, $separator) . '.' . ($convert ? 'webp' : $extension);
		if (strlen($name) > 255) {
			throw new RuntimeException('error_filename');
		}

		$info = @getimagesize($source);
		if (!$info || $info[2] !== self::TYPES[$extension]) {
			throw new RuntimeException('error_file_type');
		}

		if ($extension === 'ico') {
			$this->validateIcon($source, $size);
		} else {
			$this->checkMemory($info[0], $info[1], $size, $convert);
			$decode = 'imagecreatefrom' . ($extension === 'jpg' ? 'jpeg' : $extension);
			if (!function_exists($decode) || !($image = @$decode($source))) {
				throw new RuntimeException('error_file_type');
			}
			if (!$convert) {
				unset($image);
			}
		}

		// Exclusive creation also protects against simultaneous uploads and existing links.
		$path = $directory . $name;
		$output = @fopen($path, 'xb');
		if (!$output) {
			throw new RuntimeException(file_exists($path) || is_link($path) ? 'error_exists' : 'error_write');
		}

		$complete = false;
		try {
			if ($convert) {
				if (!function_exists('imagewebp') || !imagepalettetotruecolor($image)) {
					throw new RuntimeException('error_webp');
				}
				imagealphablending($image, false);
				imagesavealpha($image, true);
				if (!@imagewebp($image, $output, 85)) {
					throw new RuntimeException('error_webp');
				}
			} else {
				$input = @fopen($source, 'rb');
				if (!$input) {
					throw new RuntimeException('error_upload');
				}
				try {
					if (@stream_copy_to_stream($input, $output) !== $size) {
						throw new RuntimeException('error_write');
					}
				} finally {
					fclose($input);
				}
			}

			if (is_resource($output) && !@fclose($output)) {
				throw new RuntimeException('error_write');
			}
			if ($convert) {
				// GD can report success even if the encoder did not produce a valid file.
				$encoded = @getimagesize($path);
				if (!$encoded || $encoded[2] !== IMAGETYPE_WEBP || $encoded[0] !== $info[0] || $encoded[1] !== $info[1]) {
					throw new RuntimeException('error_webp');
				}
				if (filesize($path) > $limit) {
					throw new RuntimeException('error_upload_size');
				}
			}
			$complete = true;
		} finally {
			if (is_resource($output)) {
				fclose($output);
			}
			if (!$complete) {
				@unlink($path);
			}
		}

		return $name;
	}

	public function folder(string $directory, string $name, bool $translit, string $separator = '-'): string {
		$name = $this->name($name, $translit, true, $separator);
		$path = $directory . $name;
		if (!@mkdir($path, 0755)) {
			throw new RuntimeException(file_exists($path) || is_link($path) ? 'error_exists' : 'error_write');
		}

		$index = @fopen($path . '/index.html', 'xb');
		if (!$index) {
			@rmdir($path);
			throw new RuntimeException('error_write');
		}
		fclose($index);

		return $name;
	}

	public function renamed(string $name, string $extension, bool $translit, string $separator): string {
		$dot = strrpos($name, '.');
		if (!$dot || strcasecmp(substr($name, $dot + 1), $extension) !== 0) {
			throw new RuntimeException('error_filename');
		}
		$result = $this->name(substr($name, 0, $dot), $translit, false, $separator) . '.' . $extension;
		if (strlen($result) > 255) {
			throw new RuntimeException('error_filename');
		}
		return $result;
	}

	private function name(string $name, bool $translit, bool $folder, string $separator): string {
		$error = $folder ? 'error_folder' : 'error_filename';
		if (!in_array($separator, ['-', '_'], true)) {
			throw new RuntimeException($error);
		}
		$name = preg_replace('/\p{Zs}+/u', ' ', $name) ?? '';
		$name = trim($name, ' ');
		if (!preg_match('~^[\p{L}\p{N}_() -][\p{L}\p{N}_(). -]*$~uD', $name) || str_contains($name, '..')) {
			throw new RuntimeException($error);
		}

		// Keep a single extension even on servers which interpret multiple suffixes.
		$name = preg_replace('/[. ]+/', $separator, $name);
		if ($translit) {
			$name = strtr(mb_strtolower($name, 'UTF-8'), self::TRANSLIT);
			$name = trim(preg_replace('~[^a-z0-9_-]+~', $separator, $name), '-_');
		}

		if (!preg_match('~[\p{L}\p{N}]~u', $name) || strlen($name) > 255 || preg_match('~^(con|prn|aux|nul|com[1-9]|lpt[1-9])$~iD', $name)
			|| ($folder && (mb_strlen($name, 'UTF-8') < 3 || mb_strlen($name, 'UTF-8') > 128))) {
			throw new RuntimeException($error);
		}

		return $name;
	}

	/** Encode a checked catalog file in memory. Preview writes nothing to the catalog. */
	public function encodeWebp(string $source): string {
		if (!function_exists('imagewebp') || !(imagetypes() & IMG_WEBP)) {
			throw new RuntimeException('error_webp');
		}
		$size = filesize($source);
		$info = @getimagesize($source);
		$type = self::TYPES[strtolower(pathinfo($source, PATHINFO_EXTENSION))] ?? null;
		if (!$size || !$info || $info[2] !== $type || !in_array($type, [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
			throw new RuntimeException('error_unsupported');
		}
		if ($size > 16777216) {
			throw new RuntimeException('error_memory');
		}
		$this->checkMemory($info[0], $info[1], $size, true);
		if ($type === IMAGETYPE_PNG) {
			$stream = fopen($source, 'rb');
			try {
				fseek($stream, 8);
				while (strlen($header = fread($stream, 8)) === 8) {
					$chunk = substr($header, 4);
					if ($chunk === 'acTL') {
						throw new RuntimeException('error_animation');
					}
					if ($chunk === 'eXIf') {
						throw new RuntimeException('error_unsupported');
					}
					if ($chunk === 'IDAT') {
						break;
					}
					fseek($stream, unpack('N', $header)[1] + 4, SEEK_CUR);
				}
			} finally {
				fclose($stream);
			}
			$image = @imagecreatefrompng($source);
		} else {
			getimagesize($source, $markers);
			if (!$this->upright($markers['APP1'] ?? '')) {
				throw new RuntimeException('error_unsupported');
			}
			$image = @imagecreatefromjpeg($source);
		}
		if (!$image || !imagepalettetotruecolor($image)) {
			throw new RuntimeException('error_webp');
		}
		imagealphablending($image, false);
		imagesavealpha($image, true);
		ob_start();
		try {
			$encoded = @imagewebp($image, null, 85) ? ob_get_contents() : '';
		} finally {
			ob_end_clean();
		}
		$check = @getimagesizefromstring($encoded);
		if (!$check || $check[2] !== IMAGETYPE_WEBP || $check[0] !== $info[0] || $check[1] !== $info[1]) {
			throw new RuntimeException('error_webp');
		}
		if (strlen($encoded) >= $size) {
			throw new RuntimeException('error_larger');
		}
		return $encoded;
	}

	// GD ignores the orientation tag. Read IFD0 even when PHP has no EXIF extension.
	private function upright(string $marker): bool {
		if (!str_starts_with($marker, "Exif\0\0")) {
			return true;
		}
		$tiff = substr($marker, 6);
		$little = str_starts_with($tiff, "II\x2a\0");
		if (strlen($tiff) < 10 || (!$little && !str_starts_with($tiff, "MM\0\x2a"))) {
			return false;
		}
		$short = $little ? 'v' : 'n';
		$long = $little ? 'V' : 'N';
		$offset = unpack($long, $tiff, 4)[1];
		if ($offset < 8 || $offset + 2 > strlen($tiff)) {
			return false;
		}
		$count = unpack($short, $tiff, $offset)[1];
		$offset += 2;
		if ($offset + 12 * $count > strlen($tiff)) {
			return false;
		}
		for ($i = 0; $i < $count; $i++, $offset += 12) {
			if (unpack($short, $tiff, $offset)[1] === 0x112) {
				return unpack($short, $tiff, $offset + 2)[1] === 3 && unpack($long, $tiff, $offset + 4)[1] === 1
					&& unpack($short, $tiff, $offset + 8)[1] === 1;
			}
		}
		return true;
	}

	private function checkMemory(int $width, int $height, int $size, bool $convert): void {
		// Bound native GD allocations even when PHP's memory_limit is unlimited.
		if ($width < 1 || $height < 1 || $width > 16383 || $height > 16383 || $width * $height > 32000000) {
			throw new RuntimeException('error_memory');
		}
		$raw = trim((string)ini_get('memory_limit'));
		$limit = (int)$raw * match (strtolower(substr($raw, -1))) {
			'g' => 1073741824,
			'm' => 1048576,
			'k' => 1024,
			default => 1
		};
		$needed = $width * $height * ($convert ? 16 : 8) + $size + 8388608;
		if ($limit > 0 && memory_get_usage(true) + $needed > $limit) {
			throw new RuntimeException('error_memory');
		}
	}

	// GD has no ICO decoder. Validate the directory and embedded PNG/DIB payloads.
	private function validateIcon(string $source, int $size): void {
		$header = @file_get_contents($source, false, null, 0, 6);
		if (!$header || strlen($header) !== 6 || substr($header, 0, 4) !== "\0\0\1\0") {
			throw new RuntimeException('error_file_type');
		}
		$count = unpack('v', substr($header, 4))[1];
		if (!$count || $count > 256 || 6 + 16 * $count > $size) {
			throw new RuntimeException('error_file_type');
		}
		for ($i = 0; $i < $count; $i++) {
			$entry = unpack('Vlength/Voffset', file_get_contents($source, false, null, 14 + 16 * $i, 8));
			if ($entry['offset'] < 6 + 16 * $count || $entry['length'] < 40 || $entry['offset'] + $entry['length'] > $size) {
				throw new RuntimeException('error_file_type');
			}
			$magic = file_get_contents($source, false, null, $entry['offset'], 8);
			if ($magic !== "\x89PNG\r\n\x1a\n" && !in_array(unpack('V', $magic)[1], [40, 52, 56, 108, 124], true)) {
				throw new RuntimeException('error_file_type');
			}
		}
	}
}
