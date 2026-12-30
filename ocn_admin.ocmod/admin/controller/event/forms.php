<?php
namespace Opencart\Admin\Controller\Extension\OcnAdmin\Event;

class Forms extends \Opencart\System\Engine\Controller {
	public function index(string &$route, array &$data, string &$output): void {
		if (!$this->config->get('other_admin_status') || !$this->config->get('other_admin_forms')
			|| !preg_match('~^catalog/(product|category)_form$~D', $route, $match)
			|| str_contains($output, 'data-ocn-forms') || !str_contains($output, '</head>')) {
			return;
		}

		$view = dirname(__DIR__, 2) . '/view/';
		$assets = '../extension/ocn_admin/admin/view/';

		if (!is_file($view . 'javascript/forms.js') || !is_file($view . 'stylesheet/forms.css')) {
			return;
		}

		$this->load->language('extension/ocn_admin/event/forms', 'ocn_forms');
		$options = [
			'type' => $match[1],
			'revision' => $this->registry->get('ocn_edit_revision')->value ?? '',
			'user' => (int)$this->user->getId()
		];

		foreach (['continue', 'close', 'characters', 'errors', 'changed', 'failed', 'draft', 'restore', 'discard', 'draft_saved', 'draft_stale', 'draft_error'] as $key) {
			$options[$key] = $this->language->get('ocn_forms_' . $key);
		}

		$json = htmlspecialchars(json_encode($options, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES, 'UTF-8');
		$style = '<link rel="stylesheet" href="' . $assets . 'stylesheet/forms.css?v=' . filemtime($view . 'stylesheet/forms.css') . '">';
		$script = '<script defer data-ocn-forms="' . $json . '" src="' . $assets . 'javascript/forms.js?v=' . filemtime($view . 'javascript/forms.js') . '"></script>';
		$output = str_replace('</head>', $style . $script . '</head>', $output);
	}
}
