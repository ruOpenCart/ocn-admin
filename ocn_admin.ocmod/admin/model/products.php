<?php
namespace Opencart\Admin\Model\Extension\OcnAdmin;

/**
 * The store and missing-data filters share this product list query. Apply all
 * predicates before LIMIT and share the same WHERE clause with the pager.
 */
class Products extends \Opencart\System\Engine\Model {
	public function getProducts(array $data): array {
		$sorts = ['pd.name', 'p.model', 'p.price', 'p.quantity', 'p.status', 'p.sort_order'];
		$sort = in_array($data['sort'] ?? '', $sorts, true) ? $data['sort'] : 'pd.name';
		$order = ($data['order'] ?? '') === 'DESC' ? 'DESC' : 'ASC';
		$offset = max(0, (int)$data['start']);
		$limit = (int)$data['limit'] > 0 ? (int)$data['limit'] : 20;

		$rows = $this->db->query("SELECT p.*, pd.*, p.product_id AS product_id, COALESCE(pd.name, p.model) AS name" . $this->source($data) . " ORDER BY $sort $order, p.product_id $order LIMIT $offset, $limit")->rows;

		foreach ($rows as &$row) {
			$row['variant'] = $row['variant'] ? json_decode($row['variant'], true) : [];
			$row['override'] = $row['override'] ? json_decode($row['override'], true) : [];
		}

		return $rows;
	}

	public function getTotalProducts(array $data): int {
		return (int)$this->db->query("SELECT COUNT(*) AS total" . $this->source($data))->row['total'];
	}

	private function source(array $data): string {
		$p = DB_PREFIX;
		$language = (int)$this->config->get('config_language_id');
		$joinDescription = !empty($data['filter_no_translation']) ? 'LEFT JOIN' : 'JOIN';
		$sql = " FROM `{$p}product` p $joinDescription `{$p}product_description` pd ON pd.product_id = p.product_id AND pd.language_id = $language WHERE 1=1";

		if (isset($data['filter_store_id']) && $data['filter_store_id'] !== '') {
			$store = (int)$data['filter_store_id'];
			$sql .= " AND EXISTS (SELECT 1 FROM `{$p}product_to_store` ps WHERE ps.product_id=p.product_id AND ps.store_id=$store)";
		}

		if (!empty($data['filter_master_id'])) {
			$sql .= " AND p.master_id = " . (int)$data['filter_master_id'];
		}

		$names = [];
		foreach (array_filter(preg_split('/\s+/', trim((string)$data['filter_name']))) as $word) {
			$names[] = "LCASE(pd.name) LIKE '%" . $this->db->escape(oc_strtolower($word)) . "%'";
		}
		if ($names) {
			$join = $this->config->get('config_product_search_admin') === 'and' ? ' AND ' : ' OR ';
			$sql .= " AND (" . implode($join, $names) . ")";
		}

		if (!empty($data['filter_model'])) {
			$model = $this->db->escape(oc_strtolower($data['filter_model']) . '%');
			$sql .= " AND (LCASE(p.model) LIKE '$model' OR EXISTS (SELECT 1 FROM `{$p}product_code` pc
				WHERE pc.product_id = p.product_id AND LCASE(pc.`value`) LIKE '$model'))";
		}

		if (isset($data['filter_category_id']) && $data['filter_category_id'] !== '') {
			$sql .= " AND EXISTS (SELECT 1 FROM `{$p}product_to_category` c WHERE c.product_id = p.product_id AND c.category_id = " . (int)$data['filter_category_id'] . ")";
		}

		foreach (['manufacturer_id' => 'manufacturer_id =', 'status' => 'status =', 'price_from' => 'price >=',
			'price_to' => 'price <=', 'quantity_from' => 'quantity >=', 'quantity_to' => 'quantity <='] as $key => $predicate) {
			$value = $data['filter_' . $key] ?? '';

			if ($value !== '') {
				$sql .= ' AND p.' . $predicate . ' ' . (str_starts_with($key, 'price_') ? (float)$value : (int)$value);
			}
		}

		if (!empty($data['filter_no_sku'])) {
			$sql .= " AND NOT EXISTS (SELECT 1 FROM {$p}product_code sku WHERE sku.product_id=p.product_id AND sku.code='SKU' AND TRIM(sku.value)<>'')";
		}
		if (!empty($data['filter_no_duplicate_sku'])) {
			$sql .= " AND EXISTS (SELECT 1 FROM {$p}product_code sku JOIN {$p}product_code dup
				ON dup.code='SKU' AND dup.value=sku.value AND dup.product_code_id<>sku.product_code_id
				WHERE sku.product_id=p.product_id AND sku.code='SKU' AND TRIM(sku.value)<>'')";
		}
		if (!empty($data['filter_no_price'])) $sql .= ' AND p.price <= 0';
		if (!empty($data['filter_no_translation'])) {
			$sql .= " AND EXISTS (SELECT 1 FROM {$p}language l WHERE l.status=1 AND NOT EXISTS
				(SELECT 1 FROM {$p}product_description d WHERE d.product_id=p.product_id AND d.language_id=l.language_id AND TRIM(d.name)<>''))";
		}
		if (!empty($data['filter_no_conflict'])) {
			$sql .= " AND EXISTS (SELECT 1 FROM {$p}seo_url a JOIN {$p}seo_url b
				ON a.store_id=b.store_id AND a.language_id=b.language_id AND a.keyword=b.keyword AND a.seo_url_id<>b.seo_url_id
				WHERE a.`key`='product_id' AND a.`value`=CAST(p.product_id AS BINARY) AND a.keyword<>''"
				. (isset($store) ? " AND a.store_id=$store" : '') . ")";
		}
		if (!empty($data['filter_no_image'])) {
			$sql .= " AND (p.image IS NULL OR TRIM(p.image) IN ('', 'no_image.png'))";
		}

		if (!empty($data['filter_no_description'])) {
			// CKEditor can store an empty paragraph as literal or HTML-encoded markup.
			$description = "LOWER(COALESCE(pd.description, ''))";
			foreach (['&amp;' => '&', '&lt;' => '<', '&gt;' => '>', '&nbsp;' => '', '<p>' => '', '</p>' => '', '<br>' => '', '<br />' => '', '<br/>' => ''] as $from => $to) {
				$description = "REPLACE($description, '$from', '$to')";
			}
			$sql .= " AND $description NOT REGEXP '[^[:space:]]'";
		}

		if (!empty($data['filter_no_seo'])) {
			$sql .= " AND EXISTS (SELECT 1 FROM `{$p}product_to_store` ps WHERE ps.product_id = p.product_id
				AND NOT EXISTS (SELECT 1 FROM `{$p}seo_url` u WHERE u.`key` = 'product_id' AND u.`value` = CAST(p.product_id AS BINARY)
					AND u.store_id = ps.store_id AND u.language_id = $language AND TRIM(u.keyword) <> ''))";
		}

		return $sql;
	}
}
