<?php
namespace Opencart\Admin\Controller\Extension\OcnAdmin\Event;

class Orders extends \Opencart\System\Engine\Controller {
	private const FIELDS = ['telephone', 'email', 'payment_method', 'shipping_method'];

	private const OPTIONS = [
		'source' => ['quick', 'regular'],
		'period' => ['today', 'yesterday', '7d', '30d', 'month']
	];

	private function enabled(): bool {
		return $this->config->get('other_admin_status') && $this->config->get('other_admin_lists')
			&& $this->user->hasPermission('access', 'sale/order');
	}

	private function filters(bool $back = false): array {
		$filters = [];
		$fields = self::FIELDS;
		if ($back) {
			// The stock order info controller drops the modification dates on the return link.
			$fields[] = 'date_modified_from';
			$fields[] = 'date_modified_to';
		}
		foreach ($fields as $field) {
			$key = 'filter_' . $field;
			$value = $this->request->get[$key] ?? '';
			if (is_string($value) && trim($value) !== '') {
				$filters[$key] = mb_substr(trim(html_entity_decode($value, ENT_QUOTES, 'UTF-8')), 0, 160, 'UTF-8');
			}
		}
		foreach (self::OPTIONS as $field => $options) {
			$key = 'filter_' . $field;
			$value = $this->request->get[$key] ?? '';
			if (in_array($value, $options, true)) {
				$filters[$key] = $value;
			}
		}
		return $filters;
	}

	/** Redirect only the paginated order list and its matching count, never reports or exports. */
	public function filter(string &$route, array &$args): void {
		if (!$this->enabled() || !in_array($route, ['sale/order.getOrders', 'sale/order.getTotalOrders'], true)
			|| !in_array($this->request->get['route'] ?? '', ['sale/order', 'sale/order.list', 'sale/order.index', 'sale/order.getList'], true)
			|| !isset($args[0]['start'], $args[0]['limit'], $args[0]['sort'], $args[0]['filter_order_status_id'])) {
			return;
		}
		$filters = $this->filters();
		if (!$filters) {
			return;
		}
		$args[0] += $filters;
		$route = 'extension/ocn_admin/other/orders.' . substr($route, strlen('sale/order.'));
	}

	public function back(string &$route, array &$data): void {
		if (!$this->enabled() || $route !== 'sale/order_info') {
			return;
		}
		$filters = $this->filters(true);
		if (isset($data['back'])) {
			$data['back'] = $this->link($data['back'], $filters);
		}
		foreach ($data['breadcrumbs'] ?? [] as $key => $breadcrumb) {
			$data['breadcrumbs'][$key]['href'] = $this->link($breadcrumb['href'], $filters);
		}
	}

	private function link(string $url, array $filters): string {
		$view = $this->request->get['ocn_view'] ?? '';
		if (is_string($view) && preg_match('/^[1-9][0-9]{0,9}$/D', $view)) {
			$filters['ocn_view'] = $view;
		}
		if (!$filters || (defined('HTTP_SERVER') && !str_starts_with($url, HTTP_SERVER . 'index.php?'))) {
			return $url;
		}
		parse_str((string)parse_url(html_entity_decode($url, ENT_QUOTES, 'UTF-8'), PHP_URL_QUERY), $query);
		if (!in_array($query['route'] ?? '', ['sale/order', 'sale/order.info', 'sale/order.list'], true)) {
			return $url;
		}
		$extra = array_diff_key($filters, $query);
		return $extra ? $url . '&amp;' . http_build_query($extra, '', '&amp;', PHP_QUERY_RFC3986) : $url;
	}

	public function index(string &$route, array &$data, string &$output): void {
		if (!$this->enabled()) {
			return;
		}
		$filters = $this->filters();
		if ($route === 'sale/order_list') {
			if (!str_contains($output, 'id="form-order"') || str_contains($output, 'ocn-orders-top')) {
				return;
			}
			if (isset($data['pagination'], $data['results'])) {
				$top = '<div class="ocn-orders-top row align-items-center mb-3"><div class="col-sm-6 text-start">'
					. $data['pagination'] . '</div><div class="col-sm-6 text-end">' . $data['results'] . '</div></div>';
				// Reuse the current page for suggestions, including orders from disabled methods.
				foreach (['payment_method', 'shipping_method'] as $field) {
					$options = [];
					foreach ($data['orders'] ?? [] as $order) {
						$method = $order[$field] ?? '';
						$name = is_array($method) ? ($method['name'] ?? '') : $method;
						if (is_string($name) && trim($name) !== '' && mb_strlen($name, 'UTF-8') <= 160) {
							$options[$name] = '<option value="' . htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"></option>';
						}
					}
					$top .= '<datalist id="ocn-' . $field . '">' . implode('', $options) . '</datalist>';
				}
				$output = preg_replace_callback('~<div class="table-responsive">~', static fn($m) => $top . $m[0], $output, 1) ?? $output;
			}
			if ($filters || isset($this->request->get['ocn_view'])) {
				$output = preg_replace_callback('~\b(href|data-oc-load)="([^"]+)"~', fn($m) =>
					$m[1] . '="' . $this->link($m[2], $filters) . '"', $output) ?? $output;
			}
			return;
		}
		if ($route !== 'sale/order' || !str_contains($output, '<form id="form-filter">') || str_contains($output, 'ocn-orders-grid')) {
			return;
		}

		$this->load->language('extension/ocn_admin/event/orders', 'ocn_orders');
		$escape = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$fields = '';
		foreach (self::OPTIONS as $field => $options) {
			$id = 'ocn-order-' . $field;
			$label = $escape($this->language->get('ocn_orders_entry_' . $field));
			$fields .= '<div class="mb-3"><label for="' . $id . '" class="form-label">' . $label . '</label>'
				. '<select class="form-select" id="' . $id . '" name="filter_' . $field . '">';
			foreach (array_merge([''], $options) as $option) {
				$selected = ($filters['filter_' . $field] ?? '') === $option ? ' selected' : '';
				$fields .= '<option value="' . $option . '"' . $selected . '>'
					. $escape($this->language->get('ocn_orders_text_' . ($option ?: 'any'))) . '</option>';
			}
			$fields .= '</select></div>';
		}
		foreach (self::FIELDS as $field) {
			$id = 'ocn-order-' . str_replace('_', '-', $field);
			$label = $escape($this->language->get('ocn_orders_entry_' . $field));
			$hint = $escape($this->language->get('ocn_orders_hint_' . $field));
			$value = $escape($filters['filter_' . $field] ?? '');
			$list = str_ends_with($field, '_method') ? ' list="ocn-' . $field . '"' : '';
			$mode = $field === 'telephone' ? 'tel' : ($field === 'email' ? 'email' : 'text');
			$fields .= '<div class="mb-3"><label for="' . $id . '" class="form-label">' . $label . '</label>'
				. '<input type="text" inputmode="' . $mode . '" name="filter_' . $field . '" id="' . $id . '"' . $list
				. ' class="form-control" value="' . $value . '" placeholder="' . $hint . '" maxlength="160" autocomplete="off"/></div>';
		}
		$view = dirname(__DIR__, 2) . '/view/';
		$assets = '../extension/ocn_admin/admin/view/';
		$style = '<link rel="stylesheet" href="' . $assets . 'stylesheet/orders.css?v=' . filemtime($view . 'stylesheet/orders.css') . '">';
		$script = '<script defer src="' . $assets . 'javascript/orders.js?v=' . filemtime($view . 'javascript/orders.js') . '"></script>';
		$output = str_replace('</head>', $style . $script . '</head>', $output);
		$error = $escape($this->language->get('ocn_orders_error'));
		$output = str_replace('<form id="form-filter">', '<form id="form-filter" class="ocn-orders-grid" data-error="' . $error . '">' . $fields, $output);
		$output = str_replace('id="filter-order" class="col-lg-3 col-md-12 order-lg-last d-none d-lg-block mb-3"',
			'id="filter-order" class="col-12 d-none d-lg-block mb-3"', $output);
		$output = preg_replace('~<div class="col-lg-9 col-md-12">(\s*<div class="card">\s*<div class="card-header"><i class="fa-solid fa-list")~',
			'<div class="col-12 ocn-orders-list">$1', $output, 1) ?? $output;
		if ($this->registry->has('session') && !empty($this->session->data['user_token'])) {
			$tools = $this->load->controller('extension/ocn_admin/event/views', 'order')
				. $this->load->controller('extension/ocn_admin/event/order_batch');
			$start = '<div class="col-12 ocn-orders-list">';
			$output = str_replace($start, $start . $tools, $output);
		}
		if (isset($data['add'])) {
			$output = str_replace('href="' . $data['add'] . '"', 'href="' . $this->link($data['add'], $filters) . '"', $output);
		}
	}
}
