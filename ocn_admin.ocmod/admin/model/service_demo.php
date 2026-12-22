<?php
namespace Opencart\Admin\Model\Extension\OcnAdmin;

use RuntimeException;

/** The release catalogue, not the contents of a merchant database, defines demo ownership. */
class ServiceDemo extends \Opencart\System\Engine\Model {
	private const ROOTS = ['products'=>'product', 'categories'=>'category', 'manufacturers'=>'manufacturer', 'banners'=>'banner', 'modules'=>'module'];
	private const CHILDREN = [
		'products'=>['product_attribute','product_description','product_discount','product_image','product_option','product_option_value','product_related','product_reward','product_to_category','product_to_store'],
		'categories'=>['category_description','category_path','category_to_store'],
		'manufacturers'=>['manufacturer_to_store'],
		'banners'=>['banner_image'],
		'modules'=>[]
	];
	private const SEO = ['products'=>'product_id','manufacturers'=>'manufacturer_id','categories'=>'path'];
	private const BACKUP = DB_PREFIX . 'ocn_demo_backup';

	private function signature(array $tables): string {
		ksort($tables);
		foreach ($tables as &$rows) {
			foreach ($rows as &$row) {
				ksort($row);
			}
			unset($row);
			sort($rows);
		}
		return hash('sha256', serialize($tables));
	}

	/** Key each child by its owner. No wildcard deletes or table truncation. */
	private function collect(array $manifest, bool $lock): array {
		$p = DB_PREFIX;
		$suffix = $lock ? ' FOR UPDATE' : '';
		$all = [];
		foreach (self::ROOTS as $group => $root) {
			$key = $root . '_id';
			$ids = implode(',', array_map('intval', array_keys($manifest[$group])));
			foreach ([$root, ...self::CHILDREN[$group]] as $table) {
				foreach ($this->db->query("SELECT * FROM {$p}$table WHERE $key IN ($ids)$suffix")->rows as $row) {
					$all[$group][$row[$key]][$table][] = $row;
				}
			}
		}
		foreach (self::SEO as $group => $key) {
			$field = $key === 'path' ? "SUBSTRING_INDEX(value,'_',-1)" : 'value';
			$ids = implode("','", array_keys($manifest[$group]));
			foreach ($this->db->query("SELECT * FROM {$p}seo_url WHERE `key`='$key' AND $field IN ('$ids')$suffix")->rows as $row) {
				$id = (int)substr(strrchr('_' . $row['value'], '_'), 1);
				$all[$group][$id]['seo_url'][] = $row;
			}
		}
		foreach ($all['modules'] ?? [] as $id => $tables) {
			if (!isset($tables['module'])) continue;
			$code = $this->db->escape($tables['module'][0]['code'] . '.' . $id);
			$links = $this->db->query("SELECT * FROM {$p}layout_module WHERE code='$code'$suffix")->rows;
			if ($links) $all['modules'][$id]['layout_module'] = $links;
		}
		return $all;
	}

	private function protect(array $manifest, array $all, array &$remove, bool $lock): void {
		$p = DB_PREFIX;
		$suffix = $lock ? ' FOR UPDATE' : '';
		$fields = ['product_id'=>'products','category_id'=>'categories','manufacturer_id'=>'manufacturers','banner_id'=>'banners','main_category_id'=>'categories','master_id'=>'products'];
		$cols = $this->db->query("SELECT TABLE_NAME AS tbl,COLUMN_NAME AS col FROM information_schema.columns WHERE TABLE_SCHEMA=DATABASE() AND COLUMN_NAME IN ('" . implode("','", array_keys($fields)) . "')")->rows;
		foreach ($cols as $column) {
			if (!str_starts_with($column['tbl'], $p)) continue;
			$table = substr($column['tbl'], strlen($p));
			$field = $column['col'];
			$group = $fields[$field];
			if (!$remove[$group] || $table === self::ROOTS[$group] || in_array($table, self::CHILDREN[$group], true)) continue;
			if (!preg_match('/^[a-zA-Z0-9_]+$/D', $table)) throw new RuntimeException('service_demo_conflict');
			$ids = implode(',', array_keys($remove[$group]));
			// Cross-references inside the demo set are handled to a fixed point below.
			$exclude = match ($table) {
				'product','product_to_category' => ' AND product_id NOT IN (' . implode(',', array_keys($manifest['products'])) . ')',
				default => ''
			};
			foreach ($this->db->query("SELECT $field FROM `{$p}$table` WHERE $field IN ($ids)$exclude$suffix")->rows as $row) {
				unset($remove[$group][$row[$field]]);
			}
		}
		foreach (['category'=>['parent_id','categories'], 'category_path'=>['path_id','categories'], 'product_related'=>['related_id','products'], 'product'=>['master_id','products']] as $table => [$field,$group]) {
			$ids = implode(',', array_keys($manifest[$group]));
			$key = self::ROOTS[$group] . '_id';
			foreach ($this->db->query("SELECT $field FROM {$p}$table WHERE $field IN ($ids) AND $key NOT IN ($ids)$suffix")->rows as $row) {
				unset($remove[$group][$row[$field]]);
			}
		}
		foreach (['ocn_seo_item','ocn_seo_description'] as $table) {
			if (!$this->db->query("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='{$p}$table'")->num_rows) continue;
			foreach (self::SEO as $group => $_) {
				$type = self::ROOTS[$group];
				$ids = implode(',', array_keys($manifest[$group]));
				foreach ($this->db->query("SELECT item_id FROM {$p}$table WHERE type='$type' AND item_id IN ($ids)$suffix")->rows as $row) {
					unset($remove[$group][$row['item_id']]);
				}
			}
		}

		// Follow links in retained module settings, including merchant-created copies.
		$inputs = $this->db->query("SELECT module_id,setting FROM {$p}module$suffix")->rows;
		foreach ($this->db->query("SELECT `key`,value FROM {$p}setting WHERE `key` REGEXP 'product|category|manufacturer|banner' OR value REGEXP 'product_id|category_id|manufacturer_id|banner_id'$suffix")->rows as $setting) {
			$inputs[] = ['setting'=>json_encode([$setting['key']=>json_decode($setting['value'], true) ?? $setting['value']])];
		}
		$edges = [];
		foreach ($inputs as $input) {
			$id = (int)($input['module_id'] ?? 0);
			$this->links(json_decode((string)$input['setting'], true), '', $edges[$id]);
		}
		foreach ($this->db->query("SELECT banner_id,link FROM {$p}banner_image WHERE link<>''$suffix")->rows as $row) {
			$all['banners'][$row['banner_id']]['_links'][] = $row['link'];
		}
		do {
			$before = $remove;
			foreach ($edges as $module => $links) {
				if (isset($remove['modules'][$module])) {
					foreach ($links ?? [] as [$group,$id]) {
						if (!isset($remove[$group][$id])) unset($remove['modules'][$module]);
					}
				}
				if (!isset($remove['modules'][$module])) {
					foreach ($links ?? [] as [$group,$id]) unset($remove[$group][$id]);
				}
			}
			foreach ($all['products'] ?? [] as $id => $tables) {
				if (isset($remove['products'][$id])) continue;
				$root = $tables['product'][0] ?? [];
				unset($remove['manufacturers'][$root['manufacturer_id'] ?? 0], $remove['products'][$root['master_id'] ?? 0]);
				foreach ($tables['product_to_category'] ?? [] as $link) unset($remove['categories'][$link['category_id']]);
				foreach ($tables['product_related'] ?? [] as $link) unset($remove['products'][$link['related_id']]);
			}
			foreach ($all['categories'] ?? [] as $id => $tables) {
				if (isset($remove['categories'][$id])) continue;
				unset($remove['categories'][$tables['category'][0]['parent_id'] ?? 0]);
				foreach ($tables['category_path'] ?? [] as $link) unset($remove['categories'][$link['path_id']]);
			}
			foreach ($all['banners'] ?? [] as $id => $tables) {
				if (isset($remove['banners'][$id])) continue;
				foreach ($tables['_links'] ?? [] as $link) {
					parse_str((string)parse_url(html_entity_decode($link), PHP_URL_QUERY), $args);
					foreach (self::SEO as $group=>$key) {
						foreach (explode('_', (string)($args[$key] ?? '')) as $part) unset($remove[$group][(int)$part]);
					}
				}
			}
		} while ($before !== $remove);
	}

	private function links(mixed $data, string $key, ?array &$edges): void {
		if (is_array($data)) {
			foreach ($data as $field => $value) $this->links($value, is_int($field) ? $key : $field, $edges);
		} elseif (is_scalar($data) && preg_match('/(?:^|_)(product|category|manufacturer|banner)(?:s|_id|_ids)?$/D', $key, $match)) {
			$group = array_search($match[1], self::ROOTS, true);
			foreach (explode(',', (string)$data) as $id) {
				if (ctype_digit(trim($id))) $edges[] = [$group,(int)$id];
			}
		}
	}

	private function plan(array $groups, bool $lock): array {
		$manifest = require __DIR__ . '/demo_manifest.php';
		$all = $this->collect($manifest, $lock);
		$remove = array_fill_keys(array_keys(self::ROOTS), []);
		$display = $tables = $files = $counts = $owners = [];
		foreach (self::ROOTS as $group=>$root) {
			foreach ($manifest[$group] as $id=>$hash) {
				$records = $all[$group][$id] ?? [];
				if (!isset($records[$root])) continue;
				$row = $records[$root][0];
				$section = $group === 'modules' ? ($id === 2 ? 'products' : 'banners') : $group;
				if (!in_array($section, $groups, true)) continue;
				$name = $row['name'] ?? $records[$root . '_description'][0]['name'] ?? $row['model'] ?? '';
				if ($group === 'modules') $name = $row['code'] . ' · ' . $name;
				$reason = $this->signature($records) === $hash ? '' : 'edited';
				if (!$reason) $remove[$group][$id] = true;
				$display[$group][$id] = compact('id','name','reason','section');
			}
		}
		$this->protect($manifest, $all, $remove, $lock);
		$view = [];
		foreach ($display as $group=>$items) {
			foreach ($items as $id=>$row) {
				$section = $row['section'];
				if (isset($remove[$group][$id])) {
					$owners[$group][] = $id;
					$counts[$section] = ($counts[$section] ?? 0) + 1;
					foreach ($all[$group][$id] as $table=>$records) {
						$tables[$table] = array_merge($tables[$table] ?? [], $records);
					}
				} elseif (!$row['reason']) {
					$row['reason'] = 'linked';
				}
				$view[$section]['rows'][] = $row;
			}
		}
		if (in_array('images', $groups, true)) {
			$rows = (new DemoImages($this->registry))->inspect($manifest['images'], $tables);
			$view['images']['rows'] = $rows;
			foreach ($rows as $row) {
				if (!$row['reason']) $files[$row['id']] = $manifest['images'][$row['id']];
			}
			$counts['images'] = count($files);
		}
		$payload = compact('tables','files','counts','owners');
		$digest = hash('sha256', serialize([$groups, $view, $this->signature($tables), $files, $this->latest()['revision'] ?? '']));
		return compact('payload','digest','view');
	}

	public function preview(array $groups): array {
		$groups = $this->groups($groups);
		$plan = $this->plan($groups, false);
		$ticket = bin2hex(random_bytes(24));
		$this->session->data['ocn_demo_preview'] = [$ticket, $plan['digest'], time() + 600, $this->user->getId()];
		return ['demo_groups'=>$plan['view'],'demo_ticket'=>$ticket,'demo_selected'=>$groups];
	}

	private function groups(array $groups): array {
		$allowed = ['products','categories','manufacturers','banners','images'];
		foreach ($groups as $group) {
			if (!in_array($group, $allowed, true)) throw new RuntimeException('service_demo_stale');
		}
		if (!$groups) throw new RuntimeException('service_demo_empty');
		return array_values(array_intersect($allowed, $groups));
	}

	private function head(bool $lock): array {
		$table = self::BACKUP;
		if (!$lock && !$this->db->query("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='$table'")->num_rows) return [];
		$row = $this->db->query("SELECT * FROM $table ORDER BY id DESC LIMIT 1" . ($lock ? ' FOR UPDATE' : ''))->row;
		if (!$row) return [];
		if (!hash_equals($row['digest'], hash('sha256', $row['payload']))) throw new RuntimeException('service_demo_conflict');
		$row['revision'] = hash('sha256', $row['batch'] . $row['digest']);
		$row['payload'] = json_decode($row['payload'], true, 16, JSON_THROW_ON_ERROR);
		return $row;
	}

	public function interruption(): string {
		return (new DemoImages($this->registry))->pending()['revision'] ?? '';
	}

	public function latest(): ?array {
		$row = $this->head(false);
		return $row ? ['created'=>$row['created'], 'counts'=>$row['payload']['counts'], 'revision'=>$row['revision']] : null;
	}

	private function engines(array $tables): void {
		$names = [self::BACKUP];
		$allowed = array_merge(array_values(self::ROOTS), ...array_values(self::CHILDREN));
		foreach (array_keys($tables) as $table) {
			if (!in_array($table, [...$allowed, 'layout_module','seo_url'], true)) throw new RuntimeException('service_demo_conflict');
			$names[] = DB_PREFIX . $table;
		}
		$result = $this->db->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND engine='InnoDB' AND table_name IN ('" . implode("','", $names) . "')");
		if ($result->num_rows !== count($names)) throw new RuntimeException('service_demo_conflict');
	}

	private function fields(array $row): string {
		$fields = [];
		foreach ($row as $name=>$value) {
			if (!preg_match('/^[a-zA-Z0-9_]+$/D', $name)) throw new RuntimeException('service_demo_conflict');
			$fields[] = "`$name`=" . ($value === null ? 'NULL' : "'" . $this->db->escape((string)$value) . "'");
		}
		return implode(',', $fields);
	}

	private function remove(array $payload, string $batch): void {
		$backup = self::BACKUP;
		$json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		$hash = hash('sha256', $json);
		$this->db->query("INSERT INTO $backup SET batch='$batch',created=NOW(),digest='$hash',payload='" . $this->db->escape($json) . "'");
		if ($this->head(true)['batch'] !== $batch) throw new RuntimeException('service_demo_conflict');
		foreach (array_reverse($payload['tables']) as $table=>$records) {
			foreach ($records as $row) {
				$conditions = [];
				foreach ($row as $key=>$value) {
					$conditions[] = $value === null ? "`$key` IS NULL" : "`$key`='" . $this->db->escape((string)$value) . "'";
				}
				$this->db->query("DELETE FROM " . DB_PREFIX . "$table WHERE " . implode(' AND ', $conditions) . ' LIMIT 1');
				if ($this->db->countAffected() !== 1) throw new RuntimeException('service_demo_conflict');
			}
		}
	}

	private function insert(array $payload, string $batch): void {
		$p = DB_PREFIX;
		$manifest = require __DIR__ . '/demo_manifest.php';
		$current = $this->collect($manifest, true);
		foreach ($payload['owners'] as $group=>$ids) {
			foreach ($ids as $id) {
				if (isset($current[$group][$id])) throw new RuntimeException('service_demo_conflict');
			}
		}
		foreach ($payload['tables']['seo_url'] ?? [] as $url) {
			$keyword = $this->db->escape($url['keyword']);
			if ($this->db->query("SELECT 1 FROM {$p}seo_url WHERE store_id=" . (int)$url['store_id'] . " AND language_id=" . (int)$url['language_id'] . " AND keyword='$keyword' FOR UPDATE")->num_rows) throw new RuntimeException('service_demo_conflict');
		}
		foreach ($payload['tables'] as $table=>$rows) {
			foreach ($rows as $row) $this->db->query("INSERT INTO {$p}$table SET " . $this->fields($row));
		}
		$after = $this->collect($manifest, true);
		foreach ($payload['owners'] as $group=>$ids) {
			foreach ($ids as $id) {
				if ($this->signature($after[$group][$id]) !== $manifest[$group][$id]) throw new RuntimeException('service_demo_conflict');
			}
		}
		$this->db->query("DELETE FROM " . self::BACKUP . " WHERE batch='$batch'");
	}

	public function change(array $post): void {
		$restore = $post['op'] === 'demoRestore';
		$table = self::BACKUP;
		$key = 'ocn.demo.' . substr(hash('sha256', DB_DATABASE . '/' . DB_PREFIX),0,40);
		if (!(int)$this->db->query("SELECT GET_LOCK('$key',0) AS got")->row['got']) throw new RuntimeException('busy');
		$started = false;
		$images = new DemoImages($this->registry);
		try {
			$this->db->query("CREATE TABLE IF NOT EXISTS $table (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, batch CHAR(32) NOT NULL UNIQUE, created DATETIME NOT NULL, digest CHAR(64) NOT NULL, payload LONGTEXT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
			$pending = $images->pending();
			if ($post['op'] === 'demoRecover') {
				if (!$pending || ($post['revision'] ?? '') !== $pending['revision']) throw new RuntimeException('service_demo_stale');
				$archived = $this->db->query("SELECT 1 FROM $table WHERE batch='{$pending['batch']}'")->num_rows > 0;
				$images->reconcile($pending, $archived);
				return;
			}
			if ($pending) throw new RuntimeException('service_demo_conflict');
			$this->db->query('START TRANSACTION');
			$started = true;
			$head = $this->head(true);
			if ($restore) {
				if (!$head || ($post['revision'] ?? '') !== $head['revision']) throw new RuntimeException('service_demo_stale');
				$batch = $head['batch'];
				$payload = $head['payload'];
				$this->engines($payload['tables']);
				$this->insert($payload, $batch);
				$images->guarded($payload['files'], $batch, true);
			} else {
				$preview = $this->session->data['ocn_demo_preview'] ?? [];
				unset($this->session->data['ocn_demo_preview']);
				if (!$preview || $preview[0] !== ($post['ticket'] ?? '') || $preview[2] < time() || $preview[3] !== $this->user->getId()) throw new RuntimeException('service_demo_stale');
				$plan = $this->plan($this->groups($post['groups'] ?? []), true);
				if (!hash_equals($preview[1], $plan['digest'])) throw new RuntimeException('service_demo_stale');
				$payload = $plan['payload'];
				if (!$payload['tables'] && !$payload['files']) throw new RuntimeException('service_demo_empty');
				$batch = bin2hex(random_bytes(16));
				$this->engines($payload['tables']);
				$this->remove($payload, $batch);
				if ($payload['files']) {
					foreach ($images->inspect($payload['files'], [], true) as $file) {
						if ($file['reason']) throw new RuntimeException('service_demo_stale');
					}
					$images->guarded($payload['files'], $batch, false);
				}
			}
			$this->db->query('COMMIT');
			$started = false;
			if ($payload['files']) $images->finish();
		} catch (\Throwable $error) {
			if ($started) $this->db->query('ROLLBACK');
			// If the commit result is uncertain, resolve it from the durable backup row.
			if ($started && isset($batch) && ($pending = $images->pending()) && $pending['batch'] === $batch) {
				$images->reconcile($pending, $this->db->query("SELECT 1 FROM $table WHERE batch='$batch'")->num_rows > 0);
			}
			if ($error instanceof RuntimeException) throw $error;
			throw new RuntimeException('service_demo_conflict', 0, $error);
		} finally {
			$this->db->query("SELECT RELEASE_LOCK('$key')");
		}
		foreach (['product','category','manufacturer','banner','seo_url'] as $key) $this->cache->delete($key);
	}
}
