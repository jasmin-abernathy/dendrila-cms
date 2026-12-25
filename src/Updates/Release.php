<?php
declare(strict_types=1);
namespace Dendrila\Cms\Updates;

final class Release
{
    public const REPO = 'jasmin-abernathy/dendrila-cms';
    public const LIMIT = 80 * 1024 * 1024;

    public static function version(string $v): bool {
        return preg_match('/^\d+\.\d+\.\d+(?:-(?:alpha|beta|rc)\.\d+)?$/D', $v) === 1;
    }

    /** Only an official, published release with an API-supplied digest is eligible. */
    public static function select(array $releases, string $installed, string $channel, ?string $automaticMode=null): ?array {
        $best = null;
        foreach ($releases as $release) {
            if (!is_array($release) || ($release['draft'] ?? true) !== false) continue;
            $tag = $release['tag_name'] ?? '';
            if (!is_string($tag) || !str_starts_with($tag, 'cms-v')) continue;
            $version = substr($tag, 5);
            if (!self::version($version) || !version_compare($version, $installed, '>')) continue;
            if ($channel === 'stable' && (($release['prerelease'] ?? true) || str_contains($version, '-'))) continue;
            foreach (($release['assets'] ?? []) as $asset) {
                if (($asset['name'] ?? '') !== 'dendrila-cms-web-install.zip') continue;
                $url = 'https://github.com/'.self::REPO.'/releases/download/'.$tag.'/dendrila-cms-web-install.zip';
                $digest = $asset['digest'] ?? '';
                $size = $asset['size'] ?? 0;
                if (($asset['browser_download_url'] ?? '') !== $url || !is_string($digest)
                    || !preg_match('/^sha256:[a-f0-9]{64}$/D', $digest)
                    || !is_int($size) || $size < 1 || $size > self::LIMIT) continue;
                $candidate=['version'=>$version,'tag'=>$tag,'url'=>$url,'digest'=>substr($digest,7),'size'=>$size,
                    'prerelease'=>(bool)($release['prerelease'] ?? true),
                    'security'=>preg_match('/^Dendrila-Update-Type: security\s*$/m',(string)($release['body']??''))===1];
                if ($automaticMode!==null && !self::automatic($automaticMode,$installed,$candidate)) continue;
                if ($best === null || version_compare($version, $best['version'], '>')) $best=$candidate;
            }
        }
        return $best;
    }

    public static function automatic(string $mode, string $installed, array $release): bool {
        if ($mode === 'manual' || $release['prerelease'] || str_contains($release['version'],'-')) return false;
        $a = explode('.', explode('-', $installed)[0]);
        $b = explode('.', $release['version']);
        return match ($mode) {
            'security' => ($release['security']??false) === true && $a[0]===$b[0] && $a[1]===$b[1],
            'patch' => $a[0] === $b[0] && $a[1] === $b[1],
            'minor' => $a[0] === $b[0],
            'stable' => true,
            default => false,
        };
    }

    /** Fixed official hosts, TLS verification, bounded transfer, no credentials or site URL. */
    public static function request(string $url, int $max, $destination = null): string {
        for ($i=0; $i<5; $i++) {
            $parts = parse_url($url);
            $host = $parts['host'] ?? '';
            if (($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])
                || !in_array($host,['api.github.com','github.com','release-assets.githubusercontent.com','objects.githubusercontent.com'],true))
                throw new \RuntimeException('Destination de téléchargement refusée.');
            $ctx = stream_context_create(['http'=>['timeout'=>15,'follow_location'=>0,'ignore_errors'=>true,
                'header'=>"User-Agent: Dendrila-CMS-Updater\r\nAccept: application/vnd.github+json\r\n"],
                'ssl'=>['verify_peer'=>true,'verify_peer_name'=>true]]);
            $fp = @fopen($url,'rb',false,$ctx);
            if (!$fp) throw new \RuntimeException('Impossible de joindre GitHub.');
            try {
                $headers = stream_get_meta_data($fp)['wrapper_data'] ?? [];
                $status = (int)substr($headers[0] ?? '',9,3);
                if (in_array($status,[301,302,303,307,308],true)) {
                    $next = '';
                    foreach ($headers as $h) if (stripos($h,'Location: ')===0) $next=trim(substr($h,10));
                    $url = $next;
                    continue;
                }
                if ($status !== 200) throw new \RuntimeException('GitHub a répondu HTTP '.$status.'.');
                $result=''; $size=0;
                while (!feof($fp)) {
                    $chunk=fread($fp,65536);
                    if ($chunk===false || ($chunk==='' && !feof($fp))) throw new \RuntimeException('Téléchargement interrompu.');
                    $size+=strlen($chunk);
                    if ($size>$max) throw new \RuntimeException('Téléchargement trop volumineux.');
                    if ($destination !== null) {
                        if (fwrite($destination,$chunk)!==strlen($chunk)) throw new \RuntimeException('Écriture incomplète.');
                    } else $result.=$chunk;
                }
                return $result;
            } finally { fclose($fp); }
        }
        throw new \RuntimeException('Trop de redirections.');
    }
}
