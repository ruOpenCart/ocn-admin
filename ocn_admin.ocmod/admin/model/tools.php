<?php
namespace Opencart\Admin\Model\Extension\OcnAdmin;

class Tools extends \Opencart\System\Engine\Model {
	/** Return the resulting state. The original setting must still match the one displayed. */
	public function maintenance(bool $expected, bool $enabled): bool {
		$table = '`' . DB_PREFIX . 'setting`';
		$where = "`store_id` = 0 AND `code` = 'config' AND `key` = 'config_maintenance' AND `serialized` = 0";

		try {
			$rows = $this->db->query("SELECT `setting_id`, `value` FROM $table WHERE $where")->rows;
		} catch (\Throwable $e) {
			throw new \RuntimeException('write', 0, $e);
		}

		if (count($rows) !== 1 || !in_array($rows[0]['value'], ['0', '1', ''], true)) {
			throw new \RuntimeException('unsupported');
		}

		$current = $rows[0]['value'];
		if ((bool)$current !== $expected) {
			throw new \RuntimeException('stale');
		}

		if ($enabled !== $expected) {
			// A concurrent settings save can replace the row or change its value after the SELECT.
			$id = (int)$rows[0]['setting_id'];
			try {
				$this->db->query("UPDATE $table SET `value` = '" . (int)$enabled . "' WHERE $where AND `setting_id` = $id AND `value` = '$current'");
				$changed = $this->db->countAffected();
			} catch (\Throwable $e) {
				throw new \RuntimeException('write', 0, $e);
			}

			if ($changed !== 1) {
				throw new \RuntimeException('stale');
			}
		}

		$this->config->set('config_maintenance', $enabled);

		return $enabled;
	}

	/** Clear only OpenCart file cache entries and compiled Twig templates. */
	public function clear(): int {
		// Shared Redis/Memcached/APCu backends may also contain sessions or other stores.
		if (strtolower((string)$this->config->get('cache_engine')) !== 'file') {
			throw new \RuntimeException('unsupported');
		}

		$root = rtrim(DIR_CACHE, '/\\');
		if (!$root || basename($root) !== 'cache' || !$this->local($root) || !is_dir($root)) {
			throw new \RuntimeException('unsupported');
		}

		$files = [];
		foreach ($this->entries($root) as $name) {
			if (preg_match('/^cache\.[a-zA-Z0-9._-]*\.[0-9]+$/D', $name)) {
				$files[] = $root . '/' . $name;
			} elseif ($name === 'template') {
				$templates = $root . '/template';
				foreach ($this->entries($templates) as $bucket) {
					if (!preg_match('/^[a-f0-9]{2}$/D', $bucket)) {
						continue;
					}

					$directory = $templates . '/' . $bucket;
					foreach ($this->entries($directory) as $file) {
						// Twig FilesystemCache uses the first two hash digits as its bucket.
						if (str_starts_with($file, $bucket) && preg_match('/^[a-f0-9]{32}\.php$/D', $file)) {
							$files[] = $directory . '/' . $file;
						}
					}
				}
			}
		}

		foreach ($files as $file) {
			if (!$this->local($file) || !is_file($file)) {
				throw new \RuntimeException('unsupported');
			}
		}

		foreach ($files as $file) {
			if (!$this->local($file) || !@unlink($file)) {
				throw new \RuntimeException('write');
			}
		}

		return count($files);
	}

	/** @return string[] */
	private function entries(string $directory): array {
		if (!$this->local($directory) || !is_dir($directory)) {
			throw new \RuntimeException('unsupported');
		}

		$names = @scandir($directory);
		if ($names === false) {
			throw new \RuntimeException('write');
		}

		return $names;
	}

	private function local(string $path): bool {
		clearstatcache(true);
		$actual = realpath($path);

		return $actual !== false && !is_link($path) && str_replace('\\', '/', $actual) === str_replace('\\', '/', $path);
	}
}
