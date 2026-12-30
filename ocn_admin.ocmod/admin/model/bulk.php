<?php
namespace Opencart\Admin\Model\Extension\OcnAdmin;

/** A ticket owns an immutable set of IDs, never an instruction to rerun a filter at write time. */
class Bulk extends \Opencart\System\Engine\Model {
	private const TABLE = DB_PREFIX . 'ocn_admin_bulk';
	private const LIMIT = 1000;

	private function ensure(bool $ok, string $reason = 'invalid'): void {
		if (!$ok) {
			throw new \RuntimeException($reason);
		}
	}

	private function prepare(): void {
		$this->db->query("CREATE TABLE IF NOT EXISTS `" . self::TABLE . "` (
			ticket CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
			user_id INT UNSIGNED NOT NULL, expires BIGINT NOT NULL, changed BIGINT NOT NULL,
			applied TINYINT UNSIGNED NOT NULL, payload MEDIUMTEXT NOT NULL,
			KEY by_user (user_id, applied, changed), KEY by_expiry (expires)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		$tables = $this->db->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
			AND TABLE_NAME IN ('" . self::TABLE . "', '" . DB_PREFIX . "product') AND ENGINE='InnoDB'")->num_rows;
		$this->ensure($tables === 2, 'storage');
	}

	private function ids(array $values): array {
		$this->ensure(array_is_list($values) && $values, 'empty');
		$this->ensure(count($values) <= self::LIMIT, 'limit');
		$ids = [];
		foreach ($values as $value) {
			$this->ensure((is_string($value) || is_int($value)) && preg_match('/^[1-9][0-9]{0,9}$/D', (string)$value));
			$ids[(int)$value] = true;
		}
		return array_keys($ids);
	}

	/** Use the same model as the product list, including the optional RE predicates. */
	private function matches(array $filters): array {
		$extra = false;
		$data = [];
		foreach ($filters as $key => $value) {
			$this->ensure(is_string($value) && strlen($value) <= 512);
			if ($value === '') continue;
			switch ($key) {
				case 'filter_name':
				case 'filter_model':
					$this->ensure(!empty($value));
					break;
				case 'filter_no_price':
				case 'filter_no_translation':
				case 'filter_no_conflict':
				case 'filter_no_image':
				case 'filter_no_description':
				case 'filter_no_sku':
				case 'filter_no_duplicate_sku':
				case 'filter_no_seo':
					$this->ensure($value === '1');
					$extra = true;
					break;
				case 'filter_store_id':
					$extra = true;
					$this->ensure((bool)preg_match('/^(?:0|[1-9][0-9]{0,8})$/D', $value));
					break;
				case 'filter_category_id':
				case 'filter_manufacturer_id':
					$this->ensure(ctype_digit($value));
					break;
				case 'filter_status':
					$this->ensure(in_array($value, ['0','1'], true));
					break;
				case 'filter_quantity_from':
				case 'filter_quantity_to':
					$this->ensure((bool)preg_match('/^-?[0-9]+$/D', $value));
					break;
				case 'filter_price_from':
				case 'filter_price_to':
					$this->ensure((bool)preg_match('/^-?[0-9]+(?:\.[0-9]+)?$/D', $value));
					break;
				default:
					throw new \RuntimeException('invalid');
			}
			$data[$key] = $value;
		}
		$this->ensure((bool)$data, 'filter');
		foreach (['name','model','category_id','manufacturer_id','status','price_from','price_to','quantity_from','quantity_to'] as $key) {
			$data['filter_' . $key] ??= '';
		}
		$data += ['sort'=>'pd.name', 'order'=>'ASC', 'start'=>0, 'limit'=>self::LIMIT + 1];
		$this->load->model($extra ? 'extension/ocn_admin/products' : 'catalog/product');
		$model = $extra ? $this->model_extension_ocn_admin_products : $this->model_catalog_product;
		$rows = $model->getProducts($data);
		$this->ensure(count($rows) <= self::LIMIT, 'limit');
		return array_map('intval', array_column($rows, 'product_id'));
	}

	/** Lock in ID order. Capture the actual product, all translations and store/category assignments, not just second-resolution timestamps. */
	private function snapshot(array $ids, bool $lock): array {
		$prefix = DB_PREFIX;
		$language = (int)$this->config->get('config_language_id');
		$ending = $lock ? ' FOR UPDATE' : '';
		$items = [];
		sort($ids, SORT_NUMERIC);
		foreach (array_chunk($ids, 50) as $chunk) {
			$list = implode(',', $chunk);
			foreach (['product'=>'product_id','product_description'=>'language_id','product_to_store'=>'store_id','product_to_category'=>'category_id'] as $table => $key) {
				$query = $this->db->query("SELECT * FROM `$prefix$table` WHERE product_id IN ($list) ORDER BY product_id, $key$ending");
				foreach ($query->rows as $row) {
					$id = (int)$row['product_id'];
					if ($table === 'product') {
						$items[$id] = ['id'=>$id, 'name'=>'', 'status'=>(int)$row['status'], 'hash'=>''];
					}
					if (!isset($items[$id])) continue;
					if ($table === 'product_description' && (int)$row['language_id'] === $language) {
						$items[$id]['name'] = html_entity_decode($row['name'], ENT_QUOTES, 'UTF-8');
					}
					$items[$id]['hash'] = hash('sha256', $items[$id]['hash'] . serialize($row));
				}
			}
		}
		return $items;
	}

	private function encode(array $plan): string {
		return $this->db->escape(json_encode($plan, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
	}

	private function owner(): int {
		$user = (int)$this->user->getId();
		$this->ensure($user > 0, 'denied');
		return $user;
	}

	public function preview(string $scope, string $status, array $values, array $filters): array {
		$user = $this->owner();
		$this->ensure(in_array($scope, ['selected', 'filtered'], true) && in_array($status, ['0','1'], true));
		$this->prepare();
		$target = (int)$status;
		$filters = $scope === 'filtered' ? $filters : [];
		$table = self::TABLE;
		$this->db->query("DELETE FROM `$table` WHERE expires < UNIX_TIMESTAMP() LIMIT 100");
		$this->db->query('START TRANSACTION WITH CONSISTENT SNAPSHOT');
		try {
			$ids = $scope === 'filtered' ? $this->matches($filters) : $this->ids($values);
			$this->ensure((bool)$ids, 'empty');
			$all = $this->snapshot($ids, false);
			$this->ensure(count($all) === count($ids), 'expired');
			$this->ensure(!array_diff(array_column($all, 'status'), [0, 1]));
			$items = array_filter($all, static fn(array $row): bool => $row['status'] !== $target);
			$language = (int)$this->config->get('config_language_id');
			$ticket = '';
			if ($items) {
				$ticket = bin2hex(random_bytes(16));
				$payload = $this->encode(compact('target','filters','items','language'));
				$this->db->query("INSERT INTO `$table` SET ticket='$ticket', user_id=$user, expires=UNIX_TIMESTAMP()+900,
					changed=UNIX_TIMESTAMP(), applied=0, payload='$payload'");
			}
			$this->db->query('COMMIT');
		} catch (\Throwable $e) {
			$this->db->query('ROLLBACK');
			throw $e;
		}
		return ['ticket'=>$ticket, 'scope'=>$scope, 'total'=>count($all), 'count'=>count($items), 'status'=>$target,
			'examples'=>array_slice(array_column($items, 'name'), 0, 5)];
	}

	public function history(): array {
		$user = $this->owner();
		$table = self::TABLE;
		$this->prepare();
		$result = [];
		foreach ($this->db->query("SELECT ticket, changed, payload FROM `$table` WHERE user_id=$user
				AND applied=1 AND expires>=UNIX_TIMESTAMP() ORDER BY changed DESC, ticket DESC LIMIT 10")->rows as $row) {
			$plan = json_decode($row['payload'], true, 10, JSON_THROW_ON_ERROR);
			$result[] = ['ticket'=>$row['ticket'], 'date'=>date('d.m.Y H:i:s', (int)$row['changed']),
				'status'=>$plan['target'], 'items'=>array_map(static fn(array $item): array => [
					'id'=>$item['id'], 'name'=>$item['name']
				], array_values($plan['items']))];
		}
		return ['history'=>$result];
	}

	public function change(string $ticket, bool $undo, array $values): array {
		$this->ensure((bool)preg_match('/^[a-f0-9]{32}$/D', $ticket));
		$user = $this->owner();
		$table = self::TABLE;
		$this->prepare();
		$this->db->query('START TRANSACTION');
		try {
			$row = $this->db->query("SELECT payload FROM `$table` WHERE ticket='$ticket' AND user_id=$user
				AND applied=" . (int)$undo . " AND expires>=UNIX_TIMESTAMP() FOR UPDATE")->row;
			$this->ensure((bool)$row, 'expired');
			$plan = json_decode($row['payload'], true, 10, JSON_THROW_ON_ERROR);
			$this->ensure((int)$this->config->get('config_language_id') === $plan['language'], 'expired');
			$ids = $undo ? $this->ids($values) : array_keys($plan['items']);
			$this->ensure(!array_diff($ids, array_keys($plan['items'])), 'expired');
			$current = $this->snapshot($ids, true);
			$eligible = !$undo && $plan['filters'] ? $this->matches($plan['filters']) : $ids;
			$changed = $skipped = [];
			foreach ($ids as $id) {
				if (!in_array($id, $eligible, true) || ($current[$id]['hash'] ?? '') !== $plan['items'][$id]['hash']) {
					$skipped[] = $id;
					continue;
				}
				$changed[] = $id;
			}
			if ($changed) {
				$target = $undo ? 1 - $plan['target'] : $plan['target'];
				$this->db->query("UPDATE `" . DB_PREFIX . "product` SET status=$target, date_modified=NOW()
					WHERE product_id IN (" . implode(',', $changed) . ")");
				$this->ensure($this->db->countAffected() === count($changed), 'expired');
			}
			if ($undo) {
				foreach ($changed as $id) unset($plan['items'][$id]);
			} else {
				$plan['items'] = $this->snapshot($changed, true);
				$plan['filters'] = [];
			}
			if (!$plan['items']) {
				$this->db->query("DELETE FROM `$table` WHERE ticket='$ticket'");
			} else {
				$payload = $this->encode($plan);
				$expires = $undo ? '' : 'expires=UNIX_TIMESTAMP()+604800, changed=UNIX_TIMESTAMP(),';
				$this->db->query("UPDATE `$table` SET applied=1, $expires payload='$payload' WHERE ticket='$ticket'");
			}
			$this->db->query('COMMIT');
		} catch (\Throwable $e) {
			$this->db->query('ROLLBACK');
			throw $e;
		}
		if ($changed) $this->cache->delete('product');
		return compact('changed','skipped');
	}
}
