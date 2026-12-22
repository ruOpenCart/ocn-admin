<?php
namespace Opencart\Admin\Model\Extension\OcnAdmin;

use Opencart\Admin\Model\Extension\OcnAdmin\Other\References;
use RuntimeException;

class DemoImages extends \Opencart\System\Engine\Model {
	private const CONFLICT = 'service_demo_conflict';

	/** Only the release manifest supplies names and hashes. Never enumerate the merchant's files. */
	public function inspect(array $manifest, array $removed, bool $lock = false): array {
		$rows = $eligible = [];
		foreach ($manifest as $path => $hash) {
			$reason = 'unsafe';
			if ($this->valid($path, $hash)) {
				$file = $this->live($path);
				clearstatcache(true);
				if (!file_exists($file) && !is_link($file)) {
					$reason = 'missing';
				} elseif ($this->regular($file)) {
					$reason = hash_file('sha256', $file) === $hash ? '' : 'edited';
				}
			}
			$rows[$path] = ['id' => $path, 'name' => $path, 'reason' => $reason];
			if (!$reason) {
				$eligible[] = $path;
			}
		}
		if ($eligible) {
			try {
				$links = (new References($this->registry))->demoReferences($eligible, $removed, $lock);
				foreach ($links as $path => $_) {
					$rows[$path]['reason'] = 'linked';
				}
			} catch (\Throwable $e) {
				// Unknown references, including databases over the scan budget, block removal.
				foreach ($eligible as $path) {
					$rows[$path]['reason'] = 'unsafe';
				}
			}
		}
		return array_values($rows);
	}

	public function move(array $files, string $batch): void {
		$this->transfer($files, $batch, false);
	}

	public function restore(array $files, string $batch): void {
		$this->transfer($files, $batch, true);
	}

	/** A process can die between a file move and the database commit. Keep a durable intent. */
	private function marker(): string {
		return rtrim(str_replace('\\', '/', DIR_STORAGE), '/') . '/ocn_demo_images/' . hash('sha256', DB_DATABASE . '/' . DB_PREFIX) . '.pending';
	}

	public function pending(): ?array {
		$path = $this->marker();
		if (!is_file($path)) return null;
		if (!$this->regular($path)) throw new RuntimeException(self::CONFLICT);
		$json = file_get_contents($path);
		$data = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
		if (!preg_match('/^[a-f0-9]{32}$/D', $data['batch'] ?? '') || empty($data['files'])) throw new RuntimeException(self::CONFLICT);
		$data['revision'] = hash('sha256', $json);
		return $data;
	}

	public function finish(): void {
		if (is_file($this->marker()) && !@unlink($this->marker())) throw new RuntimeException(self::CONFLICT);
	}

	public function guarded(array $files, string $batch, bool $restore): void {
		$this->transfer($files, $batch, $restore, true);
	}

	/** Reconcile only still-missing destinations. Never replace a file at either end. */
	public function reconcile(array $intent, bool $archived): void {
		$batch = $intent['batch'];
		$pending = [];
		foreach ($intent['files'] as $path=>$hash) {
			if (!$this->valid($path, $hash)) throw new RuntimeException(self::CONFLICT);
			$copy = dirname($this->marker()) . '/' . hash('sha256', $batch . ':' . $path) . '.bin';
			$file = $this->live($path);
			$target = $archived ? $copy : $file;
			if (!file_exists($target)) {
				$pending[$path] = $hash;
			} elseif (!$this->regular($target) || hash_file('sha256', $target) !== $hash || file_exists($archived ? $file : $copy)) {
				throw new RuntimeException(self::CONFLICT);
			}
		}
		$this->transfer($pending, $batch, !$archived);
		$this->finish();
	}

	private function valid(mixed $path, mixed $hash): bool {
		return is_string($path) && is_string($hash) && preg_match('~^[a-f0-9]{64}$~D', $hash)
			&& preg_match('~^catalog/demo/(?:[a-z0-9_-]+/)*[a-z0-9_-]+\.(?:png|jpe?g|gif|webp)$~iD', $path)
			&& str_starts_with($path, 'catalog/demo/');
	}

	private function live(string $path): string {
		return rtrim(str_replace('\\', '/', DIR_IMAGE), '/') . '/' . $path;
	}

	private function local(string $path): bool {
		clearstatcache(true);
		$real = realpath($path);
		return $real !== false && !is_link($path) && str_replace('\\', '/', $real) === $path;
	}

	private function regular(string $file): bool {
		return $this->local($file) && is_file($file) && is_readable($file) && (@lstat($file)['nlink'] ?? 0) === 1;
	}

	private function check(string $source, string $target, string $hash): void {
		if (!$this->regular($source) || !is_writable(dirname($source)) || !$this->local(dirname($target))
			|| !is_writable(dirname($target)) || is_link($target) || file_exists($target) || hash_file('sha256', $source) !== $hash) {
			throw new RuntimeException(self::CONFLICT);
		}
	}

	private function transfer(array $files, string $batch, bool $restore, bool $guard = false): void {
		if (!$files) {
			return;
		}
		$storage = rtrim(str_replace('\\', '/', DIR_STORAGE), '/');
		$archive = $storage . '/ocn_demo_images';
		if (!preg_match('~^[a-f0-9]{32}$~D', $batch) || !$this->local($storage)
			|| (!$restore && !is_dir($archive) && !@mkdir($archive, 0700) && !is_dir($archive))
			|| !$this->local($archive) || !is_dir($archive)) {
			throw new RuntimeException(self::CONFLICT);
		}

		$plan = $done = [];
		foreach ($files as $path => $hash) {
			if (!$this->valid($path, $hash)) {
				throw new RuntimeException(self::CONFLICT);
			}
			$file = $this->live($path);
			$copy = $archive . '/' . hash('sha256', $batch . ':' . $path) . '.bin';
			[$source, $target] = $restore ? [$copy, $file] : [$file, $copy];
			$this->check($source, $target, $hash);
			$plan[] = [$source, $target, $hash];
		}
		if ($guard) {
			$marker = $this->marker();
			$json = json_encode(compact('batch','files'), JSON_THROW_ON_ERROR);
			$stream = @fopen($marker, 'xb');
			if (!$stream) throw new RuntimeException(self::CONFLICT);
			$written = fwrite($stream, $json) === strlen($json) && fflush($stream) && fsync($stream);
			fclose($stream);
			if (!$written) {
				$this->finish();
				throw new RuntimeException(self::CONFLICT);
			}
		}
		try {
			foreach ($plan as [$source, $target, $hash]) {
				$this->relocate($source, $target, $hash);
				$done[] = [$target, $source, $hash];
			}
		} catch (\Throwable $error) {
			foreach (array_reverse($done) as $entry) {
				try {
					$this->relocate(...$entry);
				} catch (\Throwable $failure) {
					$this->log->write('OCN demo image compensation failed for batch ' . $batch);
				}
			}
			throw new RuntimeException(self::CONFLICT);
		}
	}

	/** Storage may be on a different volume. Exclusive creation cannot overwrite a concurrent upload. */
	private function relocate(string $source, string $target, string $hash): void {
		$this->check($source, $target, $hash);
		$input = @fopen($source, 'rb');
		if (!$input) {
			throw new RuntimeException(self::CONFLICT);
		}
		$output = @fopen($target, 'xb');
		if (!$output) {
			fclose($input);
			throw new RuntimeException(self::CONFLICT);
		}
		$identity = fstat($output);
		try {
			try {
				if (stream_copy_to_stream($input, $output) === false || !fflush($output)) {
					throw new RuntimeException(self::CONFLICT);
				}
			} finally {
				fclose($input);
				fclose($output);
			}
			if (!$this->regular($target) || hash_file('sha256', $target) !== $hash
				|| !$this->regular($source) || hash_file('sha256', $source) !== $hash || !@unlink($source)) {
				throw new RuntimeException(self::CONFLICT);
			}
		} catch (\Throwable $error) {
			$stat = @lstat($target);
			if ($stat && $identity && $stat['ino'] === $identity['ino'] && $stat['dev'] === $identity['dev'] && $this->regular($target)) {
				@unlink($target);
			}
			throw $error;
		}
	}
}
