import { execFileSync } from "node:child_process";
import fs from "node:fs";
import path from "node:path";
import * as esbuild from "esbuild";
import { minify } from "terser";

const ROOT_DIR = process.cwd();
const CLIENT_ENTRIES_DIR = path.join(ROOT_DIR, "src", "client", "entries");
const PUBLIC_JS_DIR = path.join(ROOT_DIR, "public", "js");
const DIST_JS_DIR = path.join(ROOT_DIR, "dist", "js");

const ENTRY_NAMES = [
	"page-config",
	"main",
	"booking",
	"lightbox",
	"contact",
	"booking-result",
	"registry",
	"guide",
] as const;

const ALL_BROWSER_SCRIPTS = [
	...ENTRY_NAMES.map((name) => `${name}.js`),
	"analytics.js",
	"lang-detect.js",
] as const;

async function buildClientScripts(): Promise<void> {
	fs.mkdirSync(PUBLIC_JS_DIR, { recursive: true });
	fs.mkdirSync(DIST_JS_DIR, { recursive: true });

	for (const entryName of ENTRY_NAMES) {
		const entryPath = path.join(CLIENT_ENTRIES_DIR, `${entryName}.ts`);
		const entrySource = `${fs.readFileSync(entryPath, "utf-8")}\nexport {};\n`;
		const result = await esbuild.build({
			stdin: {
				contents: entrySource,
				resolveDir: CLIENT_ENTRIES_DIR,
				sourcefile: `${entryName}.ts`,
				loader: "ts",
			},
			bundle: true,
			format: "iife",
			target: "es2023",
			platform: "browser",
			charset: "utf8",
			legalComments: "none",
			minify: false,
			write: false,
		});

		const outputFile = result.outputFiles[0];
		if (!outputFile) {
			throw new Error(`No esbuild output generated for ${entryName}`);
		}
		fs.writeFileSync(
			path.join(PUBLIC_JS_DIR, `${entryName}.js`),
			outputFile.text,
			"utf-8",
		);
	}

	// Format compiled public/js/*.js files with Biome so `npm run lint` stays clean
	const biomeBin = path.join(
		ROOT_DIR,
		"node_modules",
		".bin",
		process.platform === "win32" ? "biome.cmd" : "biome",
	);
	if (fs.existsSync(biomeBin)) {
		execFileSync(biomeBin, ["format", "--write", PUBLIC_JS_DIR], {
			stdio: "ignore",
		});
	}

	// Minify all browser scripts into dist/js/ via Terser
	for (const scriptFile of ALL_BROWSER_SCRIPTS) {
		const publicPath = path.join(PUBLIC_JS_DIR, scriptFile);
		const source = fs.readFileSync(publicPath, "utf-8");
		const minified = await minify(source, {
			compress: true,
			mangle: true,
		});
		if (!minified.code) {
			throw new Error(`Terser failed to minify ${scriptFile}`);
		}
		fs.writeFileSync(
			path.join(DIST_JS_DIR, scriptFile),
			minified.code,
			"utf-8",
		);
	}
}

buildClientScripts().catch((err) => {
	console.error("Failed to build client scripts:", err);
	process.exit(1);
});
