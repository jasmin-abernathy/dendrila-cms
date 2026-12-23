<?php
declare(strict_types=1);

namespace Dendrila\Cms\BackOffice;

/** Presentation tokens for the common admin. Public theme stylesheets are never loaded here. */
final readonly class Theme
{
    private const PALETTES = [
        'simple-illustrated' => ['#edf4ef', '#ffffff', '#203129', '#4b6857', '#d2e0d6'],
        'quiet-elegant' => ['#f7f4ed', '#fffdf8', '#292c25', '#596048', '#d8d0c4'],
        'image-forward' => ['#131b1c', '#202a2b', '#eaf3f1', '#a8d7ce', '#49595c'],
        'ultra-minimal' => ['#f5f6f7', '#ffffff', '#101418', '#245e43', '#d5dade'],
        'graphic-rhythm' => ['#fff6e2', '#fffdf7', '#25202a', '#85384d', '#ddc6b7'],
        'editorial' => ['#f4f1e9', '#fffdf7', '#292525', '#843c37', '#d8cec1'],
    ];

    private const SANS = 'system-ui, -apple-system, "Segoe UI", sans-serif';
    private const SERIF = 'Georgia, "Times New Roman", serif';

    /** @param array<string,string> $variables */
    private function __construct(public string $id, public string $accent, private array $variables) {}

    /** @param array<string,mixed> $presentation Output of the Dendrila presentation resolver. */
    public static function fromPresentation(array $presentation): self
    {
        $id = $presentation['design_style'];
        $defaults = self::PALETTES[$id] ?? self::PALETTES['simple-illustrated'];
        [$paper, $surface, $ink, $accent, $line] = $defaults;
        $tokens = $presentation['css_variables'];
        $structure = $presentation['structure'];

        $paper = self::color($tokens, 'bg', $paper);
        $surface = self::color($tokens, 'surface', $surface);
        $ink = self::color($tokens, 'text', $ink);
        if (!self::readable($ink, $paper, $surface)) {
            $ink = $defaults[2];
            if (!self::readable($ink, $paper, $surface)) {
                [$paper, $surface, $ink] = $defaults;
            }
        }

        $accent = self::color($tokens, 'primary', $accent);
        $accentText = self::color($tokens, 'primary-strong', $accent);
        if (!self::readable($accentText, $paper, $surface)) {
            $accentText = self::readable($accent, $paper, $surface) ? $accent : $ink;
        }
        $onAccent = self::contrast('#ffffff', $accent) >= 4.5 ? '#ffffff' : '#000000';
        $muted = self::color($tokens, 'muted', $id === 'image-forward' ? '#b9c9c8' : '#5d5a55');
        if (!self::readable($muted, $paper, $surface)) {
            $muted = $ink;
        }
        $line = self::color($tokens, 'border', $line);
        $controlLine = self::contrast($line, $surface) >= 3.0 ? $line : $muted;
        $radius = $tokens['--dendrila-radius'] ?? '';

        return new self($id, $accent, [
            '--paper' => $paper,
            '--surface' => $surface,
            '--ink' => $ink,
            '--muted' => $muted,
            '--line' => $line,
            '--admin-control-line' => $controlLine,
            '--admin-color-scheme' => self::contrast('#ffffff', $paper) > self::contrast('#000000', $paper) ? 'dark' : 'light',
            '--admin-accent' => $accentText,
            '--admin-action' => $accent,
            '--admin-on-action' => $onAccent,
            '--focus' => $accentText,
            '--admin-radius' => preg_match('/^(?:0|[0-9]+(?:\.[0-9]+)?rem)$/D', $radius) ? $radius : '0.75rem',
            '--admin-heading' => self::font($tokens, 'heading', $structure['heading_style'] === 'editorial' ? self::SERIF : self::SANS),
            '--admin-body' => self::font($tokens, 'body', $structure['body_style'] === 'editorial' ? self::SERIF : self::SANS),
        ]);
    }

    public function css(): string
    {
        $css = ":root {\n";
        foreach ($this->variables as $name => $value) {
            $css .= "    $name: $value;\n";
        }
        return $css . "}\n";
    }

    private static function color(array $tokens, string $key, string $default): string
    {
        $value = $tokens['--dendrila-color-' . $key] ?? '';
        return is_string($value) && preg_match('/^#[0-9a-f]{6}$/iD', $value) ? $value : $default;
    }

    private static function font(array $tokens, string $key, string $default): string
    {
        $value = $tokens['--dendrila-font-' . $key] ?? '';
        return is_string($value) && preg_match('/^[a-z0-9 ,"-]+$/iD', $value) ? $value : $default;
    }

    private static function readable(string $ink, string $paper, string $surface): bool
    {
        return self::contrast($ink, $paper) >= 4.5 && self::contrast($ink, $surface) >= 4.5;
    }

    private static function contrast(string $a, string $b): float
    {
        $luminance = static function (string $color): float {
            $channels = array_map(static function (string $hex): float {
                $channel = hexdec($hex) / 255;
                return $channel <= 0.04045 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4;
            }, str_split(substr($color, 1), 2));
            return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
        };
        $first = $luminance($a);
        $second = $luminance($b);
        return (max($first, $second) + 0.05) / (min($first, $second) + 0.05);
    }
}
