<?php
namespace Opencart\Admin\Model\Extension\OcnAdmin;

final class OrderWork extends \Opencart\System\Engine\Model {
	private const TABLE = DB_PREFIX . 'ocn_admin_order_work';

	private function prepare(): void {
		$this->db->query("CREATE TABLE IF NOT EXISTS " . self::TABLE . " (
			entry_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, order_id INT UNSIGNED NOT NULL,
			user_id INT UNSIGNED NOT NULL, kind VARCHAR(12) NOT NULL, content MEDIUMTEXT NOT NULL,
			created DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY order_history (order_id,kind,entry_id)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
	}

	public function products(int $id): array {
		$p = DB_PREFIX;
		$items = $this->db->query("SELECT order_product_id, product_id, name, model, quantity, price, total, tax
			FROM {$p}order_product WHERE order_id=$id ORDER BY order_product_id")->rows;
		$options = [];
		foreach ($this->db->query("SELECT order_product_id,name,value,type FROM {$p}order_option WHERE order_id=$id ORDER BY order_option_id")->rows as $row) {
			$options[$row['order_product_id']][] = ['name'=>$row['name'], 'value'=>$row['type'] === 'file' ? '' : $row['value']];
		}
		foreach ($items as &$item) {
			$item['options'] = $options[$item['order_product_id']] ?? [];
			unset($item['order_product_id']);
		}
		return $items;
	}

	public function summary(int $id): array {
		$p = DB_PREFIX;
		$language = (int)$this->config->get('config_language_id');
		$row = $this->db->query("SELECT o.order_id,o.store_name,o.order_status_id,o.date_modified,o.total,o.store_id,
			o.language_code,o.currency_code,o.currency_value,s.name AS status,
			(SELECT MAX(h.order_history_id) FROM {$p}order_history h WHERE h.order_id=o.order_id) AS history_id
			FROM `{$p}order` o LEFT JOIN {$p}order_status s ON s.order_status_id=o.order_status_id AND s.language_id=$language
			WHERE o.order_id=$id")->row;
		if (!$row) throw new \DomainException('missing');
		return $row;
	}

	public function statuses(): array {
		$this->load->model('localisation/order_status');
		return array_column($this->model_localisation_order_status->getOrderStatuses(), 'name', 'order_status_id');
	}

	// Format only the display copy. History comparisons must use raw order amounts.
	private function displayItems(array $items, callable $money): array {
		foreach ($items as &$item) {
			$tax = $this->config->get('config_tax') ? (float)($item['tax'] ?? 0) : 0;
			$item['price'] = $money((float)$item['price'] + $tax);
			$item['total'] = $money((float)$item['total'] + $tax * (int)$item['quantity']);
		}
		return $items;
	}

	public function read(int $id): array {
		$order = $this->summary($id);
		$code = $order['currency_code'];
		$rate = (float)$order['currency_value'];
		$money = function (float $amount) use ($code, $rate): string {
			if ($rate <= 0) return '—';
			$value = $this->currency->format($amount, $code, $rate);
			return $value === '' ? (string)round($amount * $rate, 4) : html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		};
		$order['total'] = $money((float)$order['total']);
		$this->prepare();
		$data = ['order'=>$order, 'products'=>$this->displayItems($this->products($id), $money), 'notes'=>[], 'history'=>[], 'metadata'=>[]];
		foreach (['note'=>['notes', 25], 'items'=>['history', 10], 'meta'=>['metadata', 1]] as $kind => [$key, $limit]) {
			$rows = $this->db->query("SELECT entry_id,user_id,content,created FROM " . self::TABLE . "
				WHERE order_id=$id AND kind='$kind' ORDER BY entry_id DESC LIMIT $limit")->rows;
			foreach ($rows as $row) {
				$row['content'] = json_decode($row['content'], true, 10, JSON_THROW_ON_ERROR);
				if ($kind === 'items') {
					foreach (['before','after'] as $side) {
						$row['content'][$side] = $this->displayItems($row['content'][$side], $money);
					}
				}
				$data[$key][] = $row;
			}
		}
		$data['revision'] = (int)($data['metadata'][0]['entry_id'] ?? 0);
		$data['metadata'] = $data['metadata'][0]['content'] ?? ['tags'=>'', 'manager'=>0];
		$data['metadata'] += ['priority'=>'normal'];
		$data['users'] = array_column($this->db->query("SELECT user_id,username FROM " . DB_PREFIX . "user WHERE status=1 ORDER BY username LIMIT 500")->rows, 'username', 'user_id');
		return $data;
	}

	private function append(int $id, string $kind, array $data): void {
		$content = $this->db->escape(json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
		$user = (int)$this->user->getId();
		$this->db->query("INSERT INTO " . self::TABLE . " SET order_id=$id,user_id=$user,kind='$kind',content='$content'");
	}

	public function note(int $id, string $note): void {
		$this->summary($id);
		$this->prepare();
		if (trim($note) === '' || mb_strlen($note) > 2000) throw new \InvalidArgumentException('invalid');
		$this->append($id, 'note', ['note'=>$note]);
	}

	public function assign(int $id, int $manager, string $tags, string $priority, int $revision): void {
		$this->prepare();
		$this->db->query('START TRANSACTION');
		try {
			$this->db->query("SELECT order_id FROM `" . DB_PREFIX . "order` WHERE order_id=$id FOR UPDATE");
			$row = $this->db->query("SELECT entry_id FROM " . self::TABLE . " WHERE order_id=$id AND kind='meta' ORDER BY entry_id DESC LIMIT 1 FOR UPDATE")->row;
			if ($revision !== (int)($row['entry_id'] ?? 0)) throw new \DomainException('conflict');
			$this->metadata($id, $manager, $tags, $priority, false);
			$this->db->query('COMMIT');
		} catch (\Throwable $e) {
			$this->db->query('ROLLBACK');
			throw $e;
		}
	}

	public function inbox(int $store, string $view, ?int $hours = null, int $page = 1): array {
		$this->load->model('setting/setting');
		$p = DB_PREFIX;
		if ($store < 0 || ($store && !$this->db->query("SELECT store_id FROM {$p}store WHERE store_id=$store")->num_rows)) throw new \DomainException('missing');
		$settings = $this->model_setting_setting;
		$config = $settings->getSetting('config', $store);
		$zone = new \DateTimeZone($config['config_timezone'] ?? $this->config->get('config_timezone'));
		$status = (int)($config['config_order_status_id'] ?? $this->config->get('config_order_status_id'));
		if (!$status) throw new \DomainException('missing');
		if ($hours !== null) {
			if (!$this->user->hasPermission('modify', 'extension/ocn_admin/other/admin')) throw new \DomainException('denied');
			if ($hours < 1 || $hours > 720) throw new \InvalidArgumentException('invalid');
			$settings->editSetting('ocn_admin_due', ['ocn_admin_due_hours'=>$hours], $store);
		}
		$hours = max(1, (int)($settings->getSetting('ocn_admin_due', $store)['ocn_admin_due_hours'] ?? 24));
		$threshold = (new \DateTimeImmutable('@' . (time() - 3600 * $hours)))->setTimezone($zone)->format('Y-m-d H:i:s');
		$user = (int)$this->user->getId();
		$manager = "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(w.content,'$.manager')),0)";
		$urgent = "JSON_UNQUOTE(JSON_EXTRACT(w.content,'$.priority'))='urgent'";
		$late = "o.date_added<='$threshold'";
		$where = match ($view) {
			'mine' => "$manager=$user", 'free' => "$manager=0", 'urgent' => $urgent,
			'late' => $late, 'alerts' => "$late AND $manager=$user",
			default => throw new \InvalidArgumentException('invalid')
		};
		$this->prepare();
		$table = self::TABLE;
		$offset = max(0, $page - 1) * 50;
		$rows = $this->db->query("SELECT o.order_id, o.date_added FROM `{$p}order` o LEFT JOIN $table w
			ON w.entry_id=(SELECT MAX(m.entry_id) FROM $table m WHERE m.order_id=o.order_id AND m.kind='meta')
			WHERE o.store_id=$store AND o.order_status_id=$status AND $where ORDER BY o.date_added,o.order_id LIMIT $offset,51")->rows;
		$more = count($rows)>50;
		if ($more) array_pop($rows);
		foreach ($rows as &$row) {
			$date = new \DateTimeImmutable($row['date_added'], $zone);
			$row['due'] = $date->setTimestamp($date->getTimestamp()+3600*$hours)->format('Y-m-d H:i T');
		}
		return compact('rows','hours','more','status');
	}

	public function metadata(int $id, int $manager, string $tags, ?string $priority = null, bool $prepare = true): void {
		$this->summary($id);
		if ($prepare) $this->prepare();
		if ($priority === null) {
			// Older clients only send manager and tags.
			$last = $this->db->query("SELECT content FROM " . self::TABLE . " WHERE order_id=$id AND kind='meta' ORDER BY entry_id DESC LIMIT 1")->row;
			$priority = json_decode($last['content'] ?? '{}', true, 10, JSON_THROW_ON_ERROR)['priority'] ?? 'normal';
		}
		if (!in_array($priority, ['low','normal','high','urgent'], true)) throw new \InvalidArgumentException('invalid');
		if (mb_strlen($tags) > 255 || ($manager && !$this->db->query("SELECT user_id FROM " . DB_PREFIX . "user WHERE status=1 AND user_id=$manager")->num_rows)) {
			throw new \InvalidArgumentException('invalid');
		}
		$this->append($id, 'meta', compact('manager', 'tags', 'priority'));
	}

	public function recordItems(int $id, array $before): void {
		$after = $this->products($id);
		if ($before !== $after) {
			$this->prepare();
			$this->append($id, 'items', compact('before','after'));
		}
	}

	public function applyStatus(array $rows, int $target): array {
		if (!isset($this->statuses()[$target]) || !$target) throw new \DomainException('missing');
		$p = DB_PREFIX;
		$tables = $this->db->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
			AND TABLE_NAME IN ('{$p}order','{$p}order_history') AND ENGINE='InnoDB'")->num_rows;
		if ($tables !== 2) throw new \DomainException('engine');

		$this->load->model('setting/store');
		$changed = $skipped = $failed = $diff = $retry = [];
		foreach ($rows as $id => $row) {
			$store = null;
			$started = false;
			try {
				$store = $this->model_setting_store->createStoreInstance((int)$row['store_id'], $row['language_code'], $row['currency_code']);
				$store->session->data['currency'] = $row['currency_code'];
				$store->request->get['call'] = 'history_add';
				$store->request->post = ['order_id'=>$id, 'order_status_id'=>$target, 'notify'=>0, 'override'=>0, 'comment'=>''];
				$this->db->query('START TRANSACTION');
				$this->db->query("SELECT order_id FROM `{$p}order` WHERE order_id=$id FOR UPDATE");
				$actualRow = $this->summary($id);
				if ($actualRow !== $row) {
					foreach ($row as $field => $value) {
						if ($value !== $actualRow[$field]) $diff[$id][] = [$field, $value, $actualRow[$field]];
					}
					$this->db->query('ROLLBACK');
					$skipped[] = $id;
					continue;
				}
				$started = true;
				$store->load->controller('api/order');
				$result = json_decode($store->response->getOutput(), true, 8, JSON_THROW_ON_ERROR);
				if (empty($result['success'])) throw new \DomainException('invalid');
				$actual = (int)$this->summary($id)['order_status_id'];
				$this->db->query('COMMIT');
				if ($actual === $target) $changed[] = $id;
				else $failed[] = $id;
			} catch (\Throwable $e) {
				$this->db->query('ROLLBACK');
				$failed[] = $id;
				if (!$started) $retry[] = $id;
				$this->log->write('OCN Admin: status change failed for order #' . $id);
			} finally {
				if ($store) {
					if (isset($store->cart)) $store->cart->clear();
					$store->session->destroy();
				}
			}
		}
		return compact('changed','skipped','failed','diff','retry');
	}
}
