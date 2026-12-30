<?php
namespace Opencart\Catalog\Model\Extension\OcnAdmin\Catalog;

class Counts extends \Opencart\System\Engine\Model {
	// Loader retains this model only for the lifetime of the current registry.
	private array $totals = [];

	public function getTotalProducts(array $data): int {
		$store = (int)$this->config->get('config_store_id');
		$language = (int)$this->config->get('config_language_id');

		$context = [
			DB_PREFIX, $store, $language, date('Ymd'), date_default_timezone_get(),
			$this->config->get('config_customer_group_id'), $this->config->get('config_tax'),
			$this->registry->get('session')->data['currency'] ?? $this->config->get('config_currency')
		];
		$key = 'product.ocn_admin.counts.v1.' . hash('sha256', serialize($context));
		$id = (int)$data['filter_category_id'];
		if (isset($this->totals[$key])) return (int)($this->totals[$key][$id] ?? 0);

		// Only the file adapter invalidates product.* on delete('product').
		$cache = $this->config->get('cache_engine') === 'file' && (string)$this->config->get('re_catalog_fast') !== '0'
			? $this->registry->get('cache') : null;
		$now = time();
		if ($cache) {
			try {
				$hit = $cache->get($key);
				if (is_array($hit) && is_int($hit['expires'] ?? null) && $hit['expires'] > $now && $hit['expires'] <= $now + 60
					&& !empty($hit['counts']) && is_array($hit['counts'])) {
					$this->totals[$key] = $hit['counts'];
					return (int)($hit['counts'][$id] ?? 0);
				}
			} catch (\Throwable $e) {
				$cache = null;
			}
		}

		$counts = $this->getCounts($store, $language);
		if (!$counts) return 0;
		$this->totals[$key] = $counts;
		$ttl = $now + 60 - time();
		if ($cache && $ttl > 0) {
			try {
				$cache->set($key, ['counts'=>$counts, 'expires'=>$now + 60], $ttl);
			} catch (\Throwable $e) {
				// The query succeeded. Serve its result even if the cache is unavailable.
			}
		}
		return (int)($counts[$id] ?? 0);
	}

	private function getCounts(int $store, int $language): array {
		// One product may belong to several descendants of the same parent.
		$prefix = DB_PREFIX;
		// MySQL may otherwise pair every product with every store category.
		$hint = defined('OCN_RE_VERSION') && (string)$this->config->get('re_catalog_fast') !== '0' ? '/*!80000 STRAIGHT_JOIN */ ' : '';
		$sql = "SELECT {$hint}cp.path_id, COUNT(DISTINCT pc.product_id) AS total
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
