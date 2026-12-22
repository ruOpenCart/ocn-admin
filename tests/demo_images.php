<?php
// php ocn/admin/tests/demo_images.php. The temporary tree contains generated fixtures only.
use Opencart\Admin\Model\Extension\OcnAdmin\DemoImages;
use Opencart\System\Engine\Registry;

const DB_PREFIX = 'test_';
foreach (['registry','model'] as $file) {
	require dirname(__DIR__, 3) . "/upload/system/engine/$file.php";
}
require __DIR__ . '/../ocn_admin.ocmod/admin/model/other/references.php';
require __DIR__ . '/../ocn_admin.ocmod/admin/model/demo_images.php';

function verify(bool $ok, string $name): void {
	if (!$ok) throw new RuntimeException($name);
}

function rejected(callable $action): void {
	try {
		$action();
	} catch (RuntimeException $e) {
		verify($e->getMessage() === 'service_demo_conflict', 'Unexpected failure');
		return;
	}
	throw new RuntimeException('Expected file conflict');
}

$tmp = str_replace('\\', '/', realpath(sys_get_temp_dir())) . '/demo-' . bin2hex(random_bytes(8));
define('DIR_IMAGE', $tmp . '/image/');
define('DIR_STORAGE', $tmp . '/storage/');
$folder = DIR_IMAGE . 'catalog/demo/';
mkdir($folder, 0700, true);
mkdir(DIR_STORAGE, 0700);
$registry = new Registry();
$registry->db = new class {
	public bool $locked = false;
	public int $count = 1;
	public array $texts = [];
	public function query(string $sql): object {
		if (str_contains($sql, 'information_schema.COLUMNS')) {
			$fields = [];
			foreach (['product','ocn_demo_backup'] as $table) {
				$fields[] = [
					'TABLE_NAME'=>'test_'.$table, 'COLUMN_NAME'=>'text', 'COLUMN_KEY'=>'', 'ENGINE'=>'InnoDB',
					'DATA_TYPE'=>'varchar', 'EXTRA'=>'', 'CHARACTER_MAXIMUM_LENGTH'=>255,
					'CHARACTER_OCTET_LENGTH'=>1020, 'TABLE_ROWS'=>$this->count
				];
			}
			return (object)['rows'=>$fields];
		}
		verify(str_contains($sql, 'test_product'), 'Backup must be skipped');
		$this->locked = str_ends_with($sql, ' FOR UPDATE');
		return (object)['rows'=>array_map(fn($v) => ['text'=>$v], $this->texts)];
	}
};
$model = new DemoImages($registry);
$batch = bin2hex(random_bytes(16));
$files = [];
$a = 'catalog/demo/apple.jpg';
$b = 'catalog/demo/phone.png';
$reasons = static fn($rows) => array_column($rows,'reason','id');

try {
	foreach ([$a,$b] as $path) {
		file_put_contents(DIR_IMAGE . $path, $path);
		$files[$path] = hash('sha256', $path);
	}
	$registry->db->texts = [$a,json_encode(['image'=>'<img src="/image/catalog/demo/phone-100x100.webp">'])];
	$removed = ['product'=>[['id'=>42,'text'=>$a]]];
	verify($reasons($model->inspect($files,$removed)) === [$a=>'',$b=>'linked'], 'HTML and JSON links');
	$registry->db->texts = [$a,$a,'new/PhOne%2Epng'];
	verify($reasons($model->inspect($files,$removed,true)) === [$a=>'linked',$b=>'linked'] && $registry->db->locked, 'Duplicate, basename, lock');
	$registry->db->count = 400000;
	verify($reasons($model->inspect($files,[])) === [$a=>'unsafe',$b=>'unsafe'], 'Budget');
	$registry->db->count = 1;
	$registry->db->texts = [];
	$model->move($files,$batch);
	verify(!file_exists(DIR_IMAGE . $a) && !file_exists(DIR_IMAGE . $b), 'Move');
	file_put_contents(DIR_IMAGE . $b, 'merchant');
	rejected(fn() => $model->restore($files,$batch));
	verify(!file_exists(DIR_IMAGE . $a) && file_get_contents(DIR_IMAGE . $b) === 'merchant', 'Restore preflight');
	unlink(DIR_IMAGE . $b);
	$model->restore($files,$batch);
	verify(file_get_contents(DIR_IMAGE . $a) === $a && file_get_contents(DIR_IMAGE . $b) === $b, 'Restore contents');
	rejected(fn() => $model->move($files,'../bad'));
	rejected(fn() => $model->move(['catalog/demo/../photo.png'=>$files[$a]],$batch));
	file_put_contents(DIR_IMAGE . $b, 'merchant');
	rejected(fn() => $model->move($files,$batch));
	verify($reasons($model->inspect($files,[])) === [$a=>'',$b=>'edited'], 'Move preflight');
	unlink(DIR_IMAGE . $b);
	if (@symlink(DIR_IMAGE . $a,DIR_IMAGE . $b)) {
		verify($reasons($model->inspect($files,[]))[$b] === 'unsafe', 'Link');
		rejected(fn() => $model->move([$b=>$files[$a]],$batch));
	} else {
		echo "SKIP symlink unavailable\n";
	}
	echo "OK demo links, budgets, move, conflict, restore, path checks\n";
} finally {
	foreach ([$b,$a] as $path) if (is_link(DIR_IMAGE.$path) || is_file(DIR_IMAGE.$path)) unlink(DIR_IMAGE.$path);
	foreach (glob(DIR_STORAGE . 'ocn_demo_images/*.bin') as $file) unlink($file);
	foreach ([$folder,DIR_IMAGE . 'catalog',DIR_IMAGE,DIR_STORAGE . 'ocn_demo_images',DIR_STORAGE,$tmp] as $dir) {
		if (is_dir($dir)) rmdir($dir);
	}
}
