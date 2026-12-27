<?php
// php tests/workers.php from the OCN Admin checkout. No store, shell command or network calls.
use Opencart\System\Engine;
use Opencart\Admin\Controller\Extension\OcnAdmin\Event\Workers;

const DB_PREFIX = 'unit_';
$core = dirname(__DIR__, 3) . '/upload/system';
require "$core/storage/vendor/autoload.php";
foreach (['registry', 'controller', 'config'] as $name) require "$core/engine/$name.php";
$base = __DIR__ . '/../ocn_admin.ocmod/admin';
require "$base/controller/event/workers.php";

function check(bool $ok, string $label): void {
	if (!$ok) throw new RuntimeException($label);
}

$temp = sys_get_temp_dir() . '/ocn-workers-' . bin2hex(random_bytes(8));
define('DIR_STORAGE', $temp . '/');
define('DIR_EXTENSION', $temp . '/');
$dirs = [$temp, "$temp/ocn_exchange", "$temp/ocn_exchange/system", "$temp/ocn_exchange/schedules", "$temp/vault"];
foreach ($dirs as $dir) mkdir($dir, 0700);
$files = [];
try {
	putenv('OCN_BACKUP_DIR=' . realpath("$temp/vault"));
	putenv('OCN_CLOUD_MODE=mock');
	$files[] = "$temp/ocn_exchange/system/schedule.php";
	touch($files[0]);
	$fixture = function (string $name, array $record) use ($temp, &$files) {
		$file = "$temp/$name.json";
		$files[$name] = $file;
		file_put_contents($file, json_encode($record + ['secret' => 'private-fixture']));
	};
	$fixture('vault/.schedule', ['enabled'=>true, 'heartbeat'=>time() - 400]);
	$fixture('vault/.cloud-mock-google.queue', ['connected'=>true, 'heartbeat'=>time()]);
	$fixture('vault/.update-point', ['state'=>'queued', 'created'=>time() - 30]);
	$id = str_repeat('a',32);
	$task = 'ocn_exchange/schedules/' . $id;
	$fixture($task, ['id'=>$id, 'owner'=>99, 'enabled'=>true, 'last'=>time(), 'next'=>time()-350]);

	$r = new Engine\Registry();
	$r->session = (object)['data'=>['user_token'=>'fixture']];
	$r->request = (object)['get'=>['user_token'=>'bad']];
	$r->user = new class {
		public string $blocked = '';
		public function getId(): int { return 3; }
		public function isLogged(): bool { return true; }
		public function hasPermission(string $kind, string $route): bool { return $route !== $this->blocked; }
	};
	$r->config = new Engine\Config();
	foreach (['other_admin_status','other_admin_tools','module_exchange_status'] as $key) $r->config->set($key, 1);
	$r->db = new class {
		public bool $installed = true;
		public function query(string $sql): object {
			if (str_starts_with($sql, 'SELECT version FROM unit_extension_install')) {
				return (object)['row'=>['version'=>'1.5.0']];
			}
			check(str_starts_with($sql, 'SELECT 1 FROM unit_extension WHERE '), 'unexpected access');
			return (object)['num_rows'=>(int)$this->installed];
		}
	};
	$r->load = $r->language = new class {
		public array $strings = [];
		public array $rows = [];
		public function get(string $key): string { return $this->strings[$key]; }
		public function language(string $route): void {}
		public function view(string $route, array $data): string {
			$twig = new Twig\Environment(new Twig\Loader\FilesystemLoader(__DIR__ . '/../ocn_admin.ocmod/admin/view/template'), ['strict_variables'=>true]);
			$this->rows = $data['worker_rows'];
			return $twig->render('event/workers.twig', $data + $this->strings);
		}
	};
	$workers = new Workers($r);
	check($workers->index() === '', 'token');
	$r->request->get['user_token'] = 'fixture';
	$r->user->blocked = 'marketplace/cron';
	check($workers->index() === '', 'cron permission');
	$r->user->blocked = '';
	$r->db->installed = false;
	check($workers->index() === '', 'absent modules');
	$r->db->installed = true;
	foreach (['en-gb','ru-ru'] as $lang) {
		$_ = [];
		require "$base/language/$lang/event/workers.php";
		$r->load->strings = $_;
		$fixture($task, ['id'=>$id, 'owner'=>99, 'enabled'=>true, 'last'=>time(), 'next'=>time()-350]);
		$html = $workers->index();
		check(str_contains($html, $_['worker_title']) && !str_contains($html, 'private-fixture') && !str_contains($html, $temp), 'redaction');
		$rows = $r->load->rows;
		check($rows['exchange']['state'] === $_['worker_empty'], 'other owner');
		if (PHP_OS_FAMILY !== 'Windows') {
			check($rows['backup']['state'] === $_['worker_late'] && $rows['point']['state'] === $_['worker_pending']
				&& $rows['cloud']['state'] === $_['worker_active'], 'protected vault');
			$fixture('vault/.schedule', ['enabled'=>true, 'heartbeat'=>time(), 'next'=>time()+900,
				'rules'=>[['enabled'=>true,'next'=>time()-350]]]);
			$workers->index();
			check($r->load->rows['backup']['state'] === $_['worker_late'], 'missed backup despite fresh heartbeat');
			$fixture('vault/.schedule', ['enabled'=>true, 'heartbeat'=>time()-400]);
		}
		$fixture($task, ['id'=>$id, 'owner'=>3, 'enabled'=>true, 'last'=>time()-900, 'next'=>time()-350]);
		check(str_contains($workers->index(), sprintf($_['worker_age'],15)) && $r->load->rows['exchange']['warning'], 'late check');
		$fixture($task, ['id'=>$id, 'owner'=>3, 'enabled'=>true, 'status'=>'error', 'last'=>time(), 'next'=>time()+300]);
		check(str_contains($workers->index(), $_['worker_failed']), 'failed check');
		$r->user->blocked = 'extension/ocn_exchange/schedule';
		check(str_contains($workers->index(), $_['worker_rights']) && !$r->load->rows['exchange']['time'], 'restricted');
		$r->user->blocked = 'extension/ocn_backup/module/backup';
		check(!str_contains($workers->index(), 'ocn_backup'), 'backup access');
		$r->user->blocked = '';
	}
	echo "PASS worker visibility, permissions, ownership, timing, redaction, RU/EN Twig\n";
} finally {
	foreach ($files as $file) if (is_file($file)) unlink($file);
	foreach (array_reverse($dirs) as $dir) rmdir($dir);
}
