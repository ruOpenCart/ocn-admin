<?php
namespace Opencart\Admin\Controller\Extension\OcnAdmin\Event;

/** Run after AI Simple (0) and each package's Kit event (10). Only rearrange existing links. */
class Sidebar extends \Opencart\System\Engine\Controller {
	private const MAIN = ['theme_ai_simple', 'admin', 'exchange', 'seo'];
	private const GROUPS = [
		'storefront' => ['menu_builder', 'slider', 'wall', 'popular', 'benefits', 'collections', 'footer'],
		'catalog' => ['search', 'filters', 'promotions', 'feedback', 'quick_order', 'restock'],
		'services' => ['backup', 'cdek', 'pochta', 'currency_cbr', 'metrika', 'yml'],
		'protection' => ['security', 'privacy', 'captcha_yandex'],
		'more' => []
	];

	public function index(string &$route, array &$data): void {
		$mode = $this->config->get('other_admin_menu_mode') ?: 'compact';
		$active = $this->config->get('other_admin_status') && in_array($mode, ['compact', 'all', 'off'], true);
		// Previous releases used "off" for an unfiltered flat list.
		$grouped = $mode !== 'off' && (!$this->config->has('other_admin_menu_grouped') || $this->config->get('other_admin_menu_grouped'));
		$all = $mode !== 'compact';
		$editor = $this->config->get('ocn_admin_collect_menu');

		if ((!$active && !$editor) || empty($this->session->data['user_token'])) {
			return;
		}

		if ($active && !$editor && $this->config->get('other_admin_tools') && $this->user->hasPermission('access', 'extension/ocn_admin/other/admin')) {
			$this->addService($data);
		}

		foreach ($data['menus'] ?? [] as $index => $section) {
			if (($section['id'] ?? '') !== 'menu-ocn') {
				continue;
			}

			$main = $groups = $options = $other = $flat = [];
			$selected = explode(',', (string)$this->config->get('other_admin_menu_items'));
			foreach ($section['children'] as $item) {
				$code = $this->code($item);
				$package = substr($code, 4);
				$primary = in_array($package, self::MAIN, true);
				if (!$grouped && (!$code || $primary || $all || in_array($code, $selected, true))) {
					$flat[] = $code ? $this->alignIcon($item) : $item;
				}
				if (!$code) {
					$other[] = $item;
				} elseif ($primary) {
					$main[$package] = $item;
				} else {
					$groups[$this->group($package)][$code] = $item;
				}
			}

			$children = [];
			foreach (self::MAIN as $code) {
				if ($grouped && isset($main[$code])) {
					$children[] = $this->alignIcon($main[$code]);
				}
			}
			if ($editor || $grouped) {
				$this->load->language('extension/ocn_admin/other/admin', 'ocn_sidebar');
			}

			foreach (array_keys(self::GROUPS) as $key) {
				if ((!$editor && !$grouped) || empty($groups[$key])) {
					continue;
				}

				$label = $this->language->get('ocn_sidebar_menu_' . $key);
				$visible = [];
				foreach ($groups[$key] as $code => $item) {
					if ($editor) {
						$options[$key]['name'] = $label;
						$options[$key]['items'][$code] = html_entity_decode(trim(strip_tags($item['name'])), ENT_QUOTES, 'UTF-8');
					}
					if ($grouped && ($all || in_array($code, $selected, true))) {
						$visible[] = $this->alignIcon($item);
					}
				}
				if ($visible) {
					$children[] = ['name' => $label, 'href' => '', 'children' => $visible];
				}
			}

			if ($editor) {
				$this->config->set('ocn_admin_menu_options', $options);
			}
			if ($active) {
				$data['menus'][$index]['children'] = $grouped ? array_merge($children, $other) : $flat;
				if (!$data['menus'][$index]['children']) {
					unset($data['menus'][$index]);
				}
			}
			break;
		}
	}

	// Float the existing Kit icon before the text so a long title cannot push it onto a line of its own.
	private function alignIcon(array $item): array {
		if (preg_match('~^([^<]+) (<i class="[^"]*float-end[^"]*" aria-hidden="true"></i>)$~uD', $item['name'], $parts)) {
			$item['name'] = str_replace('float-end', 'float-end ms-2', $parts[2]) . $parts[1];
		}

		foreach ($item['children'] ?? [] as $index => $child) {
			$item['children'][$index] = $this->alignIcon($child);
		}

		return $item;
	}

	private function code(array $item): string {
		if (preg_match('/^menu-(ocn_[a-z0-9_]+)$/D', $item['id'] ?? '', $match)) {
			return $match[1];
		}

		// AI Simple supplies links to the theme and Privacy without a Kit id.
		if (preg_match('~[?&]route=extension/(ocn_[a-z0-9_]+)/~', rawurldecode($item['href'] ?? ''), $match)) {
			return $match[1];
		}
		return '';
	}

	private function group(string $code): string {
		foreach (self::GROUPS as $key => $codes) {
			if (in_array($code, $codes, true)) {
				return $key;
			}
		}
		return 'more';
	}

	private function addService(array &$data): void {
		if (!$this->user->hasPermission('access', 'common/developer') && !$this->user->hasPermission('access', 'marketplace/cron')
			&& !$this->user->hasPermission('access', 'tool/log')) {
			return;
		}
		foreach ($data['menus'] ?? [] as $i => $menu) {
			if (($menu['id'] ?? '') === 'menu-system') {
				$this->load->language('extension/ocn_admin/other/service');
				$link = [
					'name' => $this->language->get('service_title'),
					'href' => $this->url->link('extension/ocn_admin/other/admin.service', 'user_token=' . $this->session->data['user_token']),
					'children' => []
				];
				foreach ($menu['children'] as $j => $group) {
					foreach ($group['children'] ?? [] as $child) {
						if (preg_match('~[?&]route=tool/(upgrade|backup|upload|log)(&|$)~', rawurldecode(html_entity_decode($child['href'] ?? '')))) {
							array_unshift($data['menus'][$i]['children'][$j]['children'], $link);
							return;
						}
					}
				}
				$data['menus'][$i]['children'][] = $link;
				break;
			}
		}
	}
}
