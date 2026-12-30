<?php
namespace Opencart\Admin\Model\Extension\OcnAdmin;

final class CatalogWork extends \Opencart\System\Engine\Model {
	private const FIELDS = ['price', 'quantity', 'sku', 'status'];
	private const COPY = [
		'images' => ['product_image'=>'getImages'],
		'links' => ['product_category'=>'getCategories', 'product_filter'=>'getFilters', 'product_related'=>'getRelated'],
		'attributes' => ['product_attribute'=>'getAttributes'],
		'options' => ['product_option'=>'getOptions'],
		'discounts' => ['product_discount'=>'getDiscounts'],
		'extras' => ['product_subscription'=>'getSubscriptions', 'product_download'=>'getDownloads', 'product_reward'=>'getRewards', 'product_layout'=>'getLayouts']
	];

	public static function ids(mixed $values, int $max = 100): array {
		if (!is_array($values) || !array_is_list($values) || !$values || count($values) > $max) {
			throw new \InvalidArgumentException('invalid');
		}
		foreach ($values as $id) {
			if (!is_int($id) || $id < 1 || $id > 2147483647) throw new \InvalidArgumentException('invalid');
		}
		$ids = array_values(array_unique($values));
		sort($ids, SORT_NUMERIC);
		return $ids;
	}

	private function quote(string $value): string {
		return "'" . $this->db->escape($value) . "'";
	}

	public function product(int $id, bool $lock = false): array {
		$p = DB_PREFIX;
		$end = $lock ? ' FOR UPDATE' : '';
		$row = $this->db->query("SELECT price, quantity, status FROM {$p}product WHERE product_id=$id$end")->row;
		if (!$row) throw new \DomainException('missing');
		$codes = $this->db->query("SELECT value FROM {$p}product_code WHERE product_id=$id AND code='SKU' ORDER BY product_code_id$end")->rows;
		if (count($codes) > 1) throw new \DomainException('multiple_sku');
		$row['sku'] = html_entity_decode((string)($codes[0]['value'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		return array_map('strval', $row);
	}

	public function inline(int $id, array $before, array $after): array {
		$p = DB_PREFIX;
		$set = [];
		foreach (self::FIELDS as $key) {
			$old = $before[$key] ?? null;
			$new = $after[$key] ?? null;
			if (!is_string($old) || !is_string($new) || strlen($old) > 256 || !self::valid($key, $new)) {
				throw new \InvalidArgumentException('invalid');
			}
			if ($key !== 'sku' && $old !== $new) $set[] = "$key=" . $this->quote($new);
		}
		$tables = $this->db->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
			AND TABLE_NAME IN ('{$p}product','{$p}product_code') AND ENGINE='InnoDB'")->num_rows;
		if ($tables !== 2) throw new \DomainException('engine');
		$this->db->query('START TRANSACTION');
		try {
			$current = $this->product($id, true);
			foreach (self::FIELDS as $key) {
				if ($current[$key] !== $before[$key]) throw new \DomainException('conflict');
			}
			if ($before['sku'] !== $after['sku']) {
				$this->db->query("DELETE FROM {$p}product_code WHERE product_id=$id AND code='SKU'");
				if (trim($after['sku']) !== '') {
					$this->load->model('catalog/product');
					$this->model_catalog_product->addCode($id, ['code'=>'SKU','value'=>htmlspecialchars(trim($after['sku']), ENT_COMPAT | ENT_SUBSTITUTE, 'UTF-8')]);
				}
			}
			if ($set || $before['sku'] !== $after['sku']) {
				$set[] = 'date_modified=NOW()';
				$this->db->query("UPDATE {$p}product SET " . implode(',', $set) . " WHERE product_id=$id");
			}
			$current = $this->product($id, true);
			$this->db->query('COMMIT');
		} catch (\Throwable $e) {
			$this->db->query('ROLLBACK');
			throw $e;
		}
		$this->cache->delete('product');
		return $current;
	}

	public static function valid(string $key, string $value): bool {
		return match ($key) {
			'price' => (bool)preg_match('/^\d{1,11}(?:\.\d{1,4})?$/D', $value),
			'quantity', 'sort_order' => (bool)preg_match('/^-?\d{1,10}$/D', $value) && (int)$value >= -2147483648 && (int)$value <= 2147483647,
			'sku' => mb_check_encoding($value, 'UTF-8') && mb_strlen($value) <= 64 && mb_strlen(htmlspecialchars($value, ENT_COMPAT | ENT_SUBSTITUTE, 'UTF-8')) <= 255 && !preg_match('/[\x00-\x1f\x7f]/', $value),
			'status' => in_array($value, ['0','1'], true),
			default => false
		};
	}

	public function tree(bool $lock = false): array {
		$p = DB_PREFIX;
		$language = (int)$this->config->get('config_language_id');
		$rows = $this->db->query("SELECT c.category_id AS id,c.parent_id,c.sort_order,c.status,d.name
			FROM {$p}category c LEFT JOIN {$p}category_description d ON d.category_id=c.category_id AND d.language_id=$language
			ORDER BY c.sort_order,d.name,c.category_id" . ($lock ? ' FOR UPDATE' : ''))->rows;
		$revision = hash('sha256', serialize($rows));
		foreach ($rows as &$row) {
			$row = ['id'=>(int)$row['id'], 'parent_id'=>(int)$row['parent_id'], 'sort_order'=>(int)$row['sort_order'],
				'name'=>html_entity_decode((string)$row['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')];
		}
		return compact('revision','rows');
	}

	// Derive paths from parent links, even if the old closure table is incomplete.
	public static function movedPaths(array $rows, int $id, int $parent): \Generator {
		$parents = array_column($rows, 'parent_id', 'id');
		if (!isset($parents[$id])) throw new \DomainException('missing');
		if ($parents[$id] === $parent) throw new \DomainException('conflict');
		$prefix = [];
		for ($node = $parent; $node; $node = $parents[$node]) {
			if (!isset($parents[$node])) throw new \DomainException('missing');
			if ($node === $id || isset($prefix[$node])) throw new \DomainException('cycle');
			$prefix[$node] = $node;
		}
		$children = [];
		foreach ($parents as $child => $ancestor) $children[$ancestor][] = $child;
		$pending = [[$id, array_reverse($prefix)]];
		$seen = [];
		while ($pending) {
			[$node, $path] = array_pop($pending);
			if (isset($seen[$node])) throw new \DomainException('cycle');
			$seen[$node] = true;
			$path[] = $node;
			yield $node => $path;
			foreach ($children[$node] ?? [] as $child) $pending[] = [$child, $path];
		}
	}

	public function impact(int $id, int $parent, string $revision): array {
		$tree = $this->tree();
		if (!hash_equals($tree['revision'], $revision)) throw new \DomainException('conflict');
		$parents = array_column($tree['rows'], 'parent_id', 'id');
		$paths = [];
		foreach (self::movedPaths($tree['rows'], $id, $parent) as $node=>$path) {
			$old = [];
			for ($n=$node; $n; $n=$parents[$n]) {
				if (!isset($parents[$n]) || isset($old[$n])) throw new \DomainException('cycle');
				$old[$n] = $n;
			}
			$paths[$node] = [implode('_', array_reverse($old)), implode('_', $path)];
		}
		$p = DB_PREFIX;
		$ids = implode(',',array_keys($paths));
		$total = (int)$this->db->query("SELECT COUNT(DISTINCT product_id) AS total FROM {$p}product_to_category WHERE category_id IN ($ids)")->row['total'];
		$stores = $this->db->query("SELECT category_id,store_id FROM {$p}category_to_store WHERE category_id IN ($ids) ORDER BY category_id,store_id")->rows;
		$missing = $this->db->query("SELECT c.category_id,l.code FROM {$p}category c JOIN {$p}language l ON l.status=1
			LEFT JOIN {$p}category_description d ON d.language_id=l.language_id AND d.category_id=c.category_id
			WHERE c.category_id IN ($ids) AND COALESCE(TRIM(d.name),'')='' ORDER BY c.category_id,l.code")->rows;
		$conflict = false;
		$urls = [];
		try {
			$urls = $this->moveSeoUrls($tree['rows'], $id, explode('_',$paths[$id][1]), true);
		} catch (\DomainException $e) {
			if ($e->getMessage() !== 'seo_conflict') throw $e;
			$conflict = true;
		}
		return compact('paths','stores','total','missing','conflict','urls');
	}

	public function moveCategory(int $id, int $parent, string $revision): void {
		$p = DB_PREFIX;
		// A flat slug and a hierarchical slug look identical at the root.
		// Keep the distinction across sessions. DDL must precede the transaction.
		if (!$parent) {
			$this->db->query("CREATE TABLE IF NOT EXISTS {$p}ocn_admin_flat_url (
				category_id INT UNSIGNED NOT NULL, store_id INT UNSIGNED NOT NULL, language_id INT UNSIGNED NOT NULL,
				seo_url_id INT UNSIGNED NOT NULL, fingerprint CHAR(64) NOT NULL,
				PRIMARY KEY(category_id,store_id,language_id)
			) ENGINE=InnoDB");
		}
		if ($this->db->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
			AND TABLE_NAME IN ('{$p}category','{$p}category_path','{$p}seo_url') AND ENGINE='InnoDB'")->num_rows !== 3) {
			throw new \DomainException('engine');
		}
		$this->db->query('START TRANSACTION');
		try {
			// Serialize competing moves before checking both the source and destination.
			$tree = $this->tree(true);
			if (!hash_equals($tree['revision'], $revision)) throw new \DomainException('conflict');
			$ids = $values = [];
			foreach (self::movedPaths($tree['rows'], $id, $parent) as $node => $path) {
				if ($node === $id) $this->moveSeoUrls($tree['rows'], $id, $path);
				$ids[] = $node;
				foreach ($path as $level => $ancestor) $values[] = "($node,$ancestor,$level)";
				if (count($values) >= 500) {
					$this->replacePaths($ids, $values);
					$ids = $values = [];
				}
			}
			if ($ids) $this->replacePaths($ids, $values);
			$this->db->query("UPDATE {$p}category SET parent_id=$parent WHERE category_id=$id");
			$this->db->query('COMMIT');
		} catch (\Throwable $e) {
			$this->db->query('ROLLBACK');
			throw $e;
		}
		$this->cache->delete('category');
		$this->cache->delete('product');
	}

	private function moveSeoUrls(array $rows, int $id, array $path, bool $preview = false): array {
		$changes = [];
		$lock = $preview ? '' : ' FOR UPDATE';
		$parents = array_column($rows, 'parent_id', 'id');
		$old = [];
		for ($node = $id; $node; $node = $parents[$node]) {
			if (!isset($parents[$node]) || isset($old[$node])) throw new \DomainException('cycle');
			$old[$node] = $node;
		}
		$from = implode('_', array_reverse($old));
		$to = implode('_', $path);
		$destination = implode('_', array_slice($path, 0, -1));
		$table = DB_PREFIX . 'seo_url';
		$markers = DB_PREFIX . 'ocn_admin_flat_url';
		$flat = [];
		if ($destination === '' || $from === (string)$id) {
			$engine = $this->db->query("SELECT ENGINE FROM information_schema.TABLES
				WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$markers'")->row['ENGINE'] ?? null;
			if ($engine !== null && $engine !== 'InnoDB') throw new \DomainException('engine');
		}
		if (isset($engine)) {
			foreach ($this->db->query("SELECT * FROM $markers WHERE category_id=$id$lock")->rows as $marker) {
				$flat[$marker['seo_url_id']] = $marker['fingerprint'];
			}
			if (!$preview) $this->db->query("DELETE FROM $markers WHERE category_id=$id");
		}
		// Match a complete path segment, not sibling IDs such as 2 and 20.
		$urls = $this->db->query("SELECT seo_url_id,store_id,language_id,`value`,keyword FROM {$table}
			WHERE `key`='path' AND (`value` IN ('$from','$destination') OR `value` LIKE '$from!_%' ESCAPE '!')
			ORDER BY LENGTH(`value`),seo_url_id$lock")->rows;
		$known = [];
		foreach ($urls as $url) {
			$store = (int)$url['store_id'];
			$lang = (int)$url['language_id'];
			$value = $url['value'];
			if (isset($known[$store][$lang][$value])) throw new \DomainException('seo_conflict');
			$known[$store][$lang][$value] = $url['keyword'];
		}
		foreach ($urls as $url) {
			$store = (int)$url['store_id'];
			$lang = (int)$url['language_id'];
			$value = $url['value'];
			if ($value === $destination) continue;
			$seoId = (int)$url['seo_url_id'];
			$newValue = $to . substr($value, strlen($from));
			$keyword = $url['keyword'];
			// Only rebase hierarchical keywords. A flat child remains flat.
			if ($value === $from) {
				$fingerprint = hash('sha256', serialize([$store,$lang,$keyword]));
				$wasFlat = ($flat[$seoId] ?? null) === $fingerprint;
				if (str_contains($keyword, '/') || ($from === (string)$id && !$wasFlat)) {
					$prefix = $destination === '' ? '' : ($known[$store][$lang][$destination] ?? null);
					if ($prefix === null) throw new \DomainException('seo_conflict');
					$parts = explode('/', $keyword);
					$keyword = ($prefix === '' ? '' : $prefix . '/') . end($parts);
				} elseif (!$preview && $destination === '') {
					$this->db->query("INSERT INTO $markers (category_id,store_id,language_id,seo_url_id,fingerprint)
						VALUES ($id,$store,$lang,$seoId,'$fingerprint')");
				}
			} elseif (str_contains($keyword, '/')) {
				$root = $known[$store][$lang][$from] ?? '';
				if ($root === '' || !str_starts_with($keyword, $root . '/')) throw new \DomainException('seo_conflict');
				$keyword = $known[$store][$lang][$to] . substr($keyword, strlen($root));
			}
			if (strlen($newValue) > 255 || mb_strlen($keyword) > 768) throw new \DomainException('seo_conflict');
			$newKey = $this->quote($keyword);
			$newPath = $this->quote($newValue);
			$oldPath = $this->quote($value);
			// Use the database collation and lock matching rows/gaps before writing.
			if ($this->db->query("SELECT seo_url_id FROM {$table} WHERE store_id=$store AND seo_url_id<>$seoId
				AND ((language_id=$lang AND `key`='path' AND `value`=$newPath)
					OR (keyword=$newKey AND NOT (`key`='path' AND `value` IN ($oldPath,$newPath) AND language_id<>$lang)))
				LIMIT 1$lock")->num_rows) throw new \DomainException('seo_conflict');
			$changes[] = [$store,$lang,$url['keyword'],$keyword];
			if (!$preview) $this->db->query("UPDATE {$table} SET `value`=$newPath,keyword=$newKey WHERE seo_url_id=$seoId");
			$known[$store][$lang][$newValue] = $keyword;
		}
		return $changes;
	}

	private function replacePaths(array $ids, array $values): void {
		$table = DB_PREFIX . 'category_path';
		$this->db->query("DELETE FROM {$table} WHERE category_id IN (" . implode(',', $ids) . ")");
		$this->db->query("INSERT INTO {$table} (category_id,path_id,`level`) VALUES " . implode(',', $values));
	}

	public function category(int $id, ?string $before = null, ?string $after = null): array {
		$p = DB_PREFIX;
		if ($before !== null && $after !== null && $before !== $after) {
			if (!self::valid('sort_order', $before) || !self::valid('sort_order', $after)) throw new \InvalidArgumentException('invalid');
			$this->db->query("UPDATE {$p}category SET sort_order=" . (int)$after . " WHERE category_id=$id AND sort_order=" . (int)$before);
			if (!$this->db->countAffected()) throw new \DomainException('conflict');
			$this->cache->delete('category');
		}
		$row = $this->db->query("SELECT sort_order FROM {$p}category WHERE category_id=$id")->row;
		if (!$row) throw new \DomainException('missing');
		return array_map('strval', $row);
	}

	public function duplicate(int $id, array $groups): int {
		if (!array_is_list($groups) || array_diff($groups, array_keys(self::COPY))) throw new \InvalidArgumentException('invalid');
		$this->load->model('catalog/product');
		$model = $this->model_catalog_product;
		$data = $model->getProduct($id);
		if (!$data) throw new \DomainException('missing');
		if ((int)$data['master_id'] !== 0) throw new \DomainException('variant');
		unset($data['product_code']);
		$data['status'] = '0';
		$data['quantity'] = 0;
		$data['rating'] = '0';
		$data['image'] = in_array('images', $groups, true) ? $data['image'] : '';
		$data['product_description'] = $model->getDescriptions($id);
		$data['product_store'] = $model->getStores($id);
		foreach ($groups as $group) {
			foreach (self::COPY[$group] as $field => $getter) $data[$field] = $model->$getter($id);
		}
		foreach ($data['product_option'] ?? [] as $i => $option) {
			$data['product_option'][$i]['product_option_id'] = 0;
			foreach ($option['product_option_value'] ?? [] as $j => $value) {
				$data['product_option'][$i]['product_option_value'][$j]['product_option_value_id'] = 0;
			}
		}
		return $model->addProduct($data);
	}

	public function revision(string $kind, int $id, bool $lock = false): string {
		$tables = match ($kind) {
			'product' => ['product', 'product_description', 'product_attribute', 'product_code', 'product_discount', 'product_to_download',
				'product_filter', 'product_image', 'product_option', 'product_option_value', 'product_related', 'product_reward',
				'product_subscription', 'product_to_category', 'product_to_layout', 'product_to_store'],
			'category' => ['category', 'category_description', 'category_filter', 'category_path', 'category_to_layout', 'category_to_store']
		};
		$p = DB_PREFIX;
		$state = [];
		$seo = "`key`='product_id' AND `value`='$id'";
		foreach ($tables as $table) {
			$suffix = $lock ? ' FOR UPDATE' : '';
			$rows = $this->db->query("SELECT * FROM $p$table WHERE {$kind}_id=$id$suffix")->rows;
			if ($table === $kind && !$rows) throw new \DomainException('missing');
			if ($table === 'category_path') {
				$levels = array_column($rows, 'path_id', 'level');
				ksort($levels, SORT_NUMERIC);
				if (!$levels || (int)end($levels) !== $id) throw new \DomainException('missing');
				$path = implode('_', array_map('intval', $levels));
				// OpenCart rewrites the whole subtree when saving a category.
				$seo = "`key`='path' AND (`value`='$path' OR `value` LIKE '$path!_%' ESCAPE '!')";
			}
			$values = array_map('serialize', $rows);
			sort($values, SORT_STRING);
			$state[$table] = $values;
		}
		$suffix = $lock ? ' FOR UPDATE' : '';
		$state['seo'] = $this->db->query("SELECT * FROM {$p}seo_url WHERE $seo ORDER BY seo_url_id$suffix")->rows;
		return hash('sha256', serialize($state));
	}

	public function bulkSpec(array $spec): array {
		$op = $spec['mode'] ?? '';
		$value = $spec['value'] ?? null;
		if (!is_string($value)) throw new \InvalidArgumentException('invalid');
		if (in_array($op, ['percent','amount'], true)) {
			if (!preg_match('/^-?\d{1,8}(?:\.\d{1,4})?$/D', $value)) throw new \InvalidArgumentException('invalid');
			return compact('op','value');
		}
		if (!in_array($op, ['category','manufacturer','attribute'], true) || !preg_match('/^(?:0|[1-9]\d{0,8})$/D', $value)) {
			throw new \InvalidArgumentException('invalid');
		}
		$id = (int)$value;
		$p = DB_PREFIX;
		if (!($op === 'manufacturer' && !$id) && !$this->db->query("SELECT 1 FROM $p$op WHERE {$op}_id=$id")->num_rows) {
			throw new \DomainException('missing');
		}
		$content = $spec['text'] ?? '';
		$language = (int)$this->config->get('config_language_id');
		if (!is_string($content) || mb_strlen($content) > 1000 || ($op === 'attribute' && trim($content) === '')) {
			throw new \InvalidArgumentException('invalid');
		}
		$content = htmlspecialchars(trim($content), ENT_COMPAT | ENT_SUBSTITUTE, 'UTF-8');
		return compact('op','id','content','language');
	}

	private function bulkRow(int $id, array $plan, bool $lock = false): array {
		$p = DB_PREFIX;
		$op = $plan['op'];
		$end = $lock ? ' FOR UPDATE' : '';
		$row = $this->db->query("SELECT price,manufacturer_id,date_modified FROM {$p}product WHERE product_id=$id$end")->row;
		if (!$row) return [];
		$before = $after = '';
		if ($op === 'percent' || $op === 'amount') {
			$delta = "CAST(" . $this->quote($plan['value']) . " AS DECIMAL(12,4))";
			$before = (string)$row['price'];
			$price = "CAST(" . $this->quote($before) . " AS DECIMAL(15,4))";
			$expr = $op === 'percent' ? "$price * (1 + $delta / 100)" : "$price + $delta";
			$after = (string)$this->db->query("SELECT ROUND($expr,4) AS price")->row['price'];
			if (!self::valid('price',$after)) throw new \DomainException('price_range');
		} elseif ($op === 'manufacturer') {
			$before = $row['manufacturer_id'];
			$after = (string)$plan['id'];
		} elseif ($op === 'category') {
			$before = (string)$this->db->query("SELECT category_id FROM {$p}product_to_category WHERE product_id=$id AND category_id=" . $plan['id'] . $end)->num_rows;
			$after = '1';
		} else {
			$before = $this->db->query("SELECT text FROM {$p}product_attribute WHERE product_id=$id AND attribute_id=" . $plan['id']
				. " AND language_id=" . $plan['language'] . $end)->row['text'] ?? null;
			$after = $plan['content'];
		}
		$revision = hash('sha256', serialize([$row, $before]));
		return compact('id','before','after','revision');
	}

	public function bulkPreview(array $ids, array $spec): array {
		$rows = [];
		foreach ($ids as $id) {
			$row = $this->bulkRow($id, $spec);
			if (!$row) throw new \DomainException('missing');
			if ($row['before'] !== $row['after']) $rows[$id] = $row;
		}
		return $rows;
	}

	private function journal(): string {
		$table = DB_PREFIX . 'ocn_admin_bulk_log';
		$this->db->query("CREATE TABLE IF NOT EXISTS $table (
			batch_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL,
			operation VARCHAR(24) NOT NULL, total INT NOT NULL, created DATETIME NOT NULL,
			prices MEDIUMTEXT NULL, restored DATETIME NULL
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		return $table;
	}

	public function recent(): array {
		$table = $this->journal();
		return $this->db->query("SELECT batch_id,user_id,operation,total,created,
			(prices IS NOT NULL AND restored IS NULL) AS can_restore FROM $table ORDER BY batch_id DESC LIMIT 25")->rows;
	}

	public function undoPrices(int $batch): array {
		$table = $this->journal();
		$product = DB_PREFIX . 'product';
		$changed = $skipped = $diff = [];
		if ($this->db->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
			AND TABLE_NAME IN ('$table','$product') AND ENGINE='InnoDB'")->num_rows !== 2) throw new \DomainException('engine');
		$this->db->query('START TRANSACTION');
		try {
			$record = $this->db->query("SELECT prices FROM $table WHERE batch_id=$batch AND restored IS NULL FOR UPDATE")->row;
			if (empty($record['prices'])) throw new \DomainException('expired');
			foreach (json_decode($record['prices'], true, 6, JSON_THROW_ON_ERROR) as $id=>[$before,$after,$modified]) {
				$id = (int)$id;
				$row = $this->db->query("SELECT price,date_modified FROM $product WHERE product_id=$id FOR UPDATE")->row;
				if (!$row || $row['price'] !== $after || $row['date_modified'] !== $modified) {
					$skipped[] = $id;
					$diff[$id][] = ['price',$after,$row['price'] ?? null];
					continue;
				}
				if (!self::valid('price',$before)) throw new \DomainException('invalid');
				$this->db->query("UPDATE $product SET price=" . $this->quote($before) . ",date_modified=NOW() WHERE product_id=$id");
				$changed[] = $id;
			}
			$this->db->query("UPDATE $table SET restored=UTC_TIMESTAMP() WHERE batch_id=$batch");
			$this->logChanges($table, 'restore', $changed);
			$this->db->query('COMMIT');
		} catch (\Throwable $e) {
			$this->db->query('ROLLBACK');
			throw $e;
		}
		if ($changed) $this->cache->delete('product');
		return compact('changed','skipped','diff');
	}

	private function logChanges(string $table, string $op, array $changed, array $prices = []): void {
		$count = count($changed);
		if (!$count) return;
		$author = (int)$this->user->getId();
		$json = $prices ? $this->quote(json_encode($prices, JSON_THROW_ON_ERROR)) : 'NULL';
		$this->db->query("INSERT INTO $table (user_id,operation,total,created,prices)
			VALUES ($author," . $this->quote($op) . ",$count,UTC_TIMESTAMP(),$json)");
	}

	public function bulkApply(array $rows, array $spec): array {
		$journal = $this->journal();
		$changed = $skipped = $diff = $prices = [];
		$op = $spec['op'];
		$p = DB_PREFIX;
		$tables = ["{$p}product"];
		if (isset($spec['id'])) {
			$tables[] = $p . $op;
			if ($op === 'category') $tables[] = "{$p}product_to_category";
			if ($op === 'attribute') $tables[] = "{$p}product_attribute";
		}
		$list = implode(',', array_map(fn(string $table): string => $this->quote($table), $tables));
		$count = $this->db->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ($list) AND ENGINE='InnoDB'")->num_rows;
		if ($count !== count($tables)) throw new \DomainException('engine');
		$this->load->model('catalog/product');
		$this->db->query('START TRANSACTION');
		try {
			if (isset($spec['id']) && $spec['id'] && !$this->db->query("SELECT 1 FROM $p$op WHERE {$op}_id=" . $spec['id'] . " FOR UPDATE")->num_rows) {
				throw new \DomainException('missing');
			}
			foreach ($rows as $id => $row) {
				$current = $this->bulkRow($id, $spec, true);
				if ($current !== $row) {
					$diff[$id][] = [$op,$row['before'],$current['before'] ?? null];
					$skipped[] = $id;
					continue;
				}
				$set = 'date_modified=NOW()';
				if ($op === 'percent' || $op === 'amount') $set .= ',price=' . $this->quote($row['after']);
				if ($op === 'manufacturer') $set .= ',manufacturer_id=' . $spec['id'];
				if ($op === 'category') $this->model_catalog_product->addCategory($id, $spec['id']);
				if ($op === 'attribute') {
					$this->db->query("DELETE FROM {$p}product_attribute WHERE product_id=$id AND attribute_id=" . $spec['id'] . " AND language_id=" . $spec['language']);
					$this->model_catalog_product->addAttribute($id, $spec['id'], $spec['language'], ['text'=>$spec['content']]);
				}
				$this->db->query("UPDATE {$p}product SET $set WHERE product_id=$id");
				if (in_array($op,['percent','amount'],true)) {
					$saved = $this->db->query("SELECT price,date_modified FROM {$p}product WHERE product_id=$id")->row;
					$prices[$id] = [$row['before'],$saved['price'],$saved['date_modified']];
				}
				$changed[] = $id;
			}
			$this->logChanges($journal,$op,$changed,$prices);
			$this->db->query('COMMIT');
		} catch (\Throwable $e) {
			$this->db->query('ROLLBACK');
			throw $e;
		}
		if ($changed) $this->cache->delete('product');
		return compact('changed','skipped','diff') + ['author'=>(int)$this->user->getId(),'time'=>gmdate('c')];
	}

	public function choices(): array {
		$p = DB_PREFIX;
		$lang = (int)$this->config->get('config_language_id');
		return [
			'category' => $this->db->query("SELECT category_id AS id,name FROM {$p}category_description WHERE language_id=$lang ORDER BY name LIMIT 250")->rows,
			'attribute' => $this->db->query("SELECT attribute_id AS id,name FROM {$p}attribute_description WHERE language_id=$lang ORDER BY name LIMIT 250")->rows,
			'manufacturer' => $this->db->query("SELECT manufacturer_id AS id,name FROM {$p}manufacturer ORDER BY name LIMIT 250")->rows
		];
	}
}
