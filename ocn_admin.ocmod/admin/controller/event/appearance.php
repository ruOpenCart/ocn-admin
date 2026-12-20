<?php
namespace Opencart\Admin\Controller\Extension\OcnAdmin\Event;

class Appearance extends \Opencart\System\Engine\Controller {
	public function index(string &$route, array &$data, string &$output): void {
		if (!$this->config->get('other_admin_status') || empty($data['logged']) || str_contains($output, 'id="ocn-appearance"')) {
			return;
		}

		$profile = '<li id="nav-profile"';
		$view = dirname(__DIR__, 2) . '/view/';
		$assets = '../extension/ocn_admin/admin/view/';

		if (!str_contains($output, $profile) || !str_contains($output, '</head>') || !preg_match('~<base\s[^>]*>~i', $output, $base) ||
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
		$output = str_replace([$base[0], '</head>', $profile], [$base[0] . $script, $style . '</head>', $menu . $profile], $output);
	}
}
