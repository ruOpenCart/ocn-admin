<?php
namespace Opencart\Admin\Model\Extension\OcnAdmin\Other;

/** OpenCart 4.1 order list projection with a shared predicate for rows and totals. */
class Orders extends \Opencart\System\Engine\Model {
	private const SORT = ['o.order_id', 'o.store_name', 'customer', 'order_status', 'o.date_added', 'o.date_modified', 'o.total'];

	public function getOrders(array $data): array {
		$language = (int)$this->config->get('config_language_id');
		$sort = in_array($data['sort'] ?? '', self::SORT, true) ? $data['sort'] : 'o.order_id';
		$order = ($data['order'] ?? '') === 'DESC' ? 'DESC' : 'ASC';
		$start = max(0, (int)$data['start']);
		$limit = (int)$data['limit'] > 0 ? (int)$data['limit'] : 20;
		$p = DB_PREFIX;
		$sql = "SELECT o.order_id, CONCAT(o.firstname, ' ', o.lastname) AS customer, os.name AS order_status,
			o.store_name, o.custom_field, o.payment_method, o.payment_custom_field, o.shipping_method,
			o.shipping_custom_field, o.total, o.currency_code, o.currency_value, o.date_added, o.date_modified
			FROM `{$p}order` o LEFT JOIN `{$p}order_status` os ON os.order_status_id = o.order_status_id AND os.language_id = $language
			WHERE " . $this->where($data) . " ORDER BY $sort $order";
		if ($sort !== 'o.order_id') {
			$sql .= ", o.order_id $order";
		}
		$rows = $this->db->query($sql . " LIMIT $start, $limit")->rows;
		foreach ($rows as &$row) {
			foreach (['custom_field', 'payment_custom_field', 'payment_method', 'shipping_custom_field', 'shipping_method'] as $field) {
				$row[$field] = $row[$field] ? json_decode($row[$field], true) : [];
			}
		}
		unset($row);
		return $rows;
	}

	public function getTotalOrders(array $data): int {
		$sql = 'SELECT COUNT(*) AS total FROM `' . DB_PREFIX . 'order` o WHERE ' . $this->where($data);
		return (int)$this->db->query($sql)->row['total'];
	}

	private function quickOrdersAvailable(): bool {
		$table = $this->db->escape(DB_PREFIX . 'ocn_quick_order');
		$sql = "SELECT COUNT(*) AS found FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
			AND TABLE_NAME = '$table' AND COLUMN_NAME IN ('store_id', 'order_id')";
		return (int)$this->db->query($sql)->row['found'] === 2;
	}

	private function where(array $data): string {
		$where = [];
		$source = $data['filter_source'] ?? '';
		if ($source === 'quick' || $source === 'regular') {
			// Follow Quick Order's badge. Never infer a source from comments or a missing payment.
			if ($this->quickOrdersAvailable()) {
				$table = DB_PREFIX . 'ocn_quick_order';
				$where[] = ($source === 'regular' ? 'NOT ' : '')
					. "EXISTS (SELECT 1 FROM `$table` q WHERE q.order_id = o.order_id AND q.store_id = o.store_id)";
			} elseif ($source === 'quick') {
				$where[] = '1 = 0';
			}
		}
		$today = new \DateTimeImmutable('today');
		$period = $data['filter_period'] ?? '';
		$start = match ($period) {
			'today' => $today,
			'yesterday' => $today->modify('-1 day'),
			'7d' => $today->modify('-6 days'),
			'30d' => $today->modify('-29 days'),
			'month' => $today->modify('first day of this month'),
			default => null
		};
		if ($start) {
			$from = $start->format('Y-m-d');
			$until = ($period === 'yesterday' ? $today : $today->modify('+1 day'))->format('Y-m-d');
			$where[] = "o.date_added >= '$from' AND o.date_added < '$until'";
		}
		$statuses = array_filter(explode(',', (string)($data['filter_order_status'] ?? '')));
		if ($statuses) {
			$where[] = 'o.order_status_id IN (' . implode(',', array_map('intval', $statuses)) . ')';
		} elseif (isset($data['filter_order_status_id']) && $data['filter_order_status_id'] !== '') {
			$where[] = 'o.order_status_id = ' . (int)$data['filter_order_status_id'];
		} else {
			$where[] = 'o.order_status_id > 0';
		}
		foreach (['order_id', 'customer_id'] as $column) {
			if (!empty($data['filter_' . $column])) {
				$where[] = 'o.' . $column . ' = ' . (int)$data['filter_' . $column];
			}
		}
		if (isset($data['filter_store_id']) && $data['filter_store_id'] !== '') {
			$where[] = 'o.store_id = ' . (int)$data['filter_store_id'];
		}
		if (!empty($data['filter_customer'])) {
			$where[] = "LOWER(CONCAT(o.firstname, ' ', o.lastname)) LIKE '" . $this->db->escape('%' . mb_strtolower($data['filter_customer'], 'UTF-8') . '%') . "'";
		}
		if (!empty($data['filter_total'])) {
			$where[] = 'o.total = ' . (float)$data['filter_total'];
		}
		foreach (['date' => 'date_added', 'date_modified' => 'date_modified'] as $key => $column) {
			foreach (['from' => '>=', 'to' => '<='] as $suffix => $comparison) {
				$date = $data['filter_' . $key . '_' . $suffix] ?? '';
				if ($date !== '') {
					$where[] = "DATE(o.$column) $comparison DATE('" . $this->db->escape($date) . "')";
				}
			}
		}
		if (isset($data['filter_telephone'])) {
			$digits = preg_replace('/[^0-9]/', '', $data['filter_telephone']);
			$phone = 'o.telephone';
			foreach ([' ', '+', '-', '(', ')', '.', "\u{00A0}", "\u{202F}", "\u{2011}"] as $symbol) {
				$phone = "REPLACE($phone, '$symbol', '')";
			}
			$where[] = $digits === '' ? '1 = 0' : "INSTR($phone, '$digits') > 0";
		}
		if (isset($data['filter_email'])) {
			$where[] = $this->contains('o.email', $data['filter_email']);
		}
		foreach (['payment_method', 'shipping_method'] as $column) {
			if (!isset($data['filter_' . $column])) {
				continue;
			}
			// JSON_UNQUOTE decodes Cyrillic names stored as Unicode escapes. Never search
			// unrelated details such as cost. Imported legacy orders may contain plain text.
			$field = 'o.' . $column;
			$method = "CASE WHEN JSON_VALID($field) THEN CONCAT_WS(' ', JSON_UNQUOTE(JSON_EXTRACT($field, '$.name')),
				JSON_UNQUOTE(JSON_EXTRACT($field, '$.code'))) ELSE $field END";
			$where[] = $this->contains($method, $data['filter_' . $column]);
		}
		return implode(' AND ', $where);
	}

	private function contains(string $field, string $value): string {
		return "INSTR(LOWER($field), LOWER('" . $this->db->escape($value) . "')) > 0";
	}
}
