<?php
namespace Opencart\Admin\Controller\Extension\OcnAdmin\Event;

class Catalog extends \Opencart\System\Engine\Controller {
	/** Runs after both the initial and AJAX-rendered catalog views. */
	public function index(string &$route, array &$data, string &$output): void {
		if (!$this->config->get('other_admin_status') || !preg_match('~^catalog/(product|category)_(list|form)$~D', $route, $match)) {
			return;
		}

		$type = $match[1];
		$key = $type . '_id';
		$form = $match[2] === 'form';
		$id = (int)($data[$key] ?? 0);

		if ($form) {
			// A new variant can have a master and descriptions but no page of its own.
			if (!$id) {
				return;
			}

			if ($this->config->get('other_admin_titles')) {
				$this->addTitle($data[$type . '_description'] ?? [], $output);
			}
		}

		if (!$this->config->get('other_admin_links') || str_contains($output, 'data-ocn-storefront')) {
			return;
		}

		$rows = $data[$type === 'product' ? 'products' : 'categories'] ?? [];
		$this->load->model('extension/ocn_admin/catalog');
		$links = $this->model_extension_ocn_admin_catalog->getLinks($type, $form ? [$id] : array_column($rows, $key));

		if (!$links) {
			return;
		}

		$this->load->language('extension/ocn_admin/event/catalog', 'ocn_catalog');

		if ($form) {
			$save = '<button type="submit" form="form-' . $type . '"';
			$output = str_replace($save, $this->button($links[$id], true) . ' ' . $save, $output);
			return;
		}

		// Match the edit link, never the row number. Keep the variant split button intact.
		$buttons = [];

		foreach ($rows as $row) {
			if (isset($row['edit'], $links[$row[$key]])) {
				$buttons[$row['edit']] = $this->button($links[$row[$key]], false);
			}
		}

		$pattern = '~<td class="text-end">(\s*(?:<div class="btn-group">\s*)?<a href="([^"]+)")~';
		$output = preg_replace_callback($pattern, static function (array $m) use ($buttons): string {
			return isset($buttons[$m[2]]) ? '<td class="text-end text-nowrap">' . $buttons[$m[2]] . ' ' . $m[1] : $m[0];
		}, $output) ?? $output;
	}

	private function addTitle(array $descriptions, string &$output): void {
		$description = $descriptions[(int)$this->config->get('config_language_id')] ?? reset($descriptions);
		$name = trim((string)($description['name'] ?? ''));

		if ($name === '' || str_contains($output, 'data-ocn-item-name')) {
			return;
		}

		$name = htmlspecialchars(html_entity_decode($name, ENT_QUOTES, 'UTF-8'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$pattern = '~(<div class="card-header"><i class="fa-solid fa-pencil"></i>[^<]*)(</div>)~';
		$output = preg_replace_callback($pattern, static fn(array $m): string =>
			$m[1] . ' — <strong class="text-break" data-ocn-item-name>' . $name . '</strong>' . $m[2], $output, 1) ?? $output;
		$output = preg_replace_callback('~<title>([^<]*)</title>~', static fn(array $m): string =>
			'<title>' . $name . ' — ' . $m[1] . '</title>', $output, 1) ?? $output;
	}

	private function button(string $url, bool $form): string {
		$label = $this->language->get('ocn_catalog_text_storefront');
		$text = $form ? '<span class="d-none d-md-inline ms-1">' . $this->language->get('ocn_catalog_button_storefront') . '</span>' : '';

		return '<a class="btn btn-outline-primary" data-ocn-storefront href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8')
			. '" target="_blank" rel="noopener noreferrer" data-bs-toggle="tooltip" title="' . $label . '" aria-label="' . $label . '">'
			. '<i class="fa-solid fa-eye" aria-hidden="true"></i>' . $text . '</a>';
	}
}
