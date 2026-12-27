<?php
namespace Opencart\Admin\Model\Extension\OcnAdmin;

use Opencart\System\Library\ReIndex;

class ServicePerformance extends \Opencart\System\Engine\Model {
	private const FLAGS = ['catalog' => 're_catalog_fast', 'sessions' => 're_skip_empty_sessions'];
	private const THUMBNAIL = 'other_admin_thumbnail';

	private function quality(mixed $value): bool {
		return is_string($value) && preg_match('/^(?:[1-9][0-9]?|100)$/D', $value);
	}

	public function thumbnail(): array {
		$format = $this->config->get('other_admin_thumbnail_format');
		$quality = $this->config->get('other_admin_thumbnail_quality');
		$gd = function_exists('imagetypes') ? imagetypes() : 0;
		return [
			'ready' => defined('OCN_RE_VERSION') && is_file(DIR_SYSTEM . 'library/re_thumbnail.php'),
			'enabled' => (bool)$this->config->get('other_admin_status'),
			'format' => in_array($format, ['webp', 'avif'], true) ? $format : 'original',
			'quality' => $this->quality($quality) ? $quality : '80',
			'codecs' => [
				'webp' => defined('IMG_WEBP') && ($gd & IMG_WEBP) && function_exists('imagewebp') && function_exists('imagecreatefromwebp'),
				'avif' => defined('IMG_AVIF') && ($gd & IMG_AVIF) && function_exists('imageavif') && function_exists('imagecreatefromavif')
			]
		];
	}

	private function saveThumbnail(array $post): void {
		$current = $this->thumbnail();
		$format = $post['thumbnail_format'] ?? null;
		$quality = $post['thumbnail_quality'] ?? null;
		if (!$current['ready'] || !is_string($format) || ($format !== 'original' && empty($current['codecs'][$format]))
				|| !$this->quality($quality)) {
			throw new \RuntimeException('perf_thumbnail_invalid');
		}

		// The general Admin form and settings history must not override this separate permission scope.
		$this->load->model('setting/setting');
		$this->db->query('START TRANSACTION');
		try {
			$rows = $this->db->query("SELECT `key`, value FROM `" . DB_PREFIX . "setting` WHERE store_id=0 AND code='other_admin_thumbnail' FOR UPDATE")->rows;
			$actual = array_column($rows, 'value', 'key');
			$state = ($actual['other_admin_thumbnail_format'] ?? 'original') . ':' . ($actual['other_admin_thumbnail_quality'] ?? '80');
			if (($post['state'] ?? null) !== $state) throw new \RuntimeException('perf_stale');
			$this->model_setting_setting->editSetting(self::THUMBNAIL, [
				'other_admin_thumbnail_format' => $format, 'other_admin_thumbnail_quality' => $quality
			], 0);
			$this->db->query('COMMIT');
		} catch (\Throwable $e) {
			$this->db->query('ROLLBACK');
			throw $e;
		}
	}

	private function flag(string $key, bool $lock = false): string {
		$sql = "SELECT store_id, code, value, serialized FROM " . DB_PREFIX . "setting WHERE `key`='$key'";
		$rows = $this->db->query($sql . ($lock ? ' FOR UPDATE' : ''))->rows;
		if (!$rows) return 'on';
		if (count($rows) !== 1 || $rows[0]['code'] !== 're_performance' || (int)$rows[0]['store_id']
				|| $rows[0]['serialized'] || (string)$rows[0]['value'] !== '0') return 'conflict';
		return 'off';
	}

	public function states(): array {
		$states = ['index' => (new ReIndex($this->db, DB_PREFIX))->state()];
		foreach (self::FLAGS as $id => $key) $states[$id] = $this->flag($key);
		return $states;
	}

	public function change(array $post): void {
		$id = $post['target'] ?? null;
		if ($id === 'thumbnail') {
			$this->saveThumbnail($post);
			return;
		}
		$from = $post['state'] ?? null;
		if ($id === 'index' && in_array($from, ['managed', 'missing'], true)) {
			$index = new ReIndex($this->db, DB_PREFIX);
			if ($index->state() !== $from) throw new \RuntimeException('perf_stale');
			$result = $index->set($from === 'missing');
			if (!in_array($result, $from === 'missing' ? ['managed'] : ['missing', 'external'], true)) {
				throw new \RuntimeException('perf_stale');
			}
			return;
		}
		if (!is_string($id) || !isset(self::FLAGS[$id]) || !in_array($from, ['on','off'], true)) {
			throw new \RuntimeException('permission');
		}
		$key = self::FLAGS[$id];
		$table = DB_PREFIX . 'setting';
		$this->db->query('START TRANSACTION');
		try {
			if ($this->flag($key, true) !== $from) throw new \RuntimeException('perf_stale');
			if ($from === 'on') {
				$this->db->query("INSERT INTO $table SET store_id=0, code='re_performance', `key`='$key', value='0', serialized=0");
			} else {
				$this->db->query("DELETE FROM $table WHERE store_id=0 AND code='re_performance' AND `key`='$key' AND value='0' AND serialized=0");
			}
			if ($this->flag($key, true) !== ($from === 'on' ? 'off' : 'on')) throw new \RuntimeException('perf_stale');
			$this->db->query('COMMIT');
		} catch (\Throwable $e) {
			$this->db->query('ROLLBACK');
			throw $e;
		}
	}
}
