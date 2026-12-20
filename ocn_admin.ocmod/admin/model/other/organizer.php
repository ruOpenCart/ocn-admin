<?php
namespace Opencart\Admin\Model\Extension\OcnAdmin\Other;

use RuntimeException;

class Organizer extends \Opencart\System\Engine\Model {
	private const ROOT = DIR_IMAGE . 'catalog/';
	private const ARCHIVE = DIR_STORAGE . 'ocn_image_trash/';

	public function process(string $action, string $mode, string $path, string $destination, string $name, bool $translit, string $separator, string $ticket): array {
		$preview = $action === 'preview';
		$mode = $preview ? $mode : $action;
		$webp = $mode === 'webp';
		if (!in_array($mode, ['move', 'remove', 'webp'], true) || !preg_match('~^(?!/)[^\\\\:\x00-\x1f]+\.(?:png|jpe?g|webp|gif|ico|svg)$~iD', $path)
			|| ($mode === 'remove' && preg_match('/\.svg$/iD', $path))
			|| basename($path)[0] === '.' || in_array($path, ['cart.png', 'profile-pic.png', 'opencart-logo.png', 'opencart.ico'], true)) {
			throw new RuntimeException('error_used');
		}

		$this->load->model('extension/ocn_admin/other/files');
		$this->load->model('extension/ocn_admin/other/references');
		$files = $this->model_extension_ocn_admin_other_files;
		$source = self::ROOT . $path;
		$files->directory(str_contains($path, '/') ? substr($path, 0, strrpos($path, '/')) : '');
		if (!is_file($source) || is_link($source) || !is_readable($source)) {
			throw new RuntimeException('error_stale');
		}

		$next = '';
		$encoded = '';
		if ($mode === 'move') {
			$files->directory($destination);
			$this->load->model('extension/ocn_admin/other/media');
			$filename = $this->model_extension_ocn_admin_other_media->renamed($name, pathinfo($path, PATHINFO_EXTENSION), $translit, $separator);
			$next = ($destination !== '' ? $destination . '/' : '') . $filename;
		} elseif ($webp) {
			if (!preg_match('/\.(?:png|jpe?g)$/iD', $path) || str_contains(basename($path, '.' . pathinfo($path, PATHINFO_EXTENSION)), '.')) {
				throw new RuntimeException('error_unsupported');
			}
			$next = substr($path, 0, strrpos($path, '.')) . '.webp';
		}
		if ($next !== '') {
			if (mb_strlen('catalog/' . $next, 'UTF-8') > 255) {
				throw new RuntimeException('error_filename');
			}
			if (file_exists(self::ROOT . $next) || is_link(self::ROOT . $next)) {
				throw new RuntimeException('error_exists');
			}
		}

		$hash = hash_file('sha256', $source);
		if (!$hash) {
			throw new RuntimeException('error_stale');
		}
		$inspector = $this->model_extension_ocn_admin_other_references;
		if ($webp) {
			$this->load->model('extension/ocn_admin/other/media');
			$encoded = $this->model_extension_ocn_admin_other_media->encodeWebp($source);
		}
		$signature = static fn(array $ref): string => hash('sha256', serialize([$mode, $path, $next, $hash, hash('sha256', $encoded), $ref['references'], $ref['fingerprint']]));
		if ($preview) {
			$ref = $inspector->inspect([$path], $next, false, $webp)[$path] ?? null;
			if (!$ref) {
				throw new RuntimeException('error_scan');
			}
			$blocked = $ref['blocked'] || (!$next && $ref['references'] > 0);
			$ticket = '';
			if (!$blocked) {
				$ticket = bin2hex(random_bytes(24));
				$review = [$ticket, $signature($ref), time() + ($webp ? 1800 : 300), $this->user->getId()];
				if ($webp) {
					$queue = $this->session->data['ocn_webp_reviews'] ?? [];
					$queue[$ticket] = $review;
					$this->session->data['ocn_webp_reviews'] = array_slice($queue, -100, null, true);
				} else {
					$this->session->data['ocn_image_review'] = $review;
				}
			}
			return $this->image($path, $next) + ['blocked' => $blocked, 'references' => $ref['references'], 'ticket' => $ticket,
				'bytes' => filesize($source), 'new_bytes' => strlen($encoded)];
		}

		if ($webp) {
			$review = $this->session->data['ocn_webp_reviews'][$ticket] ?? [];
			unset($this->session->data['ocn_webp_reviews'][$ticket]);
		} else {
			$review = $this->session->data['ocn_image_review'] ?? [];
			unset($this->session->data['ocn_image_review']);
		}
		if (!$review || !hash_equals($review[0], $ticket) || $review[2] < time() || $review[3] !== $this->user->getId()) {
			throw new RuntimeException('error_stale');
		}

		$lock = @fopen(DIR_STORAGE . 'ocn_image.lock', 'c');
		if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
			throw new RuntimeException('error_busy');
		}
		try {
			// Publish a complete copy before changing links. Never overwrite a destination.
			$copy = $next ? self::ROOT . $next : $this->backupPath($path, $hash);
			$backup = '';
			$copyHash = $webp ? hash('sha256', $encoded) : $hash;
			try {
				if ($webp) {
					$backup = $this->backupPath($path, $hash);
					$this->copyExclusive($source, $backup, $hash);
					$this->load->model('extension/ocn_admin/other/trash');
					$this->model_extension_ocn_admin_other_trash->image(basename($backup));
					$out = @fopen($copy, 'xb');
					if (!$out) {
						throw new RuntimeException('error_exists');
					}
					$written = @fwrite($out, $encoded);
					fclose($out);
					if ($written !== strlen($encoded) || @hash_file('sha256', $copy) !== $copyHash) {
						@unlink($copy);
						throw new RuntimeException('error_write');
					}
				} else {
					$this->copyExclusive($source, $copy, $hash);
					if (!$next) {
						$this->load->model('extension/ocn_admin/other/trash');
						$this->model_extension_ocn_admin_other_trash->image(basename($copy));
					}
				}
			} catch (\Throwable $e) {
				if ($backup) {
					@unlink($backup);
					@unlink($backup . '.json');
				}
				if (!$next) {
					if (@hash_file('sha256', $copy) === $hash) {
						@unlink($copy);
					}
					@unlink($copy . '.json');
				}
				throw $e;
			}
			$committing = false;
			try {
				$this->db->query('START TRANSACTION');
				$ref = $inspector->inspect([$path], $next, true, $webp)[$path] ?? null;
				if (!$ref || $ref['blocked'] || (!$next && $ref['references'])) {
					throw new RuntimeException('error_used');
				}
				if ($signature($ref) !== $review[1] || is_link($source) || @hash_file('sha256', $source) !== $hash) {
					throw new RuntimeException('error_stale');
				}
				$committing = true;
				$this->db->query('COMMIT');
			} catch (\Throwable $e) {
				$this->db->query('ROLLBACK');
				// If COMMIT failed on the wire the database outcome is unknown. Preserve both copies.
				if (!$committing && @hash_file('sha256', $copy) === $copyHash) {
					@unlink($copy);
					if ($backup) {
						@unlink($backup);
						@unlink($backup . '.json');
					}
					if (!$next) {
						@unlink($copy . '.json');
					}
				}
				throw $e;
			}

			$removed = @hash_file('sha256', $source) === $hash && @unlink($source);
			if (!$removed && !$next) {
				throw new RuntimeException('error_write');
			}
			if ($next) {
				foreach (['product', 'category', 'manufacturer', 'banner', 'information', 'article', 'topic'] as $key) {
					$this->cache->delete($key);
				}
			}
			return $this->image($path, $next, true) + ['success' => $this->language->get($removed ? 'fm_success' : 'fm_copy_left')];
		} catch (RuntimeException $e) {
			throw $e;
		} catch (\Throwable $e) {
			throw new RuntimeException('error_move');
		} finally {
			flock($lock, LOCK_UN);
			fclose($lock);
		}
	}

	private function image(string $path, string $next, bool $done = false): array {
		$file = $done ? $next : $path;
		$url = $file ? HTTP_CATALOG . 'image/catalog/' . implode('/', array_map('rawurlencode', explode('/', $file))) : '';
		return ['path' => $path, 'new_path' => $next, 'href' => $url, 'thumb' => $url];
	}

	private function backupPath(string $path, string $hash): string {
		if (!is_dir(self::ARCHIVE) && !@mkdir(self::ARCHIVE, 0700)) {
			throw new RuntimeException('error_write');
		}
		$copy = self::ARCHIVE . date('Ymd-His') . '-' . bin2hex(random_bytes(16)) . '.bin';
		$json = json_encode(['path' => $path, 'sha256' => $hash], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		if (!$json || @file_put_contents($copy . '.json', $json, LOCK_EX) !== strlen($json)) {
			throw new RuntimeException('error_write');
		}
		return $copy;
	}

	private function copyExclusive(string $source, string $target, string $hash): void {
		$in = @fopen($source, 'rb');
		$out = $in ? @fopen($target, 'xb') : false;
		if (!$out) {
			throw new RuntimeException('error_write');
		}
		try {
			$size = @stream_copy_to_stream($in, $out);
		} finally {
			fclose($out);
			fclose($in);
		}
		if (!$size || @hash_file('sha256', $target) !== $hash) {
			@unlink($target);
			throw new RuntimeException('error_write');
		}
	}
}
