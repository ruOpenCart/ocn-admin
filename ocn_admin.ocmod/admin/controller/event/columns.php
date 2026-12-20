<?php
namespace Opencart\Admin\Controller\Extension\OcnAdmin\Event;

class Columns extends \Opencart\System\Engine\Controller {
	public function index(string &$route, array &$data, string &$output): void {
		$product = $route === 'catalog/product_list';
		$type = $product ? 'product' : 'order';

		if (!$this->config->get('other_admin_status') || !$this->config->get('other_admin_lists')
			|| !$this->user->hasPermission('access', $product ? 'catalog/product' : 'sale/order')
			|| empty($data[$type . 's']) || str_contains($output, 'ocn-extra-column')) {
			return;
		}

		$ids = implode(',', array_map('intval', array_column($data[$type . 's'], $type . '_id')));
		if (!$ids) {
			return;
		}

		$prefix = DB_PREFIX;
		$language = (int)$this->config->get('config_language_id');
		$sql = $product
			? "SELECT p.product_id AS id, m.name AS first_line, GROUP_CONCAT(DISTINCT cd.name ORDER BY cd.name SEPARATOR ', ') AS second_line
				FROM {$prefix}product p LEFT JOIN {$prefix}manufacturer m ON p.manufacturer_id = m.manufacturer_id
				LEFT JOIN {$prefix}product_to_category pc ON p.product_id = pc.product_id
				LEFT JOIN {$prefix}category_description cd ON cd.category_id = pc.category_id AND cd.language_id = $language
				WHERE p.product_id IN ($ids) GROUP BY p.product_id, m.name"
			: "SELECT order_id AS id, telephone AS first_line, email AS second_line FROM `{$prefix}order` WHERE order_id IN ($ids)";
		$rows = array_column($this->db->query($sql)->rows, null, 'id');
		$this->load->language('extension/ocn_admin/event/management');
		$title = $this->language->get('ocn_column_' . $type);
		$class = 'class="ocn-extra-column d-none d-xl-table-cell text-break"';
		$escape = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
		$output = preg_replace_callback('~<tr\b[^>]*>.*?</tr>~s', static function ($match) use ($rows, $class, $title, $escape) {
			$row = $match[0];
			if (str_contains($row, '<th')) {
				$cell = "<th $class>" . $escape($title) . '</th>';
			} elseif (preg_match('~name="selected\[\]" value="(\d+)"~', $row, $id) && isset($rows[$id[1]])) {
				$item = $rows[$id[1]];
				$cell = "<td $class>" . $escape($item['first_line']) . '<small class="d-block text-body-secondary">' . $escape($item['second_line']) . '</small></td>';
			} else {
				return $row;
			}

			return preg_replace_callback('~(?:<t[hd]\b[^>]*>.*?</t[hd]>\s*){4}~s', static fn($cells) => $cells[0] . $cell, $row, 1) ?? $row;
		}, $output) ?? $output;
	}
}
