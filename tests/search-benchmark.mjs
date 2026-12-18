// node tests/search-benchmark.mjs [--repeat N] cases.json woo-products-url ai-search-url
// Queries are sent to the two endpoints supplied on the command line.
import { readFile } from "node:fs/promises";
import { performance } from "node:perf_hooks";

// SM-22: both ceilings are checked before the first request.
const MAX_REPEAT = 20;
const MAX_REQUESTS = 500;
const REQUEST_TIMEOUT_MS = 15_000;

function refuse(message) {
	console.error(message);
	process.exit(2);
}

const positional = [];
let repeat = 1;
const args = process.argv.slice(2);
for (let i = 0; i < args.length; i++) {
	const arg = args[i];
	if (arg === "--repeat" || arg.startsWith("--repeat=")) {
		const value = arg === "--repeat" ? args[++i] : arg.slice("--repeat=".length);
		if (!/^[0-9]+$/.test(value ?? "") || Number(value) < 1) {
			refuse("--repeat needs a whole number of 1 or more.");
		}
		repeat = Number(value);
	} else {
		positional.push(arg);
	}
}
const [file, wooEndpoint, aiEndpoint] = positional;
if (!file || !wooEndpoint || !aiEndpoint) {
	refuse("Supply a case file, a WooCommerce Store API products URL, and an AI Search /search URL. Optional: --repeat N.");
}
if (repeat > MAX_REPEAT) {
	refuse("--repeat " + repeat + " is over the maximum of " + MAX_REPEAT + ".");
}
const cases = JSON.parse(await readFile(file, "utf8"));
if (!Array.isArray(cases) || cases.length === 0) {
	refuse("The benchmark needs at least one case.");
}
if (cases.length * repeat > MAX_REQUESTS) {
	refuse(cases.length + " cases times " + repeat + " repeats is over the maximum of " + MAX_REQUESTS + " requests per endpoint.");
}
for (const entry of cases) {
	if (typeof entry.query !== "string" || !entry.query.trim() || typeof entry.type !== "string" || !Array.isArray(entry.expected)) {
		throw new Error("Each case needs a query, a type, and a list of expected product URLs.");
	}
}

function normalize(url) {
	try {
		const address = new URL(url);
		address.hash = "";
		return address.href.replace(/\/$/, "");
	} catch {
		return "";
	}
}

async function lookup(endpoint, entry, engine) {
	const url = new URL(endpoint);
	const headers = { Accept: "application/json" };
	let options = { headers };
	if (engine === "woocommerce") {
		url.searchParams.set("search", entry.query);
		url.searchParams.set("per_page", "10");
	} else {
		headers["Content-Type"] = "application/json";
		options = {
			...options,
			method: "POST",
			body: JSON.stringify({ messages: [{ role: "user", content: entry.query }] }),
		};
	}

	const start = performance.now();
	try {
		const response = await fetch(url, { ...options, signal: AbortSignal.timeout(REQUEST_TIMEOUT_MS) });
		if (!response.ok) {
			throw new Error("HTTP " + response.status);
		}
		const body = await response.json();
		const elapsed = performance.now() - start;
		const rows = engine === "woocommerce" ? body : body.result?.chunks ?? body.chunks;
		if (!Array.isArray(rows)) {
			throw new Error("Unexpected response");
		}
		// AI Search /search returns chunks[].score, a number from 0 to 1.
		const topScore = engine === "ai-search" && Number.isFinite(rows[0]?.score) ? rows[0].score : null;
		const urls = [...new Set(rows.map(row => normalize(row.permalink ?? row.item?.key ?? row.url)).filter(Boolean))];
		const expected = new Set(entry.expected.map(normalize));
		const indexedQuantity = rows[0]?.item?.metadata?.stock_quantity;
		const stockMatches = engine === "ai-search" && expected.has(urls[0]) &&
			Number.isInteger(entry.stockQuantity) && Number.isInteger(indexedQuantity)
			? entry.stockQuantity === indexedQuantity
			: null;
		return {
			query: entry.query,
			type: entry.type,
			latencyMs: elapsed,
			// TM-SM1218 S6: a URL is printed only when it is in the case's expected set; any other result is a count.
			topResult: expected.has(urls[0]) ? urls[0] : null,
			resultCount: urls.length,
			correct: expected.size ? expected.has(urls[0]) : urls.length === 0,
			zeroResults: urls.length === 0,
			topScore,
			stockMatches,
		};
	} catch (error) {
		return { query: entry.query, type: entry.type, error: error.message };
	}
}

function scoreRange(samples) {
	const scores = samples.map(row => row.topScore).filter(Number.isFinite);
	return scores.length ? { n: scores.length, min: Math.min(...scores), max: Math.max(...scores) } : null;
}

function summarize(rows) {
	const samples = rows.filter(row => !row.error);
	const latencies = samples.map(row => row.latencyMs).sort((a, b) => a - b);
	const percentile = rank => latencies.length ? Math.round(latencies[Math.ceil(latencies.length * rank) - 1]) : null;
	return {
		cases: cases.length,
		repeat,
		samples: rows.length,
		errors: rows.length - samples.length,
		topResultRate: samples.length ? samples.filter(row => row.correct).length / samples.length : null,
		zeroResultRate: samples.length ? samples.filter(row => row.zeroResults).length / samples.length : null,
		stockComparisons: samples.filter(row => row.stockMatches !== null).length,
		stockMismatches: samples.filter(row => row.stockMatches === false).length,
		topScore: scoreRange(samples),
		latencyMs: { p50: percentile(.5), p95: percentile(.95), p99: percentile(.99) },
		rows,
	};
}

const woo = [];
const ai = [];
for (let run = 1; run <= repeat; run++) {
	for (const entry of cases) {
		woo.push({ run, ...await lookup(wooEndpoint, entry, "woocommerce") });
		ai.push({ run, ...await lookup(aiEndpoint, entry, "ai-search") });
	}
}
const results = { measuredAt: new Date().toISOString(), wooCommerce: summarize(woo), aiSearch: summarize(ai) };
console.log(JSON.stringify(results, null, 2));
if (results.wooCommerce.errors || results.aiSearch.errors) {
	process.exitCode = 1;
}
