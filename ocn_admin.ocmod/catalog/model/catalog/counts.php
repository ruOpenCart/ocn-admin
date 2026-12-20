<?php
namespace Opencart\Catalog\Model\Extension\OcnAdmin\Catalog;

class Counts extends \Opencart\System\Engine\Model {
	// Loader retains this model only for the lifetime of the current registry.
	private array $totals = [];

	public function getTotalProducts(array $data): int {
		$store = (int)$this->config->get('config_store_id');
		$language = (int)$this->config->get('config_language_id');

		if (!isset($this->totals[$store][$language])) {
			$this->totals[$store][$language] = $this->getCounts($store, $language);
		}

		return (int)($this->totals[$store][$language][(int)$data['filter_category_id']] ?? 0);
	}

	private function getCounts(int $store, int $language): array {
		// One product may belong to several descendants of the same parent.
		$prefix = DB_PREFIX;
		$sql = "SELECT cp.path_id, COUNT(DISTINCT pc.product_id) AS total
			FROM `{$prefix}product_to_category` pc
			INNER JOIN `{$prefix}product` p ON p.product_id = pc.product_id AND p.status = 1 AND p.date_available <= NOW()
			INNER JOIN `{$prefix}product_to_store` ps ON ps.product_id = pc.product_id AND ps.store_id = $store
			INNER JOIN `{$prefix}product_description` pd ON pd.product_id = pc.product_id AND pd.language_id = $language
			INNER JOIN `{$prefix}category_to_store` cs ON cs.category_id = pc.category_id AND cs.store_id = $store
			INNER JOIN `{$prefix}category_path` cp ON cp.category_id = pc.category_id
			GROUP BY cp.path_id";

		return array_column($this->db->query($sql)->rows, 'total', 'path_id');
	}
}
