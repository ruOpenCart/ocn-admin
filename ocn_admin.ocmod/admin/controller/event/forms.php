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

		$kind = $match[1];
		$id = (int)($this->request->get[$kind . '_id'] ?? 0);
		if ($id > 0 && $this->user->hasPermission('access', 'catalog/' . $kind)
			&& $this->user->hasPermission('access', 'extension/ocn_admin/other/admin')) {
			$this->load->model('setting/extension');
			foreach (['activity','trash','translate'] as $code) {
				if ($kind === 'category' && $code === 'activity') continue;
				$target = 'extension/ocn_' . $code . '/other/' . $code;
				if (!$this->user->hasPermission('access', $target)
					|| ($this->model_setting_extension->getExtensionByCode('other', $code)['extension'] ?? '') !== 'ocn_' . $code) continue;
				$args = $code === 'translate' ? 'q=' . $id . '&missing=0&store=' . max(0,(int)($this->request->get['filter_store_id'] ?? 0)) : 'entity_id=' . $id;
				$options['links']['OCN ' . ucfirst($code)] = html_entity_decode($this->url->link($target,
					'user_token=' . $this->session->data['user_token'] . '&kind=' . $kind . '&' . $args), ENT_QUOTES, 'UTF-8');
			}
		}
		$json = htmlspecialchars(json_encode($options, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES, 'UTF-8');
		$style = '<link rel="stylesheet" href="' . $assets . 'stylesheet/forms.css?v=' . filemtime($view . 'stylesheet/forms.css') . '">';
		$script = '<script defer data-ocn-forms="' . $json . '" src="' . $assets . 'javascript/forms.js?v=' . filemtime($view . 'javascript/forms.js') . '"></script>';
		$output = str_replace('</head>', $style . $script . '</head>', $output);
	}
}
