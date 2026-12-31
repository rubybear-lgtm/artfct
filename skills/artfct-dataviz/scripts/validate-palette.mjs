#!/usr/bin/env node
/**
 * Zero-dependency deterministic CVD, OKLCH, and WCAG contrast palette validator.
 * Matches skills/artfct-dataviz/scripts/validate_palette.py on every gate.
 *
 * Usage:
 *   node validate-palette.mjs --mode light --surface "#fbfaf8" --colors "#0f5ec4,#c84c09,..." [--all-pairs]
 */

import { realpathSync } from "node:fs";
import { pathToFileURL } from "node:url";
import { parseArgs } from "node:util";

const LIGHTNESS_BANDS = {
	light: [0.35, 0.72],
	dark: [0.62, 0.88],
};
const CHROMA_FLOOR = 0.08;
const WCAG_MIN_CONTRAST = 3.0;
const DELTA_E_NORMAL_MIN = 0.09;
const DELTA_E_CVD_MIN = 0.06;

// Machado et al. (2009) severity 1.0 simulation matrices in linear sRGB.
const PROTAN_MATRIX = [
	[0.152286, 1.052583, -0.204868],
	[0.114503, 0.786281, 0.099216],
	[-0.003882, -0.048116, 1.051998],
];

const DEUTAN_MATRIX = [
	[0.367322, 0.860646, -0.227968],
	[0.280085, 0.672501, 0.047413],
	[-0.01182, 0.04294, 0.968881],
];

function parseHex(hex) {
	if (typeof hex !== "string" || !/^#[0-9a-fA-F]{6}$/.test(hex.trim())) {
		return null;
	}

	const s = hex.trim().slice(1);

	return [
		parseInt(s.slice(0, 2), 16) / 255,
		parseInt(s.slice(2, 4), 16) / 255,
		parseInt(s.slice(4, 6), 16) / 255,
	];
}

function srgbToLinear(c) {
	return c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
}

function clamp01(v) {
	return v < 0 ? 0 : v > 1 ? 1 : v;
}

function linearRgbToOklab(r, g, b) {
	const l = 0.4122214708 * r + 0.5363325363 * g + 0.0514459929 * b;
	const m = 0.2119034982 * r + 0.6806995451 * g + 0.1073969566 * b;
	const s = 0.0883024619 * r + 0.2817188376 * g + 0.6299787005 * b;
	const l_ = Math.cbrt(l);
	const m_ = Math.cbrt(m);
	const s_ = Math.cbrt(s);

	return [
		0.2104542553 * l_ + 0.793617785 * m_ - 0.0040720468 * s_,
		1.9779984951 * l_ - 2.428592205 * m_ + 0.4505937099 * s_,
		0.0259040371 * l_ + 0.7827717662 * m_ - 0.808675766 * s_,
	];
}

function simulateCvd(lin, matrix) {
	return [
		clamp01(matrix[0][0] * lin[0] + matrix[0][1] * lin[1] + matrix[0][2] * lin[2]),
		clamp01(matrix[1][0] * lin[0] + matrix[1][1] * lin[1] + matrix[1][2] * lin[2]),
		clamp01(matrix[2][0] * lin[0] + matrix[2][1] * lin[1] + matrix[2][2] * lin[2]),
	];
}

function oklabDistance(a, b) {
	const dL = a[0] - b[0];
	const da = a[1] - b[1];
	const db = a[2] - b[2];

	return Math.sqrt(dL * dL + da * da + db * db);
}

function relativeLuminance(lin) {
	return 0.2126 * lin[0] + 0.7152 * lin[1] + 0.0722 * lin[2];
}

function wcagContrast(linA, linB) {
	const l1 = relativeLuminance(linA);
	const l2 = relativeLuminance(linB);
	const lighter = Math.max(l1, l2);
	const darker = Math.min(l1, l2);

	return (lighter + 0.05) / (darker + 0.05);
}

export function validatePalette({ colors, mode = "light", surface, allPairs = false }) {
	const violations = [];
	const band = LIGHTNESS_BANDS[mode];

	if (!band) {
		return {
			ok: false,
			mode,
			surface: surface ?? null,
			all_pairs: allPairs,
			violations: [{ code: "invalid_mode", message: `Unsupported mode: ${mode}` }],
		};
	}

	const surfaceHex = surface ?? (mode === "dark" ? "#1c1b18" : "#fbfaf8");
	const surfaceSrgb = parseHex(surfaceHex);

	if (!surfaceSrgb) {
		return {
			ok: false,
			mode,
			surface: surfaceHex,
			all_pairs: allPairs,
			violations: [{ code: "invalid_surface", message: `Invalid surface hex: ${surfaceHex}` }],
		};
	}

	const surfaceLin = surfaceSrgb.map(srgbToLinear);

	if (!Array.isArray(colors) || colors.length === 0) {
		return {
			ok: false,
			mode,
			surface: surfaceHex,
			all_pairs: allPairs,
			violations: [{ code: "empty_palette", message: "Palette must contain at least one hex color." }],
		};
	}

	const parsed = [];

	for (let i = 0; i < colors.length; i += 1) {
		const raw = colors[i];
		const srgb = parseHex(raw);

		if (!srgb) {
			violations.push({ code: "invalid_hex", index: i, color: raw, message: `Slot ${i + 1} is not a 6-digit hex color.` });
			continue;
		}

		const lin = srgb.map(srgbToLinear);
		const lab = linearRgbToOklab(lin[0], lin[1], lin[2]);
		const chroma = Math.hypot(lab[1], lab[2]);
		const contrast = wcagContrast(lin, surfaceLin);
		const protanLab = linearRgbToOklab(...simulateCvd(lin, PROTAN_MATRIX));
		const deutanLab = linearRgbToOklab(...simulateCvd(lin, DEUTAN_MATRIX));

		if (lab[0] < band[0] || lab[0] > band[1]) {
			violations.push({
				code: "lightness_out_of_band",
				index: i,
				color: raw,
				lightness: Number(lab[0].toFixed(4)),
				band,
			});
		}

		if (chroma < CHROMA_FLOOR) {
			violations.push({
				code: "low_chroma",
				index: i,
				color: raw,
				chroma: Number(chroma.toFixed(4)),
				min_chroma: CHROMA_FLOOR,
			});
		}

		if (contrast < WCAG_MIN_CONTRAST) {
			violations.push({
				code: "low_contrast",
				index: i,
				color: raw,
				contrast: Number(contrast.toFixed(2)),
				min_contrast: WCAG_MIN_CONTRAST,
			});
		}

		parsed.push({ index: i, color: raw, lab, protanLab, deutanLab });
	}

	const pairs = [];

	if (allPairs) {
		for (let i = 0; i < parsed.length; i += 1) {
			for (let j = i + 1; j < parsed.length; j += 1) {
				pairs.push([parsed[i], parsed[j]]);
			}
		}
	} else {
		for (let i = 0; i + 1 < parsed.length; i += 1) {
			pairs.push([parsed[i], parsed[i + 1]]);
		}
	}

	for (const [a, b] of pairs) {
		const dNormal = oklabDistance(a.lab, b.lab);

		if (dNormal < DELTA_E_NORMAL_MIN) {
			violations.push({
				code: "normal_collision",
				pair: [a.index, b.index],
				colors: [a.color, b.color],
				delta_e: Number(dNormal.toFixed(4)),
			});
		}

		const dProtan = oklabDistance(a.protanLab, b.protanLab);

		if (dProtan < DELTA_E_CVD_MIN) {
			violations.push({
				code: "protanopia_collision",
				pair: [a.index, b.index],
				colors: [a.color, b.color],
				delta_e: Number(dProtan.toFixed(4)),
			});
		}

		const dDeutan = oklabDistance(a.deutanLab, b.deutanLab);

		if (dDeutan < DELTA_E_CVD_MIN) {
			violations.push({
				code: "deuteranopia_collision",
				pair: [a.index, b.index],
				colors: [a.color, b.color],
				delta_e: Number(dDeutan.toFixed(4)),
			});
		}
	}

	return {
		ok: violations.length === 0,
		mode,
		surface: surfaceHex,
		all_pairs: allPairs,
		violations,
	};
}

if (process.argv[1] && import.meta.url === pathToFileURL(realpathSync(process.argv[1])).href) {
	let values;

	try {
		({ values } = parseArgs({
			args: process.argv.slice(2),
			strict: true,
			allowPositionals: false,
			options: {
				mode: { type: "string", default: "light" },
				surface: { type: "string" },
				colors: { type: "string" },
				"all-pairs": { type: "boolean", default: false },
			},
		}));
	} catch (error) {
		console.error(error instanceof Error ? error.message : String(error));
		process.exit(2);
	}

	if (values.mode !== "light" && values.mode !== "dark") {
		console.error(`Invalid --mode value: ${values.mode} (expected light or dark)`);
		process.exit(2);
	}

	if (typeof values.colors !== "string") {
		console.error("Missing required --colors argument.");
		process.exit(2);
	}

	const colors = values.colors
		.split(",")
		.map((s) => s.trim())
		.filter(Boolean);

	const result = validatePalette({
		colors,
		mode: values.mode,
		surface: values.surface,
		allPairs: Boolean(values["all-pairs"]),
	});
	console.log(JSON.stringify(result, null, 2));
	process.exit(result.ok ? 0 : 1);
}
