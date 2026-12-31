#!/usr/bin/env python3
"""Zero-dependency deterministic CVD, OKLCH, and WCAG contrast palette validator.

Matches skills/artfct-dataviz/scripts/validate-palette.mjs on every gate.
"""

from __future__ import annotations

import argparse
import json
import math
import re
import sys

LIGHTNESS_BANDS = {
    "light": (0.35, 0.72),
    "dark": (0.62, 0.88),
}
CHROMA_FLOOR = 0.08
WCAG_MIN_CONTRAST = 3.0
DELTA_E_NORMAL_MIN = 0.09
DELTA_E_CVD_MIN = 0.06

PROTAN_MATRIX = (
    (0.152286, 1.052583, -0.204868),
    (0.114503, 0.786281, 0.099216),
    (-0.003882, -0.048116, 1.051998),
)

DEUTAN_MATRIX = (
    (0.367322, 0.860646, -0.227968),
    (0.280085, 0.672501, 0.047413),
    (-0.011820, 0.042940, 0.968881),
)

HEX_RE = re.compile(r"^#[0-9a-fA-F]{6}$")


def parse_hex(raw: str) -> tuple[float, float, float] | None:
    if not isinstance(raw, str) or not HEX_RE.match(raw.strip()):
        return None
    s = raw.strip()[1:]
    return (
        int(s[0:2], 16) / 255.0,
        int(s[2:4], 16) / 255.0,
        int(s[4:6], 16) / 255.0,
    )


def srgb_to_linear(c: float) -> float:
    return c / 12.92 if c <= 0.04045 else ((c + 0.055) / 1.055) ** 2.4


def clamp01(v: float) -> float:
    return 0.0 if v < 0.0 else (1.0 if v > 1.0 else v)


def cbrt(v: float) -> float:
    return math.copysign(abs(v) ** (1.0 / 3.0), v)


def linear_rgb_to_oklab(r: float, g: float, b: float) -> tuple[float, float, float]:
    l = 0.4122214708 * r + 0.5363325363 * g + 0.0514459929 * b
    m = 0.2119034982 * r + 0.6806995451 * g + 0.1073969566 * b
    s = 0.0883024619 * r + 0.2817188376 * g + 0.6299787005 * b
    l_ = cbrt(l)
    m_ = cbrt(m)
    s_ = cbrt(s)
    return (
        0.2104542553 * l_ + 0.7936177850 * m_ - 0.0040720468 * s_,
        1.9779984951 * l_ - 2.4285922050 * m_ + 0.4505937099 * s_,
        0.0259040371 * l_ + 0.7827717662 * m_ - 0.8086757660 * s_,
    )


def simulate_cvd(
    lin: tuple[float, float, float], matrix: tuple[tuple[float, float, float], ...]
) -> tuple[float, float, float]:
    return (
        clamp01(matrix[0][0] * lin[0] + matrix[0][1] * lin[1] + matrix[0][2] * lin[2]),
        clamp01(matrix[1][0] * lin[0] + matrix[1][1] * lin[1] + matrix[1][2] * lin[2]),
        clamp01(matrix[2][0] * lin[0] + matrix[2][1] * lin[1] + matrix[2][2] * lin[2]),
    )


def oklab_distance(a: tuple[float, float, float], b: tuple[float, float, float]) -> float:
    return math.sqrt((a[0] - b[0]) ** 2 + (a[1] - b[1]) ** 2 + (a[2] - b[2]) ** 2)


def relative_luminance(lin: tuple[float, float, float]) -> float:
    return 0.2126 * lin[0] + 0.7152 * lin[1] + 0.0722 * lin[2]


def wcag_contrast(a: tuple[float, float, float], b: tuple[float, float, float]) -> float:
    l1 = relative_luminance(a)
    l2 = relative_luminance(b)
    return (max(l1, l2) + 0.05) / (min(l1, l2) + 0.05)


def validate_palette(
    colors: list[str],
    mode: str = "light",
    surface: str | None = None,
    all_pairs: bool = False,
) -> dict:
    violations: list[dict] = []
    band = LIGHTNESS_BANDS.get(mode)
    if band is None:
        return {
            "ok": False,
            "mode": mode,
            "surface": surface,
            "all_pairs": all_pairs,
            "violations": [{"code": "invalid_mode", "message": f"Unsupported mode: {mode}"}],
        }

    surface_hex = surface or ("#1c1b18" if mode == "dark" else "#fbfaf8")
    surface_srgb = parse_hex(surface_hex)
    if surface_srgb is None:
        return {
            "ok": False,
            "mode": mode,
            "surface": surface_hex,
            "all_pairs": all_pairs,
            "violations": [{"code": "invalid_surface", "message": f"Invalid surface hex: {surface_hex}"}],
        }
    surface_lin = tuple(srgb_to_linear(c) for c in surface_srgb)

    if not colors:
        return {
            "ok": False,
            "mode": mode,
            "surface": surface_hex,
            "all_pairs": all_pairs,
            "violations": [{"code": "empty_palette", "message": "Palette must contain at least one hex color."}],
        }

    parsed = []
    for i, raw in enumerate(colors):
        srgb = parse_hex(raw)
        if srgb is None:
            violations.append(
                {"code": "invalid_hex", "index": i, "color": raw, "message": f"Slot {i + 1} is not a 6-digit hex color."}
            )
            continue
        lin = (srgb_to_linear(srgb[0]), srgb_to_linear(srgb[1]), srgb_to_linear(srgb[2]))
        lab = linear_rgb_to_oklab(*lin)
        chroma = math.hypot(lab[1], lab[2])
        contrast = wcag_contrast(lin, surface_lin)
        protan_lab = linear_rgb_to_oklab(*simulate_cvd(lin, PROTAN_MATRIX))
        deutan_lab = linear_rgb_to_oklab(*simulate_cvd(lin, DEUTAN_MATRIX))

        if lab[0] < band[0] or lab[0] > band[1]:
            violations.append(
                {
                    "code": "lightness_out_of_band",
                    "index": i,
                    "color": raw,
                    "lightness": round(lab[0], 4),
                    "band": list(band),
                }
            )
        if chroma < CHROMA_FLOOR:
            violations.append(
                {
                    "code": "low_chroma",
                    "index": i,
                    "color": raw,
                    "chroma": round(chroma, 4),
                    "min_chroma": CHROMA_FLOOR,
                }
            )
        if contrast < WCAG_MIN_CONTRAST:
            violations.append(
                {
                    "code": "low_contrast",
                    "index": i,
                    "color": raw,
                    "contrast": round(contrast, 2),
                    "min_contrast": WCAG_MIN_CONTRAST,
                }
            )
        parsed.append({"index": i, "color": raw, "lab": lab, "protan_lab": protan_lab, "deutan_lab": deutan_lab})

    pairs = []
    if all_pairs:
        for i in range(len(parsed)):
            for j in range(i + 1, len(parsed)):
                pairs.append((parsed[i], parsed[j]))
    else:
        for i in range(len(parsed) - 1):
            pairs.append((parsed[i], parsed[i + 1]))

    for a, b in pairs:
        d_normal = oklab_distance(a["lab"], b["lab"])
        if d_normal < DELTA_E_NORMAL_MIN:
            violations.append(
                {
                    "code": "normal_collision",
                    "pair": [a["index"], b["index"]],
                    "colors": [a["color"], b["color"]],
                    "delta_e": round(d_normal, 4),
                }
            )
        d_protan = oklab_distance(a["protan_lab"], b["protan_lab"])
        if d_protan < DELTA_E_CVD_MIN:
            violations.append(
                {
                    "code": "protanopia_collision",
                    "pair": [a["index"], b["index"]],
                    "colors": [a["color"], b["color"]],
                    "delta_e": round(d_protan, 4),
                }
            )
        d_deutan = oklab_distance(a["deutan_lab"], b["deutan_lab"])
        if d_deutan < DELTA_E_CVD_MIN:
            violations.append(
                {
                    "code": "deuteranopia_collision",
                    "pair": [a["index"], b["index"]],
                    "colors": [a["color"], b["color"]],
                    "delta_e": round(d_deutan, 4),
                }
            )

    return {
        "ok": len(violations) == 0,
        "mode": mode,
        "surface": surface_hex,
        "all_pairs": all_pairs,
        "violations": violations,
    }


def main() -> int:
    parser = argparse.ArgumentParser(description="Validate chart palette for CVD safety, OKLCH, and WCAG contrast.")
    parser.add_argument("--mode", default="light", choices=["light", "dark"])
    parser.add_argument("--surface", default=None)
    parser.add_argument("--colors", required=True, help="Comma-separated 6-digit hex colors")
    parser.add_argument("--all-pairs", action="store_true")
    args = parser.parse_args()
    colors = [c.strip() for c in args.colors.split(",") if c.strip()]
    result = validate_palette(colors=colors, mode=args.mode, surface=args.surface, all_pairs=args.all_pairs)
    print(json.dumps(result, indent=2))
    return 0 if result["ok"] else 1


if __name__ == "__main__":
    sys.exit(main())
