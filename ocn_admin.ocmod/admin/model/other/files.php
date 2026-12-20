<?php
namespace Opencart\Admin\Model\Extension\OcnAdmin\Other;

class Files extends \Opencart\System\Engine\Model {
	private const ROOT = DIR_IMAGE . 'catalog/';
	private const SEARCH_LIMIT = 15000;

	public function directory(string $path): string {
		$dir = self::ROOT;
		if ($path !== '') {
			foreach (explode('/', $path) as $part) {
				if ($part === '' || $part[0] === '.' || preg_match('/[\\\\:\x00-\x1f]|[. ]$/', $part) || is_link($dir . $part)) {
					throw new \RuntimeException('error_directory');
				}
				$dir .= $part . '/';
			}
		}
		$real = realpath($dir);
		if (!$real || !is_dir($dir) || !is_readable($dir) || !str_starts_with($real . DIRECTORY_SEPARATOR, realpath(self::ROOT) . DIRECTORY_SEPARATOR)) {
			throw new \RuntimeException('error_directory');
		}
		return $dir;
	}

	private function children(string $parent): \Generator {
		$prefix = $parent === '' ? '' : $parent . '/';
		$handle = @opendir(self::ROOT . $prefix);
		if (!$handle) {
			return;
		}
		try {
			while (($name = readdir($handle)) !== false) {
				if ($name[0] !== '.' && !preg_match('/[\\\\:\x00-\x1f]|[. ]$/', $name) && !is_link(self::ROOT . $prefix . $name)) {
					yield $prefix . $name => $name;
				}
			}
		} finally {
			closedir($handle);
		}
	}

	public function listing(string $directory, string $search, int $page, int $limit, string $preferred = '', bool $unused = false, string $mode = ''): array {
		$this->directory($directory);
		$special = $unused || in_array($mode, ['duplicates', 'webp'], true);
		$limit = in_array($limit, [24, 48, 96], true) ? $limit : 24;
		$tree = $folders = $images = [];
		$truncated = false;
		$pending = [$directory];
		$scanned = 0;
		$ancestor = '';
		if ($directory !== '') {
			foreach (explode('/', $directory) as $part) {
				foreach ($this->children($ancestor) as $path => $name) {
					if (is_dir(self::ROOT . $path)) {
						$tree[] = compact('name', 'path');
					}
				}
				$ancestor .= ($ancestor === '' ? '' : '/') . $part;
			}
		}

		while ($pending) {
			$parent = array_pop($pending);
			foreach ($this->children($parent) as $path => $name) {
				if (($special || $search !== '') && ++$scanned > self::SEARCH_LIMIT) {
					if ($special) {
						throw new \RuntimeException('error_limit');
					}
					$truncated = true;
					break 2;
				}
				$match = $search === '' || mb_stripos($name, $search, 0, 'UTF-8') !== false;
				if (is_dir(self::ROOT . $path)) {
					if ($parent === $directory) {
						$tree[] = compact('name', 'path');
					}
					if ($special || $search !== '') {
						$pending[] = $path;
					}
					if ($match && !$special) {
						$folders[] = $path;
					}
				} elseif (($match || $mode === 'duplicates') && preg_match('/\.(?:jpe?g|png|gif|webp|ico|svg)$/iD', $name) && is_file(self::ROOT . $path)) {
					if ($mode === 'webp' && (!preg_match('/\.(?:jpe?g|png)$/iD', $name) || in_array($path, ['cart.png', 'profile-pic.png', 'opencart-logo.png'], true))) {
						continue;
					}
					$images[] = $path;
					if ($special && count($images) > 2000) {
						throw new \RuntimeException('error_limit');
					}
				}
			}
		}

		usort($tree, static fn(array $a, array $b): int => strnatcasecmp($a['path'], $b['path']));
		if ($unused && $images) {
			$this->load->model('extension/ocn_admin/other/references');
			$refs = $this->model_extension_ocn_admin_other_references->inspect($images);
			$images = array_filter($images, static fn(string $path): bool =>
				isset($refs[$path]) && $refs[$path]['references'] === 0 && !$refs[$path]['blocked']
				&& !in_array($path, ['cart.png', 'profile-pic.png', 'opencart-logo.png', 'opencart.ico'], true)
			);
		}
		natcasesort($folders);
		natcasesort($images);
		$groups = [];
		if ($mode === 'duplicates') {
			$sizes = $buckets = [];
			$budget = 536870912;
			foreach ($images as $path) {
				$sizes[filesize(self::ROOT . $path)][] = $path;
			}
			foreach ($sizes as $bytes => $paths) {
				if (!$bytes || count($paths) < 2) {
					continue;
				}
				foreach ($paths as $path) {
					$budget -= $bytes;
					if ($budget < 0) {
						throw new \RuntimeException('error_limit');
					}
					$hash = @hash_file('sha256', self::ROOT . $path);
					if ($hash) {
						$buckets[$hash][] = $path;
					}
				}
			}
			$images = [];
			foreach ($buckets as $hash => $paths) {
				if (count($paths) < 2 || ($search !== '' && !array_filter($paths, static fn($p) => mb_stripos(basename($p), $search) !== false))) {
					continue;
				}
				foreach ($paths as $path) {
					$groups[$path] = substr($hash, 0, 12);
					$images[] = $path;
				}
			}
		}
		$paths = array_merge($folders, $images);
		$total = count($paths);
		if ($preferred !== '' && ($index = array_search($preferred, $paths, true)) !== false) {
			$page = intdiv($index, $limit) + 1;
		}
		$page = max(1, min($page, (int)ceil($total / $limit)));
		$items = [];
		$this->load->model('tool/image');
		foreach (array_slice($paths, ($page - 1) * $limit, $limit) as $path) {
			$name = basename($path);
			if (is_dir(self::ROOT . $path)) {
				$items[] = compact('name', 'path') + ['type' => 'directory'];
				continue;
			}
			$href = HTTP_CATALOG . 'image/catalog/' . implode('/', array_map('rawurlencode', explode('/', $path)));
			$thumb = $href;
			if (!preg_match('/\.(?:ico|svg)$/iD', $name)) {
				$size = @getimagesize(self::ROOT . $path);
				if ($size && $size[0] * $size[1] <= 12000000) {
					try {
						$url = $this->model_tool_image->resize(htmlspecialchars('catalog/' . $path, ENT_QUOTES, 'UTF-8'), 120, 120);
						if ($url) {
							$thumb = str_replace(['%', '#', '?'], ['%25', '%23', '%3F'], $url);
						}
					} catch (\Throwable $e) {
						// An unsupported codec should not block the whole folder.
					}
				}
			}
			$items[] = compact('name', 'path', 'href', 'thumb') + ['type' => 'image', 'group' => $groups[$path] ?? '', 'bytes' => filesize(self::ROOT . $path)];
		}
		return compact('directory', 'tree', 'items', 'page', 'limit', 'total', 'truncated', 'unused', 'mode');
	}
}
