<?php

namespace App\Services\Dataviz;

/**
 * Deterministic OKLCH, WCAG contrast, and Machado (2009) CVD palette validator.
 * Mirrors `skills/artfct-dataviz/scripts/validate-palette.mjs` and
 * `validate_palette.py`, asserted against the shared fixture
 * `skills/artfct-dataviz/scripts/fixtures/palette-vectors.json`.
 */
final class ChartPaletteValidator
{
    private const LIGHTNESS_BANDS = [
        'light' => [0.35, 0.72],
        'dark' => [0.62, 0.88],
    ];

    private const CHROMA_FLOOR = 0.08;

    private const WCAG_MIN_CONTRAST = 3.0;

    private const DELTA_E_NORMAL_MIN = 0.09;

    private const DELTA_E_CVD_MIN = 0.06;

    /** Machado et al. (2009) severity 1.0 simulation matrices in linear sRGB. */
    private const PROTAN_MATRIX = [
        [0.152286, 1.052583, -0.204868],
        [0.114503, 0.786281, 0.099216],
        [-0.003882, -0.048116, 1.051998],
    ];

    private const DEUTAN_MATRIX = [
        [0.367322, 0.860646, -0.227968],
        [0.280085, 0.672501, 0.047413],
        [-0.011820, 0.042940, 0.968881],
    ];

    /**
     * @param  list<string>  $colors
     * @return array{ok: bool, mode: string, surface: ?string, all_pairs: bool, violations: list<array<string, mixed>>}
     */
    public static function validate(
        array $colors,
        string $mode = 'light',
        ?string $surface = null,
        bool $allPairs = false,
    ): array {
        $band = self::LIGHTNESS_BANDS[$mode] ?? null;
        if ($band === null) {
            return [
                'ok' => false,
                'mode' => $mode,
                'surface' => $surface,
                'all_pairs' => $allPairs,
                'violations' => [['code' => 'invalid_mode', 'message' => "Unsupported mode: {$mode}"]],
            ];
        }

        $surfaceHex = $surface ?? ($mode === 'dark' ? '#1c1b18' : '#fbfaf8');
        $surfaceSrgb = self::parseHex($surfaceHex);
        if ($surfaceSrgb === null) {
            return [
                'ok' => false,
                'mode' => $mode,
                'surface' => $surfaceHex,
                'all_pairs' => $allPairs,
                'violations' => [['code' => 'invalid_surface', 'message' => "Invalid surface hex: {$surfaceHex}"]],
            ];
        }

        $surfaceLin = array_map(self::srgbToLinear(...), $surfaceSrgb);

        if ($colors === []) {
            return [
                'ok' => false,
                'mode' => $mode,
                'surface' => $surfaceHex,
                'all_pairs' => $allPairs,
                'violations' => [['code' => 'empty_palette', 'message' => 'Palette must contain at least one hex color.']],
            ];
        }

        $violations = [];
        $parsed = [];

        foreach ($colors as $i => $raw) {
            $srgb = self::parseHex($raw);
            if ($srgb === null) {
                $violations[] = [
                    'code' => 'invalid_hex',
                    'index' => $i,
                    'color' => $raw,
                    'message' => 'Slot '.($i + 1).' is not a 6-digit hex color.',
                ];

                continue;
            }

            $lin = array_map(self::srgbToLinear(...), $srgb);
            $lab = self::linearRgbToOklab($lin[0], $lin[1], $lin[2]);
            $chroma = hypot($lab[1], $lab[2]);
            $contrast = self::wcagContrast($lin, $surfaceLin);
            $protan = self::simulateCvd($lin, self::PROTAN_MATRIX);
            $deutan = self::simulateCvd($lin, self::DEUTAN_MATRIX);
            $protanLab = self::linearRgbToOklab($protan[0], $protan[1], $protan[2]);
            $deutanLab = self::linearRgbToOklab($deutan[0], $deutan[1], $deutan[2]);

            if ($lab[0] < $band[0] || $lab[0] > $band[1]) {
                $violations[] = [
                    'code' => 'lightness_out_of_band',
                    'index' => $i,
                    'color' => $raw,
                    'lightness' => round($lab[0], 4),
                    'band' => $band,
                ];
            }

            if ($chroma < self::CHROMA_FLOOR) {
                $violations[] = [
                    'code' => 'low_chroma',
                    'index' => $i,
                    'color' => $raw,
                    'chroma' => round($chroma, 4),
                    'min_chroma' => self::CHROMA_FLOOR,
                ];
            }

            if ($contrast < self::WCAG_MIN_CONTRAST) {
                $violations[] = [
                    'code' => 'low_contrast',
                    'index' => $i,
                    'color' => $raw,
                    'contrast' => round($contrast, 2),
                    'min_contrast' => self::WCAG_MIN_CONTRAST,
                ];
            }

            $parsed[] = [
                'index' => $i,
                'color' => $raw,
                'lab' => $lab,
                'protanLab' => $protanLab,
                'deutanLab' => $deutanLab,
            ];
        }

        $pairs = [];
        $count = count($parsed);
        if ($allPairs) {
            for ($i = 0; $i < $count; $i++) {
                for ($j = $i + 1; $j < $count; $j++) {
                    $pairs[] = [$parsed[$i], $parsed[$j]];
                }
            }
        } else {
            for ($i = 0; $i + 1 < $count; $i++) {
                $pairs[] = [$parsed[$i], $parsed[$i + 1]];
            }
        }

        foreach ($pairs as [$a, $b]) {
            $dNormal = self::oklabDistance($a['lab'], $b['lab']);
            if ($dNormal < self::DELTA_E_NORMAL_MIN) {
                $violations[] = [
                    'code' => 'normal_collision',
                    'pair' => [$a['index'], $b['index']],
                    'colors' => [$a['color'], $b['color']],
                    'delta_e' => round($dNormal, 4),
                ];
            }

            $dProtan = self::oklabDistance($a['protanLab'], $b['protanLab']);
            if ($dProtan < self::DELTA_E_CVD_MIN) {
                $violations[] = [
                    'code' => 'protanopia_collision',
                    'pair' => [$a['index'], $b['index']],
                    'colors' => [$a['color'], $b['color']],
                    'delta_e' => round($dProtan, 4),
                ];
            }

            $dDeutan = self::oklabDistance($a['deutanLab'], $b['deutanLab']);
            if ($dDeutan < self::DELTA_E_CVD_MIN) {
                $violations[] = [
                    'code' => 'deuteranopia_collision',
                    'pair' => [$a['index'], $b['index']],
                    'colors' => [$a['color'], $b['color']],
                    'delta_e' => round($dDeutan, 4),
                ];
            }
        }

        return [
            'ok' => $violations === [],
            'mode' => $mode,
            'surface' => $surfaceHex,
            'all_pairs' => $allPairs,
            'violations' => $violations,
        ];
    }

    /**
     * @return ?array{0: float, 1: float, 2: float}
     */
    private static function parseHex(string $hex): ?array
    {
        $trimmed = trim($hex);
        if (preg_match('/^#[0-9a-fA-F]{6}$/', $trimmed) !== 1) {
            return null;
        }

        return [
            hexdec(substr($trimmed, 1, 2)) / 255.0,
            hexdec(substr($trimmed, 3, 2)) / 255.0,
            hexdec(substr($trimmed, 5, 2)) / 255.0,
        ];
    }

    private static function srgbToLinear(float $c): float
    {
        return $c <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
    }

    private static function clamp01(float $v): float
    {
        return max(0.0, min(1.0, $v));
    }

    private static function cbrt(float $x): float
    {
        return $x < 0.0 ? -((-$x) ** (1.0 / 3.0)) : ($x ** (1.0 / 3.0));
    }

    /**
     * @return array{0: float, 1: float, 2: float}
     */
    private static function linearRgbToOklab(float $r, float $g, float $b): array
    {
        $l = 0.4122214708 * $r + 0.5363325363 * $g + 0.0514459929 * $b;
        $m = 0.2119034982 * $r + 0.6806995451 * $g + 0.1073969566 * $b;
        $s = 0.0883024619 * $r + 0.2817188376 * $g + 0.6299787005 * $b;

        $l_ = self::cbrt($l);
        $m_ = self::cbrt($m);
        $s_ = self::cbrt($s);

        return [
            0.2104542553 * $l_ + 0.7936177850 * $m_ - 0.0040720468 * $s_,
            1.9779984951 * $l_ - 2.4285922050 * $m_ + 0.4505937099 * $s_,
            0.0259040371 * $l_ + 0.7827717662 * $m_ - 0.8086757660 * $s_,
        ];
    }

    /**
     * @param  array{0: float, 1: float, 2: float}  $lin
     * @param  array{0: array{0: float, 1: float, 2: float}, 1: array{0: float, 1: float, 2: float}, 2: array{0: float, 1: float, 2: float}}  $matrix
     * @return array{0: float, 1: float, 2: float}
     */
    private static function simulateCvd(array $lin, array $matrix): array
    {
        return [
            self::clamp01($matrix[0][0] * $lin[0] + $matrix[0][1] * $lin[1] + $matrix[0][2] * $lin[2]),
            self::clamp01($matrix[1][0] * $lin[0] + $matrix[1][1] * $lin[1] + $matrix[1][2] * $lin[2]),
            self::clamp01($matrix[2][0] * $lin[0] + $matrix[2][1] * $lin[1] + $matrix[2][2] * $lin[2]),
        ];
    }

    /**
     * @param  array{0: float, 1: float, 2: float}  $a
     * @param  array{0: float, 1: float, 2: float}  $b
     */
    private static function oklabDistance(array $a, array $b): float
    {
        $dL = $a[0] - $b[0];
        $da = $a[1] - $b[1];
        $db = $a[2] - $b[2];

        return sqrt($dL * $dL + $da * $da + $db * $db);
    }

    /**
     * @param  array{0: float, 1: float, 2: float}  $lin
     */
    private static function relativeLuminance(array $lin): float
    {
        return 0.2126 * $lin[0] + 0.7152 * $lin[1] + 0.0722 * $lin[2];
    }

    /**
     * @param  array{0: float, 1: float, 2: float}  $linA
     * @param  array{0: float, 1: float, 2: float}  $linB
     */
    private static function wcagContrast(array $linA, array $linB): float
    {
        $l1 = self::relativeLuminance($linA);
        $l2 = self::relativeLuminance($linB);

        return (max($l1, $l2) + 0.05) / (min($l1, $l2) + 0.05);
    }
}
