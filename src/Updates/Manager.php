<?php
declare(strict_types=1);
namespace Dendrila\Cms\Updates;

final class Manager
{
    private string $dir;
    public function __construct(private string $root, private string $public) {
        $this->dir=$root.'/storage/updates';
    }
    public function installed(): string {
        $meta=$this->read($this->root.'/release.json');
        return is_string($meta['version']??null) && Release::version($meta['version']) ? $meta['version'] : '0.1.0-alpha.1';
    }
    public function enabled(): bool {
        return is_file($this->root.'/release.json') && str_starts_with(getenv('DB_DSN')?:'','sqlite:')
            && is_dir($this->root.'/storage') && is_writable($this->root.'/storage') && class_exists(\ZipArchive::class)
            && !is_dir($this->root.'/.git') && realpath($this->root) === $this->root
            && realpath($this->public) === $this->public;
    }
    private function read(string $path): array {
        if (!is_file($path)) return [];
        try { $a=json_decode((string)file_get_contents($path),true,64,JSON_THROW_ON_ERROR); return is_array($a)?$a:[]; }
        catch (\Throwable) {return [];}
    }
    private function prepare(): void {
        if (!is_dir($this->dir) && !@mkdir($this->dir,0700,true) && !is_dir($this->dir)) throw new \RuntimeException('Stockage privé indisponible.');
        if (realpath($this->dir)!==$this->dir) throw new \RuntimeException('Stockage privé invalide.');
    }
    private function save(string $name,array $data): void {
        $this->prepare();
        $tmp=tempnam($this->dir,'tmp-');
        if (!$tmp) throw new \RuntimeException('Stockage privé indisponible.');
        $json=json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        if (file_put_contents($tmp,$json)!==strlen($json) || !chmod($tmp,0600) || !rename($tmp,$this->dir.'/'.$name)) {
            @unlink($tmp); throw new \RuntimeException('Écriture impossible.');
        }
    }
    public function settings(): array {
        $s=$this->read($this->dir.'/settings.json');
        return ['mode'=>in_array($s['mode']??null,['manual','security','patch','minor','stable'],true)?$s['mode']:'manual',
            'channel'=>($s['channel']??(str_contains($this->installed(),'-')?'preview':'stable'))==='preview'?'preview':'stable'];
    }
    public function settingsSave(string $mode,string $channel): void {
        if (!in_array($mode,['manual','security','patch','minor','stable'],true)||!in_array($channel,['stable','preview'],true)) throw new \InvalidArgumentException('Politique invalide.');
        if ($mode!=='manual' && !$this->enabled()) throw new \RuntimeException('Cette installation ne permet pas les mises à jour automatiques.');
        $this->save('settings.json',['mode'=>$mode,'channel'=>$channel]);
    }
    public function status(bool $force=false): array {
        $cached=$this->read($this->dir.'/check.json');
        if (!$force && ($cached['checked']??0)>time()-86400) return $cached;
        $this->prepare();
        $lock=fopen($this->dir.'/check.lock','c');
        if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) return $cached;
        try {
            $raw=Release::request('https://api.github.com/repos/'.Release::REPO.'/releases?per_page=30',2*1024*1024);
            $list=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
            if (!is_array($list)||!array_is_list($list)) throw new \RuntimeException('Réponse de publication invalide.');
            $cached=['checked'=>time(),'releases'=>$list];
        } catch (\Throwable $e) {
            $cached=['checked'=>time(),'error'=>'Vérification indisponible. Réessayez plus tard.'];
        } finally {
            try {$this->save('check.json',$cached);} finally {flock($lock,LOCK_UN);fclose($lock);}
        }
        return $cached;
    }
    public function available(array $status): ?array {
        return Release::select($status['releases']??[],$this->installed(),$this->settings()['channel']);
    }
    public function history(): array {return $this->read($this->dir.'/history.json');}
    public function record(string $version,string $status): void {
        $history=$this->history();
        array_unshift($history,['version'=>$version,'status'=>$status,'date'=>gmdate('c')]);
        $this->save('history.json',array_slice($history,0,20));
    }
    /** An administrative visit can trigger the daily opt-in job, even without cron. */
    public function automaticCheck(): bool {
        if (!$this->enabled() || $this->settings()['mode']==='manual') return false;
        $status=$this->status();
        $release=Release::select($status['releases']??[],$this->installed(),'stable',$this->settings()['mode']);
        if (!$release || !Release::automatic($this->settings()['mode'],$this->installed(),$release)) return false;
        $history=$this->history();
        if (($history[0]['version']??null)===$release['version'] && strtotime($history[0]['date']??'')>time()-86400) return false;
        $this->apply($release['version'],true);
        return true;
    }
    public function apply(string $expected,bool $automatic=false): void {
        if (!$this->enabled()) throw new \RuntimeException('Installation non compatible avec la mise à jour intégrée.');
        $status=$this->status(true);
        $release=$automatic ? Release::select($status['releases']??[],$this->installed(),'stable',$this->settings()['mode']) : $this->available($status);
        if (!$release || $release['version']!==$expected) throw new \RuntimeException('La version disponible a changé. Vérifiez à nouveau.');
        if ($automatic && !Release::automatic($this->settings()['mode'],$this->installed(),$release)) return;
        $zip=tempnam($this->dir,'download-');
        if (!$zip) throw new \RuntimeException('Stockage insuffisant.');
        try {
            $file=fopen($zip,'wb');
            if (!$file) throw new \RuntimeException('Stockage insuffisant.');
            try {Release::request($release['url'],$release['size'],$file);} finally {fclose($file);}
            if (filesize($zip)!==$release['size'] || !hash_equals($release['digest'],hash_file('sha256',$zip))) throw new \RuntimeException('Empreinte de publication incorrecte.');
            (new Installer($this->root,$this->public,$this->dir))->install($zip,$release['version']);
        } catch (\Throwable $e) {
            $this->record($expected,'Échec');
            throw $e;
        } finally {@unlink($zip);}
        $this->record($expected,'Installée');
    }
}
