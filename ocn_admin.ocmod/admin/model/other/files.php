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

	public function listing(string $directory, string $search, int $page, int $limit, string $preferred = '', bool $unused = false): array {
		$this->directory($directory);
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
				if (($unused || $search !== '') && ++$scanned > self::SEARCH_LIMIT) {
					if ($unused) {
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
					if ($unused || $search !== '') {
						$pending[] = $path;
					}
					if ($match && !$unused) {
						$folders[] = $path;
					}
				} elseif ($match && preg_match('/\.(?:jpe?g|png|gif|webp|ico|svg)$/iD', $name) && is_file(self::ROOT . $path)) {
					$images[] = $path;
					if ($unused && count($images) > 2000) {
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
			$items[] = compact('name', 'path', 'href', 'thumb') + ['type' => 'image'];
		}
		return compact('directory', 'tree', 'items', 'page', 'limit', 'total', 'truncated', 'unused');
	}
}
