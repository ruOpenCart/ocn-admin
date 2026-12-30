<?php
namespace Opencart\Admin\Model\Extension\OcnAdmin;

final class Views extends \Opencart\System\Engine\Model {
	private const TABLE = DB_PREFIX . 'ocn_admin_views';
	private const COLUMNS = [
		'product' => ['image', 'name', 'model', 'extra', 'price', 'quantity'],
		'order' => ['order_id', 'store', 'customer', 'extra', 'status', 'total', 'added', 'modified']
	];
	private const SORT = [
		'product' => ['pd.name', 'p.model', 'p.price', 'p.quantity', 'p.status', 'p.sort_order'],
		'order' => ['o.order_id', 'o.store_name', 'customer', 'order_status', 'o.total', 'o.date_added', 'o.date_modified']
	];
	private const FIELDS = [
		'product' => ['name', 'model', 'category_id', 'manufacturer_id', 'price_from', 'price_to', 'quantity_from', 'quantity_to', 'status', 'no_image', 'no_description', 'no_seo', 'no_sku', 'no_duplicate_sku', 'no_price', 'no_translation', 'no_conflict'],
		'order' => ['order_id', 'customer_id', 'customer', 'order_status_id', 'order_status', 'total', 'date_from', 'date_to', 'date_modified_from', 'date_modified_to', 'telephone', 'email', 'payment_method', 'shipping_method', 'source', 'period']
	];

	private function check(bool $ok): void {
		if (!$ok) throw new \InvalidArgumentException('invalid');
	}

	/** Never accept a user ID, a route or an arbitrary URL in a view. */
	private function scope(string $type, string $store, string $mode = "private"): string {
		$uid = (int)$this->user->getId();
		if (!$uid || !$this->user->isLogged() || !isset(self::COLUMNS[$type])
			|| !$this->config->get('other_admin_status') || !$this->config->get('other_admin_lists')
			|| !$this->user->hasPermission('access', 'extension/ocn_admin/other/admin')
			|| !$this->user->hasPermission('access', $type === 'product' ? 'catalog/product' : 'sale/order')) {
			throw new \DomainException('permission');
		}
		$this->check($store === '' || preg_match('/^(0|[1-9][0-9]{0,8})$/D', $store));
		$id = $store === '' ? -1 : (int)$store;
		if ($id > 0 && !$this->db->query("SELECT store_id FROM `" . DB_PREFIX . "store` WHERE store_id=$id")->num_rows) {
			throw new \DomainException('permission');
		}
		$personal = "user_id=$uid AND kind='$type'";
		$group = method_exists($this->user, 'getGroupId') ? (int)$this->user->getGroupId() : 0;
		$role = "user_id=$group AND kind='r$type'";
		if ($mode === 'role' && (!$group || !$this->user->hasPermission('modify', 'extension/ocn_admin/other/admin'))) throw new \DomainException('permission');
		$where = match ($mode) {
			'read' => "($personal OR $role)",
			'role' => $role,
			default => $personal
		};
		return "store_id=$id AND $where";
	}

	private function ready(): bool {
		$table = self::TABLE;
		return (bool)$this->db->query("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='$table'")->num_rows;
	}

	private function columns(string $type, array $columns): array {
		$valid = self::COLUMNS[$type];
		$this->check(count($columns) === count($valid));
		$output = [];
		foreach ($columns as $key => $visible) {
			$this->check(in_array($key, $valid, true) && in_array($visible, ['0','1'], true));
			$output[$key] = $visible;
		}
		$this->check($output[$type === 'product' ? 'name' : 'order_id'] === '1');
		return $output;
	}

	private function widths(string $type, array $widths): array {
		$result = [];
		foreach ($widths as $key => $value) {
			$this->check(in_array($key, self::COLUMNS[$type], true) && is_string($value)
				&& ($value === '' || preg_match('/^[0-9]{2,3}$/D', $value) && (int)$value >= 48 && (int)$value <= 800));
			if ($value !== '') $result[$key] = (int)$value;
		}
		return $result;
	}

	private function filters(string $type, array $filters): array {
		$clean = [];
		foreach ($filters as $key => $value) {
			$this->check(is_string($value) && mb_strlen($value) <= 160 && !preg_match('/[\x00-\x1f\x7f]/', $value));
			if ($value === '') continue;
			$ok = match ($key) {
				'sort' => in_array($value, self::SORT[$type], true),
				'order' => in_array($value, ['ASC','DESC'], true),
				default => str_starts_with($key, 'filter_') && in_array(substr($key, 7), self::FIELDS[$type], true)
			};
			$this->check($ok);
			$this->check((bool)match ($key) {
				'filter_period' => in_array($value, ['today','yesterday','7d','30d','month'], true),
				'filter_source' => in_array($value, ['quick','regular'], true),
				'filter_order_status' => preg_match('/^\d+(,\d+)*$/D', $value),
				'filter_order_id', 'filter_order_status_id', 'filter_customer_id', 'filter_category_id', 'filter_manufacturer_id' => preg_match('/^\d{1,10}$/D', $value),
				'filter_no_price','filter_no_translation','filter_no_conflict','filter_no_sku','filter_no_duplicate_sku','filter_no_seo','filter_no_image','filter_no_description','filter_status' => in_array($value,['0','1'], true),
				'filter_date_from','filter_date_to','filter_date_modified_from','filter_date_modified_to' => preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts)
					&& checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1]),
				'filter_quantity_from','filter_quantity_to' => preg_match('/^-?\d+$/D',$value),
				'filter_price_from','filter_price_to','filter_total' => preg_match('/^-?\d+(?:[.,]\d+)?$/D',$value),
				default => true
			});
			$clean[$key] = $value;
		}
		return $clean;
	}

	public function page(string $type, string $store, int $active = 0): array {
		$scope = $this->scope($type, $store, 'read');
		$columns = array_fill_keys(self::COLUMNS[$type], '1');
		$items = $widths = [];
		$current = 0;
		if ($this->ready()) {
			$items = $this->db->query('SELECT view_id, name, kind FROM ' . self::TABLE . " WHERE $scope ORDER BY name,view_id")->rows;
			if ($active > 0 && in_array($active, array_map('intval', array_column($items, 'view_id')), true)) {
				$view = $this->read($type, $store, $active);
				$columns = $view['columns'];
				$widths = $view['widths'];
				$current = $active;
			}
		}
		return compact('columns', 'widths', 'items', 'current');
	}

	public function read(string $type, string $store, int $id): array {
		$scope = $this->scope($type, $store, 'read');
		if (!$id || !$this->ready()) throw new \DomainException('missing');
		$row = $this->db->query('SELECT payload FROM ' . self::TABLE . " WHERE $scope AND view_id=$id")->row;
		if (!$row) throw new \DomainException('missing');
		$view = json_decode($row['payload'], true, 6, JSON_THROW_ON_ERROR);
		return [
			'filters' => $this->filters($type, $view['filters']),
			'columns' => $this->columns($type, $view['columns']),
			'widths' => $this->widths($type, array_map('strval', $view['widths'] ?? []))
		];
	}

	public function save(string $type, string $store, string $name, array $filters, array $columns, array $widths = [], bool $role = false): int {
		$scope = $this->scope($type, $store, $role ? 'role' : 'private');
		if ($role) $filters = [];
		$this->check($name !== '' && mb_strlen($name) <= 60 && !preg_match('/[\x00-\x1f\x7f]/', $name));
		$view = ['filters' => $this->filters($type, $filters), 'columns' => $this->columns($type, $columns), 'widths' => $this->widths($type, $widths)];
		$data = $this->db->escape(json_encode($view, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
		$table = self::TABLE;
		if (!$this->ready()) {
			$this->db->query("CREATE TABLE IF NOT EXISTS $table (
				view_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL,
				store_id INT NOT NULL, kind VARCHAR(8) NOT NULL, name VARCHAR(60) NOT NULL,
				payload TEXT NOT NULL, UNIQUE KEY personal_name (user_id,store_id,kind,name)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		}
		if ((int)$this->db->query("SELECT COUNT(*) AS total FROM $table WHERE $scope")->row['total'] >= 50) {
			throw new \DomainException('limit');
		}
		$uid = (int)$this->user->getId();
		if ($role) {
			$uid = (int)$this->user->getGroupId();
			$type = 'r' . $type;
		}
		$shop = $store === '' ? -1 : (int)$store;
		$title = $this->db->escape($name);
		$this->db->query("INSERT INTO $table (user_id,store_id,kind,name,payload) VALUES ($uid,$shop,'$type','$title','$data')
			ON DUPLICATE KEY UPDATE view_id=view_id");
		if (!$this->db->countAffected()) throw new \DomainException('duplicate');
		return (int)$this->db->getLastId();
	}

	public function remove(string $type, string $store, int $id): void {
		$scope = $this->scope($type, $store, $this->user->hasPermission('modify', 'extension/ocn_admin/other/admin') ? 'read' : 'private');
		if (!$id || !$this->ready()) throw new \DomainException('missing');
		$this->db->query('DELETE FROM ' . self::TABLE . " WHERE $scope AND view_id=$id");
		if (!$this->db->countAffected()) throw new \DomainException('missing');
	}
}
