<?php
namespace Opencart\Catalog\Controller\Extension\OcnAdmin\Event;

class Counts extends \Opencart\System\Engine\Controller {
	private bool $menu = false;

	public function menu(string &$route, array &$args): void {
		// A standalone sidebar or a short list of direct children is cheaper with the stock queries.
		$this->menu = $route === 'common/menu';
	}

	public function index(string &$route, array &$args): void {
		if (!$this->menu || $route !== 'catalog/product.getTotalProducts' || count($args) !== 1) {
			return;
		}

		// Batch subtree counters in common/menu and reuse them later in module/category.
		$data = $args[0] ?? null;

		if (!is_array($data) || count($data) !== 2 || ($data['filter_sub_category'] ?? false) !== true) {
			return;
		}

		$id = $data['filter_category_id'] ?? null;

		if ((!is_int($id) && !(is_string($id) && ctype_digit($id))) || (int)$id <= 0) {
			return;
		}

		if ($this->config->get('other_admin_status') && $this->config->get('other_admin_counts') && $this->config->get('config_product_count')) {
			$route = 'extension/ocn_admin/catalog/counts.getTotalProducts';
		}
	}
}
