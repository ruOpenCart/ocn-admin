<?php
namespace Opencart\Admin\Model\Extension\OcnAdmin\Other;

use RuntimeException;

class Trash extends \Opencart\System\Engine\Model {
	private const ARCHIVE = DIR_STORAGE . 'ocn_image_trash/';
	private const ID = '~^(\d{8}-\d{6})-[a-f0-9]{32}\.bin$~D';
	private const TYPES = [
		'jpg' => IMAGETYPE_JPEG, 'jpeg' => IMAGETYPE_JPEG, 'png' => IMAGETYPE_PNG,
		'gif' => IMAGETYPE_GIF, 'webp' => IMAGETYPE_WEBP, 'ico' => IMAGETYPE_ICO
	];

	public function listing(string $search, int $page, int $limit): array {
		$directory = '';
		$tree = $items = [];
		$mode = 'trash';
		$unused = $truncated = false;
		$limit = in_array($limit, [24, 48, 96], true) ? $limit : 24;
		$ids = [];
		$this->checkArchive();
		if (is_dir(self::ARCHIVE)) {
			$handle = @opendir(self::ARCHIVE);
			if (!$handle) {
				throw new RuntimeException('error_trash');
			}
			try {
				while (($id = readdir($handle)) !== false) {
					if (!preg_match(self::ID, $id)) {
						continue;
					}
					if (count($ids) >= 15000) {
						$truncated = true;
						break;
					}
					$ids[] = $id;
				}
			} finally {
				closedir($handle);
			}
		}

		rsort($ids, SORT_STRING);
		$total = 0;
		$page = max(1, min($page, (int)ceil(count($ids) / $limit)));
		$last = [];
		foreach ($ids as $id) {
			try {
				$entry = $this->entry($id);
			} catch (RuntimeException $e) {
				// A broken metadata pair must not hide other backups.
				continue;
			}
			if ($search !== '' && mb_stripos($entry['path'], $search, 0, 'UTF-8') === false) {
				continue;
			}
			unset($entry['sha256']);
			if ($total % $limit === 0) {
				$last = [];
			}
			$last[] = $entry;
			if (intdiv($total, $limit) + 1 === $page) {
				$items[] = $entry;
			}
			$total++;
		}
		if (!$items) {
			$page = max(1, (int)ceil($total / $limit));
			$items = $last;
		}
		return compact('mode', 'directory', 'tree', 'items', 'page', 'limit', 'total', 'truncated', 'unused');
	}

	public function image(string $id): array {
		$entry = $this->verified($id);
		return ['file' => self::ARCHIVE . $id, 'mime' => $entry['mime']];
	}

	/** The caller holds the same exclusive lock as Organizer::process. */
	public function restore(string $id): string {
		$entry = $this->verified($id);
		$path = $entry['path'];
		$source = self::ARCHIVE . $id;
		$parent = str_contains($path, '/') ? substr($path, 0, strrpos($path, '/')) : '';
		if (is_link(DIR_IMAGE . 'catalog')) {
			throw new RuntimeException('error_restore');
		}

		$this->load->model('extension/ocn_admin/other/files');
		try {
			$directory = $this->model_extension_ocn_admin_other_files->directory($parent);
		} catch (RuntimeException $e) {
			throw new RuntimeException('error_restore');
		}
		$target = $directory . $entry['name'];
		$in = @fopen($source, 'rb');
		if (!$in) {
			throw new RuntimeException('error_restore');
		}
		$out = @fopen($target, 'xb');
		if (!$out) {
			fclose($in);
			throw new RuntimeException(file_exists($target) || is_link($target) ? 'error_exists' : 'error_restore');
		}

		$copied = false;
		try {
			$copied = @stream_copy_to_stream($in, $out) === $entry['bytes'] && @fflush($out);
		} finally {
			fclose($in);
			$closed = @fclose($out);
			if (!$copied || !$closed || is_link($target) || @hash_file('sha256', $target) !== $entry['sha256']) {
				@unlink($target);
				throw new RuntimeException('error_restore');
			}
		}

		// Only retire a backup after the complete destination has been read back.
		if (!@unlink($source . '.json')) {
			throw new RuntimeException('error_restore');
		}
		@unlink($source);
		return $path;
	}

	private function checkArchive(): void {
		$folder = rtrim(self::ARCHIVE, '/');
		if (is_link($folder) || (file_exists($folder) && !is_dir($folder))) {
			throw new RuntimeException('error_trash');
		}
	}

	private function entry(string $id): array {
		if (!preg_match(self::ID, $id, $match)) {
			throw new RuntimeException('error_trash');
		}
		$date = \DateTimeImmutable::createFromFormat('!Ymd-His', $match[1]);
		$file = self::ARCHIVE . $id;
		$json = $file . '.json';
		if (!$date || $date->format('Ymd-His') !== $match[1] || is_link($file) || is_link($json) || !is_file($file) || !is_file($json)) {
			throw new RuntimeException('error_trash');
		}
		$raw = @file_get_contents($json, false, null, 0, 16385);
		$meta = $raw && strlen($raw) <= 16384 ? json_decode($raw, true, 4) : null;
		$path = $meta['path'] ?? null;
		$sha256 = $meta['sha256'] ?? null;
		$bytes = @filesize($file);
		if (!$bytes || !is_string($path) || !is_string($sha256) || !preg_match('~^[a-f0-9]{64}$~D', $sha256)
			|| preg_match('~[\\\\:\x00-\x1f]|(?:^|/)(?:[.]|/|$)|[. ]/~', $path)) {
			throw new RuntimeException('error_trash');
		}
		$name = basename($path);
		$deleted = $date->format('Y-m-d H:i:s');
		return compact('id', 'name', 'path', 'bytes', 'deleted', 'sha256') + ['type' => 'image'];
	}

	private function verified(string $id): array {
		$this->checkArchive();
		$entry = $this->entry($id);
		$file = self::ARCHIVE . $id;
		$name = $entry['name'];
		$extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
		// Never serve active content or publish multi-extension server handlers.
		if (!isset(self::TYPES[$extension]) || !preg_match('~^[\p{L}\p{N} _()-]+\.[a-z0-9]+$~iuD', $name)
			|| preg_match('~^(?:con|prn|aux|nul|com[1-9]|lpt[1-9]) *\.~i', $name)
			|| @hash_file('sha256', $file) !== $entry['sha256']) {
			throw new RuntimeException('error_trash');
		}
		$info = @getimagesize($file);
		if (!$info || !$info[0] || !$info[1] || $info[2] !== self::TYPES[$extension]) {
			throw new RuntimeException('error_trash');
		}
		if ($extension === 'ico') {
			$header = @file_get_contents($file, false, null, 0, 22);
			if (!$header || strlen($header) !== 22 || substr($header, 0, 4) !== "\0\0\1\0") {
				throw new RuntimeException('error_trash');
			}
			$data = unpack('vcount/x8/Vlength/Voffset', $header, 4);
			if (!$data['count'] || $data['offset'] < 6 + 16 * $data['count'] || $data['length'] < 40 || $data['offset'] + $data['length'] > $entry['bytes']) {
				throw new RuntimeException('error_trash');
			}
			$magic = @file_get_contents($file, false, null, $data['offset'], 8);
			if ($magic !== "\x89PNG\r\n\x1a\n" && (!is_string($magic) || strlen($magic) !== 8 || !in_array(unpack('V', $magic)[1], [40, 52, 56, 108, 124], true))) {
				throw new RuntimeException('error_trash');
			}
		} else {
			$decode = 'imagecreatefrom' . ($extension === 'jpg' ? 'jpeg' : $extension);
			$raw = trim((string)ini_get('memory_limit'));
			$limit = (int)$raw * match (strtolower(substr($raw, -1))) {
				'g' => 1073741824, 'm' => 1048576, 'k' => 1024, default => 1
			};
			$pixels = $info[0] * $info[1];
			if ($pixels > 32000000 || ($limit > 0 && memory_get_usage(true) + $pixels * 8 + $entry['bytes'] + 8388608 > $limit)
				|| !function_exists($decode) || !@$decode($file)) {
				throw new RuntimeException('error_trash');
			}
		}
		$entry['mime'] = image_type_to_mime_type($info[2]);
		return $entry;
	}
}
