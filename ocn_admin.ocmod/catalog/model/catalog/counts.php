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

		return $this->totals[$store][$language][(int)$data['filter_sub_category']][(int)$data['filter_category_id']] ?? 0;
	}

	private function getCounts(int $store, int $language): array {
		// Mirror 4.1.0.4 getTotalProducts. Only the subtree branch scopes category_to_store
		// to the current store. Both branches require a matching product_to_store row.
		$prefix = DB_PREFIX;
		$sql = "SELECT targets.subtree, targets.target_id, COUNT(DISTINCT p.product_id) AS total
			FROM (
				SELECT category_id, category_id AS target_id, 0 AS subtree
				FROM `{$prefix}category_to_store`
				UNION ALL
				SELECT cp.category_id, cp.path_id, 1
				FROM `{$prefix}category_path` cp
				INNER JOIN `{$prefix}category_to_store` cs ON cs.category_id = cp.category_id AND cs.store_id = $store
			) targets
			INNER JOIN `{$prefix}product_to_category` pc ON pc.category_id = targets.category_id
			INNER JOIN `{$prefix}product_to_store` ps ON ps.product_id = pc.product_id AND ps.store_id = $store
			INNER JOIN `{$prefix}product` p ON p.product_id = ps.product_id AND p.status = 1 AND p.date_available <= NOW()
			INNER JOIN `{$prefix}product_description` pd ON pd.product_id = p.product_id AND pd.language_id = $language
			GROUP BY targets.subtree, targets.target_id";

		$counts = [];

		foreach ($this->db->query($sql)->rows as $row) {
			$counts[(int)$row['subtree']][(int)$row['target_id']] = (int)$row['total'];
		}

		return $counts;
	}
}
