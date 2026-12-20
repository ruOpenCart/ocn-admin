<?php
namespace Opencart\Catalog\Controller\Extension\OcnAdmin\Event;

class Counts extends \Opencart\System\Engine\Controller {
	public function index(string &$route, array &$args): void {
		if ($route !== 'catalog/product.getTotalProducts' || count($args) !== 1) {
			return;
		}

		// Only the exact counter calls from common/menu, module/category and product/category.
		$data = $args[0] ?? null;

		if (!is_array($data) || count($data) !== 2 || !is_bool($data['filter_sub_category'] ?? null)) {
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
