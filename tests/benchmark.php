<?php
// From the web root of a disposable OpenCart store with OCN Admin installed, pipe this file to php.
// Uses connection-local MySQL temporary tables. No updates to the actual store.
if (PHP_SAPI !== 'cli') exit;
require 'config.php';
foreach (['registry','config','model','controller','action','factory','event','proxy','loader'] as $class) require "system/engine/$class.php";
require 'extension/ocn_admin/catalog/controller/event/counts.php';
require 'catalog/model/catalog/product.php';
require 'extension/ocn_admin/catalog/model/catalog/counts.php';

mysqli_report(MYSQLI_REPORT_STRICT | MYSQLI_REPORT_ERROR);
$mysql = new mysqli(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);
$mysql->query("SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION'");
echo $mysql->server_info, PHP_EOL;
$prefix = 'tmp_ocn_' . bin2hex(random_bytes(4)) . '_';
foreach (['category_path','category_to_store','product_to_category','product_to_store','product','product_description'] as $table) {
    $source = DB_PREFIX . $table;
    if (in_array($table, ['category_path','product_to_category'])) {
        foreach ($mysql->query("SHOW INDEX FROM `$source`") as $row) echo $table.' '.$row['Key_name'].' '.$row['Seq_in_index'].' '.$row['Column_name'].PHP_EOL;
    }
    $mysql->query("CREATE TEMPORARY TABLE `$prefix$table` LIKE `$source`");
}
function fillTemp(string $table, string $fields, array $rows): void {
    global $mysql,$prefix;
    foreach(array_chunk($rows,1000) as $chunk) $mysql->query("INSERT INTO `$prefix$table` ($fields) VALUES " . implode(',', $chunk));
}
$paths=$stores=[];
foreach (range(1,420) as $id) {
    $stores[]="($id,0)";
    if ($id > 20) {
        $root=1+intdiv($id-21,20);
        $paths[]="($id,$root,0)";
    }
    $paths[]="($id,$id,".(int)($id>20).")";
}
fillTemp('category_path','category_id,path_id,level',$paths);
fillTemp('category_to_store','category_id,store_id',$stores);
$p=$pc=$pd=$ps=[];
for ($i=1;$i<=20000;$i++){
    $p[]="($i,".(int)($i%29!=0).",'".($i%37?'2020':'2099')."-01-01')";
    $pc[]="($i,".(21+($i-1)%400).")";
    if($i%5==0) $pc[]="($i,".(21+($i+6)%400).")";
    $pd[]="($i,".($i%31?1:2).")";
    $ps[]="($i,".($i%41?0:1).")";
}
fillTemp('product','product_id,status,date_available',$p);
fillTemp('product_to_category','product_id,category_id',$pc);
fillTemp('product_description','product_id,language_id',$pd);
fillTemp('product_to_store','product_id,store_id',$ps);
echo count($pc)." mappings".PHP_EOL;
$reg = new Opencart\System\Engine\Registry;
$reg->config = new Opencart\System\Engine\Config;
$reg->config->set('config_store_id',0);
$reg->config->set('config_language_id',1);
$reg->db = new class {
    public int $n=0;
    function query(string $sql): object {
        global $mysql,$prefix;
        $this->n++;
        $sql=str_replace('`'.DB_PREFIX,'`'.$prefix,$sql);
        $rows=$mysql->query($sql)->fetch_all(MYSQLI_ASSOC);
        return (object)['rows'=>$rows,'row'=>$rows[0]??[]];
    }
};
function measure(bool $enabled, array $calls): array {
    global $reg;
    $r = new Opencart\System\Engine\Registry();
    $r->config = clone $reg->config;
    $r->db = $reg->db;
    $r->config->set('application', 'Catalog');
    $r->config->set('config_product_count', true);
    $r->config->set('other_admin_status', true);
    $r->config->set('other_admin_counts', $enabled);
    $r->factory = new Opencart\System\Engine\Factory($r);
    $r->event = new Opencart\System\Engine\Event($r);
    $r->event->register('controller/common/menu/before', new Opencart\System\Engine\Action('extension/ocn_admin/event/counts.menu'));
    $r->event->register('model/catalog/product.getTotalProducts/before', new Opencart\System\Engine\Action('extension/ocn_admin/event/counts'));
    $r->load = new Opencart\System\Engine\Loader($r);
    $r->load->model('catalog/product');
    $route = 'common/menu';
    $args = [];
    $r->event->trigger('controller/common/menu/before', [&$route, &$args]);
    $r->db->n = 0;
    $start = hrtime(true);
    $results = [];
    foreach ($calls as [$id, $sub]) {
        $results[] = $r->model_catalog_product->getTotalProducts(['filter_category_id' => $id, 'filter_sub_category' => $sub]);
    }
    return [$results, round((hrtime(true) - $start) / 1e6, 2), $r->db->n];
}

function scenario(string $name, array $calls, int $runs): void {
    $before = $after = [];
    for ($i = 0; $i < $runs; $i++) {
        [$native, $before[], $n] = measure(false, $calls);
        [$batch, $after[], $b] = measure(true, $calls);
        if ($native !== $batch || $b !== 1 + count(array_filter($calls, fn($call) => !$call[1]))) {
            throw new RuntimeException('Counter results or query count mismatch');
        }
    }
    sort($before);
    sort($after);
    $mid = intdiv($runs, 2);
    echo "$name: $n -> $b queries, median of $runs: {$before[$mid]} -> {$after[$mid]} ms; equal counts\n";
}

$tree = static fn(int $a, int $b, bool $sub = true) => array_map(fn($id) => [$id, $sub], range($a, $b));
scenario('all', array_merge($tree(1, 420), $tree(1, 420, false)), 1);
scenario('menu', $tree(21, 420), 3);
scenario('menu + sidebar + direct', array_merge($tree(21, 420), $tree(1, 40), $tree(21, 40, false)), 3);
