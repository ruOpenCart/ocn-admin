<?php
namespace Opencart\Admin\Controller\Extension\OcnAdmin\Event;

use OcnAdmin\ServerInfo;

require_once dirname(__DIR__, 3) . '/system/library/server_info.php';

class Health extends \Opencart\System\Engine\Controller {
	private const ROUTE = 'extension/ocn_admin/event/health';

	public function footer(string &$route, array &$data): void {
		if (!empty($data['text_version']) && $this->config->get('other_admin_status') && $this->config->get('other_admin_health')
			&& $this->user->hasPermission('access', 'setting/setting') && $this->user->hasPermission('modify', 'setting/setting')) {
			$data['text_version'] .= ' · PHP ' . PHP_VERSION;

			if (($this->request->get['route'] ?? '') === 'catalog/information.form' && $this->user->hasPermission('access', 'catalog/information')) {
				$version = filemtime(dirname(__DIR__, 2) . '/view/javascript/health.js');
				$data['text_version'] .= '<script defer src="../extension/ocn_admin/admin/view/javascript/health.js?v=' . $version . '"></script>';
			}
		}
	}

	public function index(string &$route, array &$data, string &$output): void {
		if ($route !== 'common/dashboard' || !$this->config->get('other_admin_status') || !$this->config->get('other_admin_health')
			|| !$this->user->hasPermission('access', 'setting/setting') || !$this->user->hasPermission('modify', 'setting/setting')
			|| str_contains($output, 'id="ocn-health"')) {
			return;
		}

		// Insert after the page header, independent of the number of dashboard rows.
		if (!preg_match('~</ol>\s*</div>\s*</div>\s*<div class="container-fluid">~', $output, $match, PREG_OFFSET_CAPTURE)) {
			return;
		}

		$this->load->language(self::ROUTE, 'ocn_health');
		$panel = $this->load->view(self::ROUTE, $this->report());
		$view = dirname(__DIR__, 2) . '/view/';
		$assets = '../extension/ocn_admin/admin/view/';
		$css = '<link rel="stylesheet" href="' . $assets . 'stylesheet/health.css?v=' . filemtime($view . 'stylesheet/health.css') . '"/>';
		$js = '<script defer src="' . $assets . 'javascript/health.js?v=' . filemtime($view . 'javascript/health.js') . '"></script>';
		$output = substr_replace($output, $panel, $match[0][1] + strlen($match[0][0]), 0);
		$output = str_replace('</head>', $css . $js . '</head>', $output);
	}

	private function text(string $key): string {
		return $this->language->get('ocn_health_' . $key);
	}

	// CKEditor may leave empty paragraphs, non-breaking spaces and invisible formatting marks.
	private function visible(string $html): string {
		$html = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$html = preg_replace('~<(script|style|template)\b[^>]*>.*?</\1\s*>~is', '', $html);
		$text = html_entity_decode(strip_tags((string)$html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

		return trim((string)preg_replace('/[\s\p{Z}\p{Cf}]+/u', ' ', $text));
	}

	private function consents(): array {
		$types = ['account', 'checkout', 'cookie'];
		$defaults = ['config_language_catalog' => $this->config->get('config_language_catalog')];

		foreach ($types as $type) {
			$key = 'config_' . $type . '_id';
			$defaults[$key] = $this->config->get($key);
		}

		foreach (['other_privacy_status', 'other_privacy_consent_status', 'other_privacy_consent_information_id'] as $key) {
			$defaults[$key] = $this->config->get($key);
		}

		// The storefront inherits store 0 settings unless a store explicitly overrides them, including with zero.
		$stores = [0 => ['name' => $this->config->get('config_name')] + $defaults];
		$stores[0]['module_quick_order_information_id'] = $this->config->get('module_quick_order_information_id');
		$stores[0]['module_quick_order_status'] = $this->config->get('module_quick_order_status');
		$rows = $this->db->query("SELECT s.store_id, s.name, c.`key`, c.value FROM `" . DB_PREFIX . "store` s
			LEFT JOIN `" . DB_PREFIX . "setting` c ON c.store_id = s.store_id
			AND c.`key` IN ('config_account_id','config_checkout_id','config_cookie_id','config_language_catalog',
				'other_privacy_status','other_privacy_consent_status','other_privacy_consent_information_id',
				'module_quick_order_status','module_quick_order_information_id')
			ORDER BY s.store_id")->rows;
		foreach ($rows as $row) {
			$store = (int)$row['store_id'];
			$stores[$store] ??= ['name' => $row['name']] + $defaults;
			if ($row['key'] !== null) {
				$stores[$store][$row['key']] = $row['value'];
			}
		}

		// Quick Order reads store-specific settings, falling back to the active Privacy policy.
		$types[] = 'quick';
		foreach ($stores as $store => $settings) {
			$policy = $settings['other_privacy_status'] && $settings['other_privacy_consent_status']
				? (int)$settings['other_privacy_consent_information_id'] : 0;
			$stores[$store]['config_quick_id'] = !empty($settings['module_quick_order_status'])
				? ((int)($settings['module_quick_order_information_id'] ?? 0) ?: $policy) : 0;
		}

		$ids = [];
		foreach ($stores as $settings) {
			foreach ($types as $type) {
				$value = $settings['config_' . $type . '_id'];
				// The checkout controller tests the raw value before casting to an article ID.
				if ($value) {
					$ids[(int)$value] = (int)$value;
				}
			}
		}
		$rows = [];
		$checked = 0;
		$blocked = 0;
		if (!$ids) {
			return compact('rows', 'checked', 'blocked');
		}

		$list = implode(',', $ids);
		$assigned = [];
		foreach ($this->db->query("SELECT information_id, store_id FROM `" . DB_PREFIX . "information_to_store` WHERE information_id IN ($list)")->rows as $row) {
			$assigned[$row['information_id']][$row['store_id']] = true;
		}

		// Query only the selected documents. Keep disabled source translations for comparison.
		$articles = [];
		$languages = [];
		$translations = $this->db->query("SELECT l.language_id, l.code, l.status AS active, i.information_id, i.status, d.title, d.description
			FROM `" . DB_PREFIX . "language` l
			LEFT JOIN `" . DB_PREFIX . "information` i ON i.information_id IN ($list)
			LEFT JOIN `" . DB_PREFIX . "information_description` d ON d.information_id = i.information_id AND d.language_id = l.language_id
			ORDER BY l.sort_order, l.language_id")->rows;
		foreach ($translations as $row) {
			$code = $row['code'];
			if ($row['active']) {
				$languages[$code] = (int)$row['language_id'];
			}
			if ($row['information_id'] !== null) {
				$id = (int)$row['information_id'];
				$articles[$id]['enabled'] = (bool)$row['status'];
				if ($row['title'] !== null) {
					$articles[$id]['texts'][$code] = [$this->visible($row['title']), $this->visible($row['description'])];
				}
			}
		}

		if (!$languages) {
			throw new \RuntimeException('No active storefront language');
		}

		foreach ($stores as $store => $settings) {
			$source = $settings['config_language_catalog'];
			foreach ($types as $type) {
				$value = $settings['config_' . $type . '_id'];
				if (!$value) {
					continue;
				}
				$id = (int)$value;
				$article = $articles[$id] ?? null;
				foreach ($languages as $language => $language_id) {
					$checked++;
					$text = $article['texts'][$language] ?? null;
					$issue = match (true) {
						!$article => 'missing',
						!$article['enabled'] => 'disabled',
						!isset($assigned[$id][$store]) => 'unassigned',
						!$text => 'translation',
						$text[0] === '' => 'title',
						$text[1] === '' => 'body',
						$language !== $source && $text[1] === ($article['texts'][$source][1] ?? null) => 'copy',
						default => ''
					};
					if (!$issue) {
						continue;
					}

					// OpenCart checks config_checkout_id even when the payment form cannot show the checkbox.
					$stops = $type === 'checkout' && in_array($issue, ['missing', 'disabled', 'unassigned', 'translation'], true);
					$blocked += (int)$stops;
					$args = ['user_token' => $this->session->data['user_token']];
					$url = '';
					if ($article) {
						$url = $this->url->link('catalog/information.form', $args + ['information_id' => $id], true) . '#language-' . $language_id;
					} elseif (!$store || $this->user->hasPermission('access', 'setting/store')) {
						$url = $store ? $this->url->link('setting/store.form', $args + ['store_id' => $store], true) : $this->url->link('setting/setting', $args, true);
					}
					$rows[] = compact('type', 'store', 'language', 'issue', 'url', 'stops') + [
						'name' => html_entity_decode((string)$settings['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
						'label' => $this->text('consent_' . $type) . ' #' . $id,
						'reason' => $this->text('consent_' . $issue),
						'action' => $this->text($article ? 'consent_open' : 'settings')
					];
				}
			}
		}
		return compact('rows', 'checked', 'blocked');
	}

	private function report(): array {
		$groups = [];
		$warnings = 0;
		$add = function (string $group, string $label, string $value, bool $warning = false) use (&$groups, &$warnings): void {
			$groups[$this->text($group)][] = compact('label', 'value', 'warning');
			$warnings += (int)$warning;
		};

		$version = VERSION;
		if (defined('OCN_RE_VERSION')) {
			$version .= ' · Russian Edition ' . (str_starts_with(OCN_RE_VERSION, VERSION . '.') ? substr(OCN_RE_VERSION, strlen(VERSION) + 1) : OCN_RE_VERSION);
		}
		$database = $this->text('unknown');
		$shared = ServerInfo::active($this->config);
		$sharedAccess = $shared && $this->user->hasPermission('access', ServerInfo::ROUTE);
		$snapshot = $sharedAccess ? ServerInfo::snapshot($this->db) : null;
		$php = $snapshot['php'] ?? null;
		if ($shared) {
			$database = $snapshot['database']['version'] ?? $database;
		}
		$cron = $this->text('unknown');
		$late = true;
		// The core updates date_modified before calling a job. It does not record success.
		try {
			$databaseField = $shared ? '' : 'VERSION() AS db_version, ';
			$row = $this->db->query("SELECT " . $databaseField . "COUNT(*) AS active_jobs, MAX(date_modified) AS last_update,
				SUM(CASE WHEN cycle = 'day' AND date_modified < DATE_SUB(NOW(), INTERVAL 2 DAY) THEN 1 ELSE 0 END) AS late_daily
				FROM `" . DB_PREFIX . "cron` WHERE status = 1")->row;
			$raw = $row['db_version'] ?? '';
			if (preg_match('/^(?:5\.5\.5-)?(\d+\.\d+(?:\.\d+)?)/', $raw, $number)) {
				$database = (stripos($raw, 'mariadb') !== false ? 'MariaDB ' : 'MySQL ') . $number[1];
			}
			$cron = sprintf($this->text('active'), (int)$row['active_jobs']);
			$late = (int)$row['late_daily'] > 0;
			if ($row['last_update']) {
				$add('services', $this->text('last_update'), (string)$row['last_update']);
			}
			if ($late) {
				$cron .= ' · ' . sprintf($this->text('late'), (int)$row['late_daily']);
			}
		} catch (\Throwable $e) {
			// A failed diagnostic must not prevent access to the dashboard.
		}
		$add('services', 'Cron', $cron, $late);

		$engine = $this->config->get('config_mail_engine');
		$mail = match ($engine) {
			'smtp' => trim((string)$this->config->get('config_mail_smtp_hostname')) !== '' && (int)$this->config->get('config_mail_smtp_port') > 0 ? 'SMTP' : '',
			'mail' => function_exists('mail') ? 'PHP mail()' : '',
			default => ''
		};
		$add('services', $this->text('mail'), $mail ?: $this->text('mail_check'), !$mail);
		$cache = (string)$this->config->get('cache_engine');
		$add('services', $this->text('cache'), $cache . ' · ' . (int)$this->config->get('cache_expire') . ' ' . $this->text('seconds'));

		$https = !empty($this->request->server['HTTPS']);
		$add('checks', $this->text('connection'), $https ? 'HTTPS' : 'HTTP', !$https);
		$install = is_dir(DIR_OPENCART . 'install/');
		$add('checks', 'install/', $this->text($install ? 'remove' : 'absent'), $install);
		$display = $shared ? ($php['display_errors'] ?? null) : !in_array(strtolower((string)ini_get('display_errors')), ['', 'off', '0', 'false', 'no'], true);
		$add('checks', 'display_errors', $this->text($display === null ? 'unknown' : ($display ? 'on' : 'off')), $display === true);
		$errors = (bool)$this->config->get('config_error_display');
		$add('checks', $this->text('errors'), $this->text($errors ? 'on' : 'off'), $errors);

		$failed = [];
		foreach (['cache' => DIR_CACHE, 'logs' => DIR_LOGS, 'image' => DIR_IMAGE, 'upload' => DIR_UPLOAD, 'download' => DIR_DOWNLOAD, 'extension' => DIR_EXTENSION] as $label => $path) {
			if (!is_dir($path) || !is_writable($path)) {
				$failed[] = $label;
			}
		}
		$add('checks', $this->text('write'), $failed ? $this->text('unwritable') . ' ' . implode(', ', $failed) : $this->text('available'), (bool)$failed);
		$logging = (bool)$this->config->get('config_error_log');
		$add('checks', $this->text('logging'), $this->text($logging ? 'on' : 'off'), !$logging);
		foreach (['errors_log' => $this->config->get('config_error_filename') ?: 'error.log', 'OCMOD' => 'ocmod.log'] as $key => $file) {
			$path = DIR_LOGS . $file;
			$safe = preg_match('/^[\w.-]+\.log$/D', $file) && !is_link($path);
			$size = $safe && is_file($path) ? @filesize($path) : false;
			$value = $size === false ? $this->text('absent') : $size . ' ' . $this->text('bytes');
			$add('services', $key === 'OCMOD' ? 'ocmod.log' : $this->text($key), $safe ? $value : $this->text('unknown'), !$safe || $size >= 10485760);
		}

		$add('server', 'OpenCart', VERSION);
		if (defined('OCN_RE_VERSION')) {
			$add('server', 'Russian Edition', OCN_RE_VERSION);
		}
		$phpVersion = $shared ? ($php['version'] ?? $this->text('unknown')) : PHP_VERSION;
		$add('server', 'PHP', $phpVersion, !$shared && PHP_VERSION_ID < 80100);
		$add('server', $this->text('database'), $database);
		foreach (['memory_limit', 'upload_max_filesize', 'post_max_size', 'max_input_vars', 'max_execution_time'] as $key) {
			$value = $shared ? ($php[$key] ?? null) : ini_get($key);
			$add('server', $key, $value === null ? $this->text('unknown') : (string)$value);
		}
		$modules = ['curl', 'gd', 'openssl', 'zlib', 'zip', 'iconv', 'mbstring', 'dom'];
		$loaded = $shared ? array_keys(array_filter($php['extensions'] ?? [])) : get_loaded_extensions();
		$missing = array_diff($modules, $loaded);
		$unknown = $shared && $php === null;
		$add('server', $this->text('modules'), $unknown ? $this->text('unknown') : ($missing ? $this->text('missing') . ' ' . implode(', ', $missing) : implode(', ', $modules)), !$unknown && (bool)$missing);

		$consents = [];
		if ($this->user->hasPermission('access', 'catalog/information')) {
			try {
				$consents = $this->consents();
				$warnings += count($consents['rows']);
				$consents['summary'] = $consents['checked'] ? sprintf($this->text('consent_checked'), $consents['checked'], count($consents['rows'])) : $this->text('consent_none');
			} catch (\Throwable $e) {
				$warnings++;
				$consents = ['rows' => [], 'blocked' => 0, 'summary' => $this->text('consent_failed')];
			}
			$consents['title'] = $this->text('consents');
			$consents['alert'] = $this->text('consent_alert');
		}

		$links = [];
		if ($sharedAccess) {
			$links['OCN Server Info'] = $this->url->link(ServerInfo::ROUTE, ['user_token' => $this->session->data['user_token']], true);
		}
		foreach (['settings' => 'setting/setting', 'tasks' => 'marketplace/cron', 'logs' => 'tool/log'] as $key => $target) {
			if ($this->user->hasPermission('access', $target)) {
				$links[$this->text($key)] = $this->url->link($target, ['user_token' => $this->session->data['user_token']], true);
			}
		}
		return [
			'title' => $this->text('title'),
			'summary' => $warnings ? sprintf($this->text('warnings'), $warnings) : $this->text('ok'),
			'warnings' => $warnings,
			'version' => $version,
			'php' => $phpVersion,
			'database' => $database,
			'groups' => $groups,
			'consents' => $consents,
			'links' => $links,
			'note' => $this->text('note')
		];
	}
}
