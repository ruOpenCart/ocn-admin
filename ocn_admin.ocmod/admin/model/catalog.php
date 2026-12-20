<?php
namespace Opencart\Admin\Model\Extension\OcnAdmin;

use Opencart\System\Library\Url;

class Catalog extends \Opencart\System\Engine\Model {
	/**
	 * Resolve a whole page at once. Prefer the main store, then the first
	 * assigned store that publishes the item in its storefront language.
	 *
	 * @param int[] $ids
	 * @return array<int, string> Plain storefront URLs keyed by item ID.
	 */
	public function getLinks(string $type, array $ids): array {
		$ids = array_unique(array_filter(array_map('intval', $ids)));

		if (!$ids || !in_array($type, ['product', 'category'], true)) {
			return [];
		}

		$id = $type . '_id';
		$path = $type === 'category'
			? "(SELECT GROUP_CONCAT(cp.path_id ORDER BY cp.level SEPARATOR '_') FROM `" . DB_PREFIX . "category_path` cp WHERE cp.category_id = item.category_id)"
			: 'item.product_id';

		$sql = "SELECT item." . $id . " AS item_id, " . $path . " AS target, link.store_id, s.url, lang.code
			FROM `" . DB_PREFIX . $type . "` item
			JOIN `" . DB_PREFIX . $type . "_to_store` link ON link." . $id . " = item." . $id . "
			LEFT JOIN `" . DB_PREFIX . "store` s ON s.store_id = link.store_id
			LEFT JOIN `" . DB_PREFIX . "setting` cfg ON cfg.store_id = link.store_id AND cfg.`key` = 'config_language_catalog'
			JOIN `" . DB_PREFIX . "language` lang ON lang.code = COALESCE(cfg.value, '" . $this->db->escape((string)$this->config->get('config_language_catalog')) . "') AND lang.status = 1
			JOIN `" . DB_PREFIX . $type . "_description` d ON d." . $id . " = item." . $id . " AND d.language_id = lang.language_id
			WHERE item.status = 1 AND item." . $id . " IN (" . implode(',', $ids) . ")";

		if ($type === 'product') {
			$sql .= " AND item.date_available <= NOW()";
		}

		$links = [];

		foreach ($this->db->query($sql . " ORDER BY link.store_id")->rows as $row) {
			$item_id = (int)$row['item_id'];
			$base = (int)$row['store_id'] === 0 ? HTTP_CATALOG : (string)$row['url'];

			if (isset($links[$item_id]) || !$row['target'] || !preg_match('~^https?://[^/?#\s]+(?:/[^?#\s]*)?$~iD', $base)) {
				continue;
			}

			$url = new Url(rtrim($base, '/') . '/');
			$args = ['language' => $row['code'], $type === 'product' ? 'product_id' : 'path' => $row['target']];
			$links[$item_id] = $url->link('product/' . $type, $args, true);
		}

		return $links;
	}
}
