<?php
namespace Opencart\Admin\Model\Extension\OcnAdmin;

class Search extends \Opencart\System\Engine\Model {
	/**
	 * Read-only links to the same forms and order details as the stock lists.
	 * OpenCart checks modify permission separately on each write endpoint.
	 *
	 * @return list<array{group:string,label:string,detail:string,href:string}>
	 */
	public function find(string $query): array {
		$query = trim($query);
		$token = $this->session->data['user_token'] ?? '';

		if (!$token || !$this->user->isLogged() || $query === '' || mb_strlen($query) > 80) {
			return [];
		}

		$number = preg_match('/^#?([0-9]{1,10})$/D', $query, $match) ? (int)$match[1] : 0;
		$text = mb_strlen($query) >= 2 && !str_starts_with($query, '#');

		if (!$number && !$text) {
			return [];
		}

		$this->load->language('extension/ocn_admin/event/search');
		$language = (int)$this->config->get('config_language_id');
		$exact = $this->db->escape($query);
		$escaped = $this->db->escape(strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']));
		$like = "LIKE '%" . $escaped . "%' ESCAPE '!'";
		$results = [];

		// Query only sections the current administrator can actually open.
		if ($this->user->hasPermission('access', 'sale/order')) {
			$where = $number ? "o.order_id = " . $number : "(CONCAT_WS(' ', o.firstname, o.lastname) " . $like . " OR CONCAT_WS(' ', o.lastname, o.firstname) " . $like . ")";
			$orders = $this->db->query("SELECT o.order_id, CONCAT_WS(' ', o.firstname, o.lastname) AS customer
				FROM `" . DB_PREFIX . "order` o WHERE o.order_status_id > 0 AND " . $where . "
				ORDER BY o.order_id DESC LIMIT 4")->rows;

			foreach ($orders as $order) {
				$results[] = $this->item('orders', '#' . $order['order_id'], $order['customer'], 'sale/order.info', ['order_id' => (int)$order['order_id']]);
			}
		}

		if (!$text) {
			return $results;
		}

		if ($this->user->hasPermission('access', 'catalog/product')) {
			// In 4.1 SKU lives in product_code. Multiple codes must not duplicate products.
			$products = $this->db->query("SELECT p.product_id, p.master_id, p.model, d.name, s.sku
				FROM `" . DB_PREFIX . "product` p
				JOIN `" . DB_PREFIX . "product_description` d ON d.product_id = p.product_id AND d.language_id = " . $language . "
				LEFT JOIN (SELECT product_id, MIN(`value`) AS sku, MAX(`value` = '" . $exact . "') AS exact_sku
					FROM `" . DB_PREFIX . "product_code`
					WHERE `code` = 'SKU' AND `value` " . $like . " GROUP BY product_id) s ON s.product_id = p.product_id
				WHERE d.name " . $like . " OR p.model " . $like . " OR s.sku IS NOT NULL
				ORDER BY COALESCE(s.exact_sku, 0) DESC, (p.model = '" . $exact . "') DESC, (d.name = '" . $exact . "') DESC, d.name, p.product_id LIMIT 4")->rows;
			$catalog = [];

			foreach ($products as $product) {
				$args = ['product_id' => (int)$product['product_id']];

				if ($product['master_id']) {
					$args['master_id'] = (int)$product['master_id'];
				}

				$detail = $product['model'] . ($product['sku'] !== null ? ' · SKU ' . $product['sku'] : '');
				$catalog[] = $this->item('products', $product['name'], $detail, 'catalog/product.form', $args);
			}

			$results = $number ? array_merge($results, $catalog) : array_merge($catalog, $results);
		}

		if ($this->user->hasPermission('access', 'catalog/category')) {
			$categories = $this->db->query("SELECT c.category_id, d.name, parent.name AS parent_name
				FROM `" . DB_PREFIX . "category` c
				JOIN `" . DB_PREFIX . "category_description` d ON d.category_id = c.category_id AND d.language_id = " . $language . "
				LEFT JOIN `" . DB_PREFIX . "category_description` parent ON parent.category_id = c.parent_id AND parent.language_id = d.language_id
				WHERE d.name " . $like . " ORDER BY (d.name = '" . $exact . "') DESC, d.name, c.category_id LIMIT 4")->rows;

			foreach ($categories as $category) {
				$detail = ($category['parent_name'] ? $category['parent_name'] . ' · ' : '') . '#' . $category['category_id'];
				$results[] = $this->item('categories', $category['name'], $detail, 'catalog/category.form', ['category_id' => (int)$category['category_id']]);
			}
		}

		if ($this->user->hasPermission('access', 'customer/customer')) {
			$customers = $this->db->query("SELECT customer_id, CONCAT_WS(' ', firstname, lastname) AS customer, email
				FROM `" . DB_PREFIX . "customer` WHERE CONCAT_WS(' ', firstname, lastname) " . $like . "
				OR CONCAT_WS(' ', lastname, firstname) " . $like . " OR email " . $like . "
				ORDER BY (email = '" . $exact . "') DESC, lastname, firstname, customer_id LIMIT 4")->rows;

			foreach ($customers as $customer) {
				$results[] = $this->item('customers', trim($customer['customer']) ?: '#' . $customer['customer_id'], $customer['email'], 'customer/customer.form', ['customer_id' => (int)$customer['customer_id']]);
			}
		}

		return $results;
	}

	private function item(string $group, string $label, string $detail, string $route, array $args): array {
		return [
			'group'  => $this->language->get('ocn_search_' . $group),
			'label'  => html_entity_decode($label, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
			'detail' => html_entity_decode($detail, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
			'href'   => $this->url->link($route, ['user_token' => $this->session->data['user_token']] + $args, true)
		];
	}
}
