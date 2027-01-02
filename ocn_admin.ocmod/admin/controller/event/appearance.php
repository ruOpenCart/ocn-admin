<?php
namespace Opencart\Admin\Controller\Extension\OcnAdmin\Event;

class Appearance extends \Opencart\System\Engine\Controller {
	public function index(string &$route, array &$data, string &$output): void {
		$guest = empty($data['logged']);
		$enabled = $this->config->get('other_admin_status');

		// On the first RE login only the appearance event is registered.
		if ($guest && !$this->config->has('other_admin_status')) {
			$queue = $this->config->get('ocn_install_queue');
			$enabled = is_array($queue) && in_array('ocn_admin', array_column($queue, 'extension'), true);
		}

		if (!$enabled || str_contains($output, 'id="ocn-appearance"')) {
			return;
		}

		$anchor = '<li id="nav-profile"';
		if ($guest) {
			// The signed-out header has no profile or navigation list.
			if (!preg_match('~<header\b[^>]*\bid="header"[^>]*>\s*<div\b[^>]*>\s*<a\b[^>]*\bnavbar-brand\b[^>]*>.*?</a>~is', $output, $brand)) {
				return;
			}

			$anchor = $brand[0];
		}

		$view = dirname(__DIR__, 2) . '/view/';
		$assets = '../extension/ocn_admin/admin/view/';

		if (!str_contains($output, $anchor) || !str_contains($output, '</head>') || !preg_match('~<base\s[^>]*>~i', $output, $base) ||
			!is_file($view . 'javascript/appearance.js') || !is_file($view . 'stylesheet/appearance.css')) {
			return;
		}

		$this->load->language('extension/ocn_admin/event/appearance', 'ocn_appearance');
		$label = fn(string $key): string => htmlspecialchars($this->language->get('ocn_appearance_' . $key), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$title = $label('title');

		$menu = '<li id="ocn-appearance" class="nav-item dropdown">';
		$menu .= '<button type="button" class="nav-link h-100 px-3" data-bs-toggle="dropdown" aria-expanded="false" aria-controls="ocn-appearance-options" aria-label="' . $title . '" title="' . $title . '">';
		$menu .= '<i class="fa-solid fa-circle-half-stroke fa-fw fs-5" aria-hidden="true"></i></button>';
		$menu .= '<div id="ocn-appearance-options" class="dropdown-menu dropdown-menu-end" role="group" aria-label="' . $title . '">';

		foreach (['system' => 'circle-half-stroke', 'light' => 'sun', 'dark' => 'moon'] as $mode => $icon) {
			$menu .= '<button type="button" class="dropdown-item d-flex align-items-center gap-2 py-3" data-appearance="' . $mode . '" aria-pressed="false">';
			$menu .= '<i class="fa-solid fa-' . $icon . ' fa-fw" aria-hidden="true"></i>' . $label($mode);
			$menu .= '<i class="fa-solid fa-check ms-auto invisible" aria-hidden="true"></i></button>';
		}

		$menu .= '</div></li>';

		// A synchronous script in the head selects the Bootstrap mode before the first paint.
		$style = '<link rel="stylesheet" href="' . $assets . 'stylesheet/appearance.css?v=' . filemtime($view . 'stylesheet/appearance.css') . '"/>';
		$script = '<script src="' . $assets . 'javascript/appearance.js?v=' . filemtime($view . 'javascript/appearance.js') . '"></script>';
		$replacement = $guest ? $anchor . '<ul class="nav navbar-nav ms-auto">' . $menu . '</ul>' : $menu . $anchor;
		$output = str_replace([$base[0], '</head>', $anchor], [$base[0] . $script, $style . '</head>', $replacement], $output);
	}
}
