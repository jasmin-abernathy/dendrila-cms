<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
if (($argv[1]??'')==='recover') define('DENDRILA_UPDATE_RECOVERY',true);
require dirname(__DIR__).'/bootstrap.php';
use Dendrila\Cms\Updates\{Manager,Installer,Release};
$root=dirname(__DIR__);
$public=$argv[2]??$root.'/public';
if (is_file($root.'/.launcher-ready') && !isset($argv[2])) {
    fwrite(STDERR,"Indiquez la racine publique réelle : php bin/update.php cron /chemin/public_html\n"); exit(2);
}
$manager=new Manager($root,$public);
try {
    if (($argv[1]??'')==='recover') {
        if (!flock($GLOBALS['dendrila_update_lock'],LOCK_EX|LOCK_NB)) throw new RuntimeException('Site occupé.');
        (new Installer($root,$public,$root.'/storage/updates'))->recover();
        echo "Restauration terminée.\n"; exit;
    }
    if (($argv[1]??'')!=='cron') { fwrite(STDERR,"Usage : php bin/update.php cron [racine publique]\n"); exit(2); }
    if ($manager->automaticCheck()) echo "Mise à jour installée.\n";
    else $manager->status();
} catch (Throwable $e) { fwrite(STDERR,$e->getMessage()."\n"); exit(1); }
