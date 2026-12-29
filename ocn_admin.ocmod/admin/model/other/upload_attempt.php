<?php
namespace Opencart\Admin\Model\Extension\OcnAdmin\Other;

use RuntimeException;

class UploadAttempt extends \Opencart\System\Engine\Model {
	private const DIRECTORY = DIR_STORAGE . 'ocn_image_uploads/';
	private const LIFETIME = 86400;
	private const ID = '/^([0-9]{10})-[0-9a-f]{32}$/D';
	private const MAX_RECEIPT = 16384;

	public function run(string $id, array $context, callable $upload): array {
		if (!preg_match(self::ID, $id, $match) || !$this->validIssuance((int)$match[1])) {
			return ['error' => 'error_upload_expired', 'unconfirmed' => true];
		}
		if (!is_dir(self::DIRECTORY) && !@mkdir(self::DIRECTORY, 0700) && !is_dir(self::DIRECTORY)) {
			return ['error' => 'error_upload_tracking', 'unconfirmed' => true, 'retryable' => true];
		}
		if (random_int(1, 100) === 1) {
			$this->prune();
		}
		$handle = @fopen(self::DIRECTORY . $id, 'c+b');
		if (!$handle) {
			return ['error' => 'error_upload_tracking', 'unconfirmed' => true, 'retryable' => true];
		}

		try {
			if (!flock($handle, LOCK_EX | LOCK_NB)) {
				return ['error' => 'error_busy', 'unconfirmed' => true, 'retryable' => true];
			}
			if (!$this->validIssuance((int)$match[1])) {
				return ['error' => 'error_upload_expired', 'unconfirmed' => true];
			}
			$scope = hash('sha256', serialize($context));
			$receipt = stream_get_contents($handle, self::MAX_RECEIPT + 1);
			if ($receipt !== '') {
				// A missing end of record can mean that PHP stopped after writing the image.
				if (!is_string($receipt) || strlen($receipt) > self::MAX_RECEIPT || !str_ends_with($receipt, "\n")) {
					return ['error' => 'error_upload_tracking', 'unconfirmed' => true];
				}
				$lines = explode("\n", substr($receipt, 0, -1));
				$record = json_decode(end($lines), true);
				if (($record['scope'] ?? null) !== $scope || !is_array($record['result'] ?? null)) {
					return ['error' => 'error_upload_tracking', 'unconfirmed' => true];
				}
				if (empty($record['result']['retryable'])) {
					return $record['result'];
				}
			}

			// Record the intent before the filesystem write. Never replay an interrupted write blindly.
			if (!$this->record($handle, $scope, null)) {
				return ['error' => 'error_upload_tracking', 'unconfirmed' => true];
			}
			try {
				$result = ['path' => $upload()];
			} catch (RuntimeException $e) {
				$error = $e->getMessage();
				$result = ['error' => $error, 'retryable' => in_array($error, ['error_upload_partial', 'error_write'], true)];
			}
			if (!$this->record($handle, $scope, $result)) {
				return ['error' => 'error_upload_tracking', 'unconfirmed' => true];
			}
			return $result;
		} finally {
			fclose($handle);
		}
	}

	private function validIssuance(int $issued): bool {
		$now = time();
		return $issued <= $now && $issued > $now - self::LIFETIME;
	}

	private function record($handle, string $scope, ?array $result): bool {
		$line = json_encode(compact('scope', 'result'), JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
		return fseek($handle, 0, SEEK_END) === 0 && ftell($handle) + strlen($line) <= self::MAX_RECEIPT
			&& @fwrite($handle, $line) === strlen($line) && @fflush($handle) && @fsync($handle);
	}

	private function prune(): void {
		$cutoff = time() - self::LIFETIME - 3600;
		foreach (glob(self::DIRECTORY . '*') ?: [] as $file) {
			if (preg_match(self::ID, basename($file), $match) && (int)$match[1] < $cutoff) {
				@unlink($file);
			}
		}
	}
}
