<?php
namespace Opencart\Admin\Controller\Extension\OcnAdmin\Event;

class Products extends \Opencart\System\Engine\Controller {
	private const MISSING = ['image', 'description', 'seo', 'sku', 'duplicate_sku', 'price', 'translation', 'conflict'];

	private function enabled(): bool {
		return $this->config->get('other_admin_status') && $this->config->get('other_admin_lists') && $this->user->hasPermission('access', 'catalog/product');
	}

	private function missing(): array {
		$filters = [];

		foreach (self::MISSING as $name) {
			$key = 'filter_no_' . $name;

			if (($this->request->get[$key] ?? '') === '1') {
				$filters[$key] = '1';
			}
		}

		$store = $this->request->get['filter_store_id'] ?? '';
		if (is_string($store) && $store !== '') {
			$filters['filter_store_id'] = preg_match('/^(?:0|[1-9][0-9]{0,8})$/D', $store) ? $store : '-1';
		}
		return $filters;
	}

	// OpenCart 4.1 resolves the model route after the before event.
	public function filter(string &$route, array &$args): void {
		if (!$this->enabled() || !in_array($this->request->get['route'] ?? '', ['catalog/product', 'catalog/product.list', 'catalog/product.getList'], true)
			|| !isset($args[0]['start'], $args[0]['limit']) || !array_key_exists('filter_price_from', $args[0])
			|| !in_array($route, ['catalog/product.getProducts', 'catalog/product.getTotalProducts'], true)) {
			return;
		}

		$missing = $this->missing();

		if ($missing) {
			$args[0] = array_replace($args[0], $missing);
			$route = 'extension/ocn_admin/products' . substr($route, strlen('catalog/product'));
		}
	}

	private function preserve(string $url): string {
		$params = $this->missing();
		$view = $this->request->get['ocn_view'] ?? '';
		if (is_string($view) && ctype_digit($view)) {
			$params['ocn_view'] = $view;
		}
		foreach (['sort' => ['pd.name', 'p.model', 'p.price', 'p.quantity', 'p.status', 'p.sort_order'], 'order' => ['ASC', 'DESC']] as $key => $allowed) {
			$value = $this->request->get[$key] ?? '';
			if (in_array($value, $allowed, true)) {
				$params[$key] = $value;
			}
		}

		if (str_contains($url, 'route=catalog/product&') && isset($this->request->get['page'])) {
			$params['page'] = max(1,(int)$this->request->get['page']);
		}
		foreach ($params as $key => $value) {
			if (!str_contains($url, '&amp;' . $key . '=') && !str_contains($url, '&' . $key . '=')) {
				$url .= '&amp;' . $key . '=' . $value;
			}
		}

		return $url;
	}

	public function form(string &$route, array &$data): void {
		if (!$this->enabled() || $route !== 'catalog/product_form') {
			return;
		}

		if (isset($data['back'])) {
			$data['back'] = $this->preserve($data['back']);
		}
		foreach ($data['breadcrumbs'] ?? [] as $index => $crumb) {
			if (str_contains($crumb['href'], 'route=catalog/product&')) {
				$data['breadcrumbs'][$index]['href'] = $this->preserve($crumb['href']);
			}
		}
	}

	public function index(string &$route, array &$data, string &$output): void {
		if (!$this->enabled()) {
			return;
		}

		if ($route === 'catalog/product_list') {
			// Retain the native table, links inserted by other events and the bulk-action form.
			if (!str_contains($output, 'ocn-products-top') && isset($data['pagination'], $data['results'])) {
				$top = '<div class="ocn-products-top"><div>' . $data['pagination'] . '</div><span>' . $data['results'] . '</span></div>';
				$output = $top . $output;
			}

			$output = preg_replace_callback('~(href|data-oc-load)="([^"]*\?route=catalog/product\.(?:list|form)&[^"]*)"~', function(array $match): string {
				return $match[1] . '="' . $this->preserve($match[2]) . '"';
			}, $output) ?? $output;
			return;
		}

		if ($route !== 'catalog/product' || !str_contains($output, 'id="form-filter"') || str_contains($output, 'data-ocn-products')) {
			return;
		}

		$this->load->language('extension/ocn_admin/event/products', 'ocn_products');
		$text = fn(string $key): string => htmlspecialchars($this->language->get('ocn_products_' . $key), ENT_QUOTES, 'UTF-8');
		$missing = $this->missing();
		$stores = [0 => $this->config->get('config_name')] + array_column(
			$this->db->query("SELECT store_id, name FROM `" . DB_PREFIX . "store` ORDER BY name, store_id")->rows, 'name', 'store_id'
		);
		$storeField = '<div class="mb-3"><label for="ocn-product-store" class="form-label">' . $text('store') .
			'</label><select class="form-select" id="ocn-product-store" name="filter_store_id"><option value="">' . $text('all_stores') . '</option>';
		foreach ($stores as $id => $name) {
			$storeField .= '<option value="' . (int)$id . '"' . (($missing['filter_store_id'] ?? '') === (string)$id ? ' selected' : '') . '>'
				. htmlspecialchars((string)$name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false) . '</option>';
		}
		$storeField .= '</select></div>';
		$checks = '<div class="ocn-products-missing">';

		foreach (self::MISSING as $key) {
			$name = 'filter_no_' . $key;
			$checks .= '<label><input class="form-check-input" type="checkbox" name="' . $name . '" value="1"' . (isset($missing[$name]) ? ' checked' : '') . '> ' . $text($key) . '</label>';
		}

		$checks .= '<span class="form-text">' . $text('help') . '</span></div>';
		$view = dirname(__DIR__, 2) . '/view/';
		$base = '../extension/ocn_admin/admin/view/';
		$assets = '<link rel="stylesheet" href="' . $base . 'stylesheet/products.css?v=' . filemtime($view . 'stylesheet/products.css') . '">';
		$assets .= '<script defer src="' . $base . 'javascript/products.js?v=' . filemtime($view . 'javascript/products.js') . '"></script>';

		$start = strpos($output, '<form id="form-filter">');
		$end = $start === false ? false : strpos($output, '</form>', $start);
		if ($end === false) {
			return;
		}

		$before = substr($output, 0, $start);
		$before = str_replace('id="filter-product" class="col-lg-3 col-md-12 order-lg-last d-none d-lg-block mb-3"', 'id="filter-product" class="col-12 mb-3"', $before);
		$before = preg_replace('~<button [^>]*onclick="[^"]*#filter-product[^"]*"[^>]*>.*?</button>~', '', $before, 1) ?? $before;
		$before = str_replace('</head>', $assets . '</head>', $before);
		if (isset($data['add'])) {
			$before = str_replace('href="' . $data['add'] . '"', 'href="' . $this->preserve($data['add']) . '" data-ocn-add-product', $before);
		}

		$form = substr($output, $start, $end - $start);
		// In some Russian language packs text_to is translated for an email recipient.
		$form = str_replace('placeholder="Кому"', 'placeholder="До"', $form);
		$form = str_replace('<form id="form-filter">', '<form id="form-filter" data-ocn-products data-error="' . $text('error') . '" data-choose="' . $text('choose') . '" data-range="' . $text('range') . '">', $form);
		$form = str_replace('<div class="text-end">', $storeField . $checks . '<div class="text-end">', $form);
		$after = str_replace('class="col col-lg-9 col-md-12"', 'class="col-12 ocn-products-list"', substr($output, $end));
		if ($this->user->hasPermission('access', 'extension/ocn_admin/other/admin')) {
			$panels = $this->load->controller('extension/ocn_admin/event/views', 'product')
				. $this->load->controller('extension/ocn_admin/event/bulk');
			$after = str_replace('<div id="product" class="card-body">', $panels . '<div id="product" class="card-body">', $after);
		}
		$output = $before . $form . $after;
	}
}
