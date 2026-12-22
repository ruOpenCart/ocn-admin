<?php
namespace Opencart\Admin\Model\Extension\OcnAdmin;

class ServiceCache extends \Opencart\System\Engine\Model {
	private const GROUPS = ['system', 'twig', 'images', 'modifications'];

	public function stats(): array {
		$groups = [];
		foreach (self::GROUPS as $group) {
			try {
				$groups[$group] = $this->scan($group, false) + ['available' => true];
			} catch (\RuntimeException $e) {
				$groups[$group] = ['count' => 0, 'bytes' => 0, 'available' => false];
			}
		}
		return $groups;
	}

	public function clear(string $group): array {
		// OC4 reads live overrides from extension/ocmod. Only its own refresh may replace them.
		if (!in_array($group, self::GROUPS, true) || $group === 'modifications') {
			throw new \RuntimeException('unsupported');
		}
		return $this->scan($group, true);
	}

	private function scan(string $group, bool $delete): array {
		if ($group === 'system' && strtolower((string)$this->config->get('cache_engine')) !== 'file') {
			throw new \RuntimeException('unsupported');
		}
		$root = match ($group) {
			'images' => DIR_IMAGE . 'cache',
			'modifications' => DIR_EXTENSION . 'ocmod',
			default => rtrim(DIR_CACHE, '/\\')
		};
		$root = str_replace('\\', '/', $root);
		if (basename($root) !== ($group === 'modifications' ? 'ocmod' : 'cache') || is_link($root)) {
			throw new \RuntimeException('unsupported');
		}
		$count = $bytes = 0;
		if (!file_exists($root) && in_array($group, ['images', 'modifications'], true)) {
			return compact('count', 'bytes');
		}
		foreach ($this->files($root, $group, '') as $file) {
			clearstatcache(true);
			$size = @filesize($file);
			if ($size === false || !$this->local($file) || !is_file($file)) {
				continue;
			}
			if ($delete && !@unlink($file)) {
				throw new \RuntimeException('write');
			}
			$count++;
			$bytes += $size;
		}
		return compact('count', 'bytes');
	}

	/** Process one directory at a time, never following links or scanning unrelated trees. */
	private function files(string $root, string $group, string $relative): \Generator {
		$dir = $root . $relative;
		if (!$this->local($dir) || !is_dir($dir)) {
			throw new \RuntimeException('unsupported');
		}
		$names = @scandir($dir, SCANDIR_SORT_NONE);
		if ($names === false) {
			throw new \RuntimeException('write');
		}
		foreach ($names as $name) {
			if ($name[0] === '.' || str_contains($name, '\\')) {
				continue;
			}
			$path = $dir . '/' . $name;
			if (is_link($path)) {
				continue;
			}
			if (is_dir($path)) {
				$descend = match ($group) {
					'system' => false,
					'twig' => (!$relative && $name === 'template') || ($relative === '/template' && preg_match('/^[a-f0-9]{2}$/D', $name)),
					'modifications' => $relative || in_array($name, ['admin', 'catalog', 'system', 'extension'], true),
					'images' => !in_array(strtolower($name), ['cache', 'trash', 'ocn_trash', 'ocn-trash'], true)
				};
				if ($descend && $this->local($path)) {
					yield from $this->files($root, $group, $relative . '/' . $name);
				}
				continue;
			}
			$match = match ($group) {
				'system' => preg_match('/^cache\.[a-zA-Z0-9._-]+\.[0-9]+$/D', $name),
				'twig' => preg_match('#^/template/[a-f0-9]{2}$#D', $relative) && str_starts_with($name, basename($relative)) && preg_match('/^[a-f0-9]{32}\.php$/D', $name),
				'modifications' => $relative && preg_match('/\.(php|twig)$/D', $name),
				'images' => $this->derivative($relative, $name)
			};
			if ($match) {
				yield $path;
			}
		}
	}

	/** Require the original so an orphan or a manually uploaded image cannot be mistaken for a disposable thumbnail. */
	private function derivative(string $relative, string $name): bool {
		if (!preg_match('/^(.+)-[1-9][0-9]*x[1-9][0-9]*\.(jpe?g|png|gif|webp)$/iD', $name, $matches)) {
			return false;
		}
		$original = str_replace('\\', '/', rtrim(DIR_IMAGE, '/\\')) . $relative . '/' . $matches[1] . '.' . $matches[2];
		return $this->local($original) && is_file($original);
	}

	private function local(string $path): bool {
		$actual = realpath($path);
		return $actual !== false && !is_link($path) && str_replace('\\', '/', $actual) === $path;
	}
}
