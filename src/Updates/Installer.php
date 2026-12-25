<?php
declare(strict_types=1);
namespace Dendrila\Cms\Updates;

use Dendrila\Cms\Installation\SqliteMigrator;
use Dendrila\Cms\Storage\SqliteConnection;

/** Update only files owned by a packaged release, never private content or configuration. */
final class Installer
{
    public function __construct(private string $root,private string $public,private string $dir) {}

    private static function pathAllowed(string $path): bool {
        return preg_match('~^[A-Za-z0-9._-]+(?:/[A-Za-z0-9._-]+)*$~D',$path)===1
            && !array_intersect(['.','..'],explode('/',$path))
            && (in_array($path,['bootstrap.php','composer.json','composer.lock','LICENSE.md','examples/content-types/page.json','release.json'],true)
                || preg_match('~^(bin|database|design-styles|src|vendor|public)/~D',$path)===1);
    }
    private function manifest(string $json): array {
        $m=json_decode($json,true,64,JSON_THROW_ON_ERROR);
        if (!is_array($m)||!is_string($m['version']??null)||!Release::version($m['version'])
            || !is_array($m['files']??null)||count($m['files'])>10000) throw new \RuntimeException('Manifeste invalide.');
        foreach ($m['files'] as $path=>$digest) {
            if (!is_string($path)||!self::pathAllowed($path)||$path==='release.json'||!is_string($digest)
                || !preg_match('/^[a-f0-9]{64}$/D',$digest)) throw new \RuntimeException('Fichier de distribution invalide.');
        }
        foreach (['bootstrap.php','public/index.php','vendor/autoload.php','src/Updates/Manager.php'] as $required)
            if (!isset($m['files'][$required])) throw new \RuntimeException('Distribution incomplète.');
        return $m;
    }
    private function safe(string $base,string $relative): string {
        if (!self::pathAllowed($relative)) throw new \RuntimeException('Chemin refusé.');
        $p=$base;
        foreach (explode('/',$relative) as $segment) {
            $p.='/'.$segment;
            if (is_link($p)) throw new \RuntimeException('Lien symbolique refusé.');
        }
        return $p;
    }
    private function atomic(string $file,string $data,int $mode=0644): void {
        $parent=dirname($file);
        if (!is_dir($parent)&&!mkdir($parent,0755,true)&&!is_dir($parent)) throw new \RuntimeException('Création de dossier impossible.');
        $temp=tempnam($parent,'.dendrila-');
        if (!$temp) throw new \RuntimeException('Création de fichier impossible.');
        try {
            if (file_put_contents($temp,$data)!==strlen($data)||!chmod($temp,$mode)||!rename($temp,$file)) throw new \RuntimeException('Écriture incomplète.');
            if (function_exists('opcache_invalidate')) @opcache_invalidate($file,true);
        } finally {if (is_file($temp)) @unlink($temp);}
    }
    private function wrapper(string $path): string {
        $root=var_export($this->public,true);
        $ready=var_export($this->root.'/.launcher-ready',true);
        $target=var_export($this->root.'/'.$path,true);
        $hash=var_export(trim((string)file_get_contents($this->root.'/.launcher-ready')),true);
        return "<?php\nif (!is_file($ready)) { http_response_code(503); exit; }\n"
            ."if (!defined('DENDRILA_PUBLIC_ROOT')) {\n    define('DENDRILA_PUBLIC_ROOT', $root);\n"
            ."    define('DENDRILA_LAUNCHER_ID', $hash);\n}\n"
            ."return require $target;\n";
    }

    /** Testable package validation; no extraction of arbitrary ZIP entries. */
    public function inspect(string $zipPath,string $version): array {
        $zip=new \ZipArchive();
        if ($zip->open($zipPath)!==true) throw new \RuntimeException('Archive invalide.');
        try {
            $manifest=$zip->getFromName('dendrila-cms/release.json',2*1024*1024);
            if ($manifest===false) throw new \RuntimeException('Manifeste manquant.');
            $m=$this->manifest($manifest);
            if ($m['version']!==$version) throw new \RuntimeException('Version du paquet incorrecte.');
            $out=[];$total=0;
            foreach ($m['files'] as $path=>$digest) {
                $name='dendrila-cms/'.$path;
                $stat=$zip->statName($name);
                if (!$stat||$stat['size']>16*1024*1024||($total+=$stat['size'])>64*1024*1024) throw new \RuntimeException('Taille de paquet invalide.');
                $content=$zip->getFromName($name);
                if ($content===false||!hash_equals($digest,hash('sha256',$content))) throw new \RuntimeException('Fichier de paquet corrompu.');
                $out[$path]=$content;
            }
            $out['release.json']=$manifest;
            return $out;
        } finally {$zip->close();}
    }
    public function install(string $zipPath,string $version): void {
        $files=$this->inspect($zipPath,$version);
        $lock=$GLOBALS['dendrila_update_lock']??null;
        if (!is_resource($lock)||!flock($lock,LOCK_EX|LOCK_NB)) throw new \RuntimeException('Site occupé. Réessayez dans quelques instants.');
        $marker=$this->root.'/storage/update-maintenance.json';
        $backup=$this->dir.'/backup-'.bin2hex(random_bytes(12));
        try {
            if (is_file($marker)) throw new \RuntimeException('Une restauration est nécessaire.');
            $oldJson=(string)file_get_contents($this->root.'/release.json');
            $old=$this->manifest($oldJson);
            if (!version_compare($version,$old['version'],'>')) throw new \RuntimeException('Version déjà installée.');
            $db=substr(getenv('DB_DSN')?:'',7);
            if ($db!==$this->root.'/storage/site.sqlite'||realpath($db)!==$db||is_link($db)) throw new \RuntimeException('Base SQLite non standard.');
            $original=$old['files'];$original['release.json']=hash('sha256',$oldJson);
            $changes=[];
            foreach (array_unique(array_merge(array_keys($original),array_keys($files))) as $path) {
                $target=$this->safe($this->root,$path);
                $previous=$original[$path]??null;
                if ($previous!==null && (!is_file($target)||!hash_equals($previous,hash_file('sha256',$target)))) throw new \RuntimeException('Fichier personnalisé ou manquant : '.$path);
                if ($previous===null && file_exists($target)) throw new \RuntimeException('Conflit de fichier : '.$path);
                if ($previous===null || !isset($files[$path]) || !hash_equals($previous,hash('sha256',$files[$path]))) {
                    $changes[]=['scope'=>'private','path'=>$path,'exists'=>$previous!==null];
                }
                if ($this->public!==$this->root.'/public' && str_starts_with($path,'public/')) {
                    $relative=substr($path,7);
                    // Validate using the full package path, but resolve within the actual public root.
                    $p=$this->public.'/'. $relative;
                    $parent=$this->public;
                    foreach (explode('/',$relative) as $part) { $parent.='/'.$part; if (is_link($parent)) throw new \RuntimeException('Lien public refusé.'); }
                    $php=str_ends_with($path,'.php');
                    $expected=$php?$this->wrapper($path):null;
                    if ($previous!==null && (!is_file($p)||!hash_equals($php?hash('sha256',$expected):$previous,hash_file('sha256',$p)))) throw new \RuntimeException('Fichier public personnalisé : '.$relative);
                    if ($previous===null && file_exists($p)) throw new \RuntimeException('Conflit public : '.$relative);
                    if (($php&&!($previous!==null && isset($files[$path])))||(!$php&&($previous===null||!isset($files[$path])||!hash_equals($previous,hash('sha256',$files[$path]))))) {
                        $changes[]=['scope'=>'public','path'=>$path,'exists'=>$previous!==null];
                    }
                }
            }
            if (!mkdir($backup,0700)) throw new \RuntimeException('Sauvegarde impossible.');
            // Copy all affected code before any replacement. SQLite VACUUM INTO creates a consistent snapshot.
            foreach ($changes as $i=>$c) if ($c['exists']) {
                $target=$this->target($c);
                if (!copy($target,$backup.'/file-'.$i)||!chmod($backup.'/file-'.$i,0600)) throw new \RuntimeException('Sauvegarde de code impossible.');
            }
            $pdo=new SqliteConnection('sqlite:'.$db);
            $pdo->exec('PRAGMA wal_checkpoint(TRUNCATE)');
            $pdo->exec('VACUUM INTO '.$pdo->quote($backup.'/site.sqlite'));
            $pdo=null;
            chmod($backup.'/site.sqlite',0600);
            if (!copy($backup.'/site.sqlite',$backup.'/migrated.sqlite')) throw new \RuntimeException('Copie de migration impossible.');
            $this->atomic($marker,json_encode(['backup'=>$backup,'changes'=>$changes],JSON_THROW_ON_ERROR),0600);
            try {
                foreach ($changes as $c) {
                    if ($c['path']==='release.json') continue;
                    $target=$this->target($c);
                    if (!isset($files[$c['path']])) {
                        if (!unlink($target)) throw new \RuntimeException('Retrait impossible.');
                    } else {
                        $data=$c['scope']==='public'&&str_ends_with($c['path'],'.php')?$this->wrapper($c['path']):$files[$c['path']];
                        $this->atomic($target,$data,str_starts_with($c['path'],'public/')?0644:0600);
                    }
                }
                $pdo=new SqliteConnection('sqlite:'.$backup.'/migrated.sqlite');
                (new SqliteMigrator($pdo))->run($this->root.'/database/migrations');
                if ($pdo->query('PRAGMA integrity_check')->fetchColumn()!=='ok'||$pdo->query('PRAGMA foreign_key_check')->fetch()!==false) throw new \RuntimeException('Contrôle SQLite échoué.');
                $pdo=null;
                if (is_file($db.'-wal')||is_file($db.'-shm')||is_file($db.'-journal')) throw new \RuntimeException('SQLite encore utilisée.');
                if (!rename($backup.'/migrated.sqlite',$db)) throw new \RuntimeException('Bascule SQLite impossible.');
                chmod($db,0600);
                $this->atomic($this->root.'/release.json',$files['release.json'],0600);
                if (!unlink($marker)) throw new \RuntimeException('Fin de maintenance impossible.');
            } catch (\Throwable $e) {
                $pdo=null;
                $this->recover();
                throw $e;
            }
        } finally {flock($lock,LOCK_UN);}
    }
    private function target(array $change):string {
        $path=$change['path'];
        if (!self::pathAllowed($path)) throw new \RuntimeException('Chemin de sauvegarde invalide.');
        return $change['scope']==='public'?$this->public.'/'.substr($path,7):$this->safe($this->root,$path);
    }
    /** Recovery after an interrupted process; must hold the exclusive bootstrap lock. */
    public function recover(): void {
        $marker=$this->root.'/storage/update-maintenance.json';
        if (!is_file($marker)) return;
        $state=json_decode((string)file_get_contents($marker),true,64,JSON_THROW_ON_ERROR);
        $backup=$state['backup'];
        if (dirname($backup)!==$this->dir||!is_dir($backup)||is_link($backup)) throw new \RuntimeException('Sauvegarde invalide.');
        foreach (array_reverse($state['changes'],true) as $i=>$c) {
            $target=$this->target($c);
            if ($c['exists']) {
                $contents=file_get_contents($backup.'/file-'.$i);
                if ($contents===false) throw new \RuntimeException('Sauvegarde incomplète.');
                $this->atomic($target,$contents,str_starts_with($c['path'],'public/')?0644:0600);
            } elseif (is_file($target)&&!unlink($target)) throw new \RuntimeException('Restauration impossible.');
        }
        $db=$this->root.'/storage/site.sqlite';
        // All CMS requests are excluded by the maintenance lock. Do not remove live sidecars.
        if (is_file($db.'-wal')||is_file($db.'-shm')||is_file($db.'-journal')) throw new \RuntimeException('SQLite encore utilisée.');
        $copy=$backup.'/restore.sqlite';
        if (!copy($backup.'/site.sqlite',$copy)||!chmod($copy,0600)||!rename($copy,$db)) throw new \RuntimeException('Restauration SQLite impossible.');
        if (!unlink($marker)) throw new \RuntimeException('Fin de maintenance impossible.');
    }
}
