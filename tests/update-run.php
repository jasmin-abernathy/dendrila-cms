<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use Dendrila\Cms\Updates\{Release,Installer};
function check(bool $ok,string $label): void { if (!$ok) throw new RuntimeException($label); }
function release(string $v,bool $pre=false):array {
    return ['draft'=>false,'tag_name'=>'cms-v'.$v,'prerelease'=>$pre,'assets'=>[['name'=>'dendrila-cms-web-install.zip',
        'browser_download_url'=>'https://github.com/'.Release::REPO.'/releases/download/cms-v'.$v.'/dendrila-cms-web-install.zip',
        'digest'=>'sha256:'.str_repeat('a',64),'size'=>100]]];
}
$list=[release('1.0.1'),release('1.1.0'),release('2.0.0-beta.1',true)];
check(Release::select($list,'1.0.0','stable')['version']==='1.1.0','Stable selection');
check(Release::select($list,'1.0.0','preview')['version']==='2.0.0-beta.1','Preview selection');
check(!Release::automatic('patch','1.0.0',['version'=>'1.1.0','prerelease'=>false]),'Patch boundary');
check(Release::automatic('minor','1.0.0',['version'=>'1.1.0','prerelease'=>false]),'Minor boundary');
check(!Release::automatic('stable','1.0.0',['version'=>'2.0.0-beta.1','prerelease'=>true]),'Never auto preview');
$bad=release('3.0.0');unset($bad['assets'][0]['digest']);
check(Release::select([$bad],'1.0.0','stable')===null,'Digest required');
$root=sys_get_temp_dir().'/dendrila-update-test-'.bin2hex(random_bytes(6));
mkdir($root,0700);foreach (['public','vendor','src','src/Updates','storage','storage/updates','database','database/migrations','config'] as $p) mkdir($root.'/'.$p,0700);
$files=['bootstrap.php'=>'<?php // bootstrap','public/index.php'=>'<?php // old','vendor/autoload.php'=>'<?php // autoload','src/Updates/Manager.php'=>'<?php // manager'];
function meta(string $v,array $files):string {return json_encode(['version'=>$v,'files'=>array_map(fn($v)=>hash('sha256',$v),$files)],JSON_THROW_ON_ERROR);}
function package(string $root,string $v,array $files): string {
    $z=new ZipArchive();$path=$root.'/storage/updates/test.zip';$z->open($path,ZipArchive::CREATE|ZipArchive::OVERWRITE);
    foreach($files as $p=>$content)$z->addFromString('dendrila-cms/'.$p,$content);
    $z->addFromString('dendrila-cms/release.json',meta($v,$files));$z->close();return $path;
}
function cleanup(string $dir):void {foreach(scandir($dir) as $p){if($p==='.'||$p==='..')continue;$f=$dir.'/'.$p;is_dir($f)?cleanup($f):unlink($f);}rmdir($dir);}
try {
    foreach ($files as $p=>$data) file_put_contents($root.'/'.$p,$data);
    file_put_contents($root.'/release.json',meta('1.0.0',$files));
    file_put_contents($root.'/config/local.php','private config');
    $db=$root.'/storage/site.sqlite';putenv('DB_DSN=sqlite:'.$db);
    $pdo=new PDO('sqlite:'.$db);$pdo->exec('CREATE TABLE site_content (value TEXT); INSERT INTO site_content VALUES ("keep")');$pdo=null;
    $GLOBALS['dendrila_update_lock']=fopen($root.'/storage/update.lock','c');
    flock($GLOBALS['dendrila_update_lock'],LOCK_SH);
    $installer=new Installer($root,$root.'/public',$root.'/storage/updates');
    $files['public/index.php']='<?php // new';
    $path=package($root,'1.0.1',$files);
    check($installer->inspect($path,'1.0.1')['public/index.php']===$files['public/index.php'],'Package verified');
    $files['database/migrations/001_test.sql']='CREATE TABLE migration_test (value TEXT);';
    $path=package($root,'1.0.1',$files);
    $installer->install($path,'1.0.1');
    $pdo=new PDO('sqlite:'.$db);
    check($pdo->query('SELECT value FROM site_content')->fetchColumn()==='keep','SQLite content retained');
    $pdo=null;
    check(file_get_contents($root.'/public/index.php')===$files['public/index.php'],'Code updated');
    check(file_get_contents($root.'/config/local.php')==='private config','Configuration retained');
    check(!is_file($root.'/storage/update-maintenance.json'),'Maintenance cleared');
    check((new PDO('sqlite:'.$db))->query("SELECT name FROM sqlite_master WHERE name='migration_test'")->fetchColumn()==='migration_test','Migration applied');
    $broken=$files;$broken['database/migrations/002_broken.sql']='THIS IS NOT SQL;';
    $broken['public/index.php']='<?php // broken version';
    flock($GLOBALS['dendrila_update_lock'],LOCK_SH);
    try {$installer->install(package($root,'1.0.2',$broken),'1.0.2');throw new LogicException('Broken migration accepted');}
    catch (RuntimeException $e) {check(str_contains($e->getMessage(),'migration'),'Migration fails');}
    check(file_get_contents($root.'/public/index.php')===$files['public/index.php'],'Code rolled back');
    check(!is_file($root.'/database/migrations/002_broken.sql'),'New file rolled back');
    check(!is_file($root.'/storage/update-maintenance.json'),'Rollback completed');
    flock($GLOBALS['dendrila_update_lock'],LOCK_SH);
    file_put_contents($root.'/public/index.php','custom');
    try {$installer->install(package($root,'1.0.2',$files),'1.0.2'); throw new LogicException('Customized file overwritten');}
    catch (RuntimeException $e) {check(str_contains($e->getMessage(),'personnalisé'),'Customization refusal');}
    check(file_get_contents($root.'/public/index.php')==='custom','Local changes retained');
    $files['../escape.php']='bad';
    try {$installer->inspect(package($root,'1.0.2',$files),'1.0.2');throw new LogicException('Unsafe path accepted');}
    catch (RuntimeException $e) {check(str_contains($e->getMessage(),'invalide'),'Traversal rejected');}
    fclose($GLOBALS['dendrila_update_lock']);
} finally {cleanup($root);}
echo "Update verification passed.\n";
