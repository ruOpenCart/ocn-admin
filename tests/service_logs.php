<?php
// php tests/service_logs.php — disposable local logs, no database.
use Opencart\Admin\Model\Extension\OcnAdmin\ServiceLogs;
use Opencart\System\Engine\Registry;

$core = dirname(__DIR__, 3) . '/upload/system/engine';
require "$core/registry.php";
require "$core/model.php";
$admin = __DIR__ . '/../ocn_admin.ocmod/admin';
require "$admin/model/service_logs.php";

function verify(bool $condition, string $message): void {
	if (!$condition) {
		throw new RuntimeException($message);
	}
}

$registry = new Registry();
$registry->user = new class {
	public bool $allowed = false;
	public function hasPermission(string $op, string $route): bool {
		return $this->allowed && $op === 'access' && $route === 'tool/log';
	}
};
$model = new ServiceLogs($registry);
define('DIR_LOGS', sys_get_temp_dir() . '/ocn-logs-' . bin2hex(random_bytes(8)) . '/');
mkdir(DIR_LOGS, 0700);
try {
	try {
		$model->read([]);
		throw new RuntimeException('Unauthorized read');
	} catch (RuntimeException $e) {
		verify($e->getMessage() === 'permission', 'Unexpected permission response');
	}
	$registry->user->allowed = true;
	verify($model->read([])['logs_rows'] === [], 'Empty directory');
	$original = "2026-02-01 04:05:06 - PHP Warning: Пример user_token=PRIVATE\n" .
		"2026-02-02 04:05:06 - Failure Authorization: Bearer PRIVATE\n" .
		"#0 trace PRIVATE\n2026-02-03 04:05:06 - PHP Notice: <test> & more\n";
	file_put_contents(DIR_LOGS . 'error.log', $original);
	file_put_contents(DIR_LOGS . 'service.log', "2026-02-02 05:00:00 - Saved {\"api_key\":\"PRIVATE\"}");
	file_put_contents(DIR_LOGS . 'hidden.txt', "PRIVATE");
	@symlink(DIR_LOGS . 'hidden.txt', DIR_LOGS . 'link.log');
	@link(DIR_LOGS . 'hidden.txt', DIR_LOGS . 'hard.log');
	$result = $model->read([]);
	verify(count($result['logs_files']) === 2 && !$result['logs_failed'], 'File allowlist');
	verify(array_column($result['logs_rows'], 'type') === ['notice', 'info', 'error', 'warning'], 'Order and severity');
	verify(!str_contains(json_encode($result), 'PRIVATE'), 'Credential disclosure');
	verify($model->read(['log_search' => 'PRIVATE'])['logs_rows'] === [], 'Search oracle');
	verify(count($model->read(['log_search' => 'пример', 'log_level' => 'warning'])['logs_rows']) === 1, 'Unicode search');
	verify(count($model->read(['log_file' => 'service.log'])['logs_rows']) === 1, 'File filter');
	verify(count($model->read(['log_search' => '&lt;test&gt; &amp;'])['logs_rows']) === 1, 'Parameter escaping');
	foreach (['../error.log', 'hidden.txt', 'link.log', 'hard.log', ['error.log']] as $invalid) {
		$data = $model->read(['log_file' => $invalid]);
		verify($data['logs_failed'] && !$data['logs_rows'], 'Unsafe path');
	}
	file_put_contents(DIR_LOGS . 'big.log', "old\n" . str_repeat("new\n", 40000) . "last");
	$data = $model->read(['log_file' => 'big.log']);
	verify($data['logs_limited'] && count($data['logs_rows']) === 100 && $data['logs_rows'][0]['message'] === 'last', 'Tail order and limit');
	verify(!$model->read(['log_file' => 'big.log', 'log_search' => 'old'])['logs_rows'], 'Scanned beyond the tail');
	verify(file_get_contents(DIR_LOGS . 'error.log') === $original, 'Mutated source file');
	foreach (['ru-ru', 'en-gb'] as $locale) {
		$_ = [];
		require "$admin/language/$locale/other/service_logs.php";
		$keys[$locale] = array_keys($_);
	}
	verify($keys['ru-ru'] === $keys['en-gb'], 'Locale mismatch');
	echo "OK permissions, paths, filters, order, masking, limits, RU/EN\n";
} finally {
	foreach (glob(DIR_LOGS . '*') as $file) {
		unlink($file);
	}
	rmdir(DIR_LOGS);
}
