// node tests/search-benchmark.mjs cases.json woo-products-url ai-search-url
// Queries are sent to the two endpoints supplied on the command line.
import { readFile } from "node:fs/promises";
import { performance } from "node:perf_hooks";

const [file, wooEndpoint, aiEndpoint] = process.argv.slice(2);
if (!file || !wooEndpoint || !aiEndpoint) {
	throw new Error("Supply a case file, a WooCommerce Store API products URL, and an AI Search /search URL.");
}
const cases = JSON.parse(await readFile(file, "utf8"));
if (!Array.isArray(cases) || cases.length === 0) {
	throw new Error("The benchmark needs at least one case.");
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
		const response = await fetch(url, { ...options, signal: AbortSignal.timeout(15_000) });
		if (!response.ok) {
			throw new Error("HTTP " + response.status);
		}
		const body = await response.json();
		const elapsed = performance.now() - start;
		const rows = engine === "woocommerce" ? body : body.result?.chunks ?? body.chunks;
		if (!Array.isArray(rows)) {
			throw new Error("Unexpected response");
		}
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
			topResult: urls[0] ?? null,
			correct: expected.size ? expected.has(urls[0]) : urls.length === 0,
			zeroResults: urls.length === 0,
			stockMatches,
		};
	} catch (error) {
		return { query: entry.query, type: entry.type, error: error.message };
	}
}

function summarize(rows) {
	const samples = rows.filter(row => !row.error);
	const latencies = samples.map(row => row.latencyMs).sort((a, b) => a - b);
	const percentile = rank => latencies.length ? Math.round(latencies[Math.ceil(latencies.length * rank) - 1]) : null;
	return {
		cases: rows.length,
		errors: rows.length - samples.length,
		topResultRate: samples.length ? samples.filter(row => row.correct).length / samples.length : null,
		zeroResultRate: samples.length ? samples.filter(row => row.zeroResults).length / samples.length : null,
		stockComparisons: samples.filter(row => row.stockMatches !== null).length,
		stockMismatches: samples.filter(row => row.stockMatches === false).length,
		latencyMs: { p50: percentile(.5), p95: percentile(.95), p99: percentile(.99) },
		rows,
	};
}

const woo = [];
const ai = [];
for (const entry of cases) {
	woo.push(await lookup(wooEndpoint, entry, "woocommerce"));
	ai.push(await lookup(aiEndpoint, entry, "ai-search"));
}
const results = { measuredAt: new Date().toISOString(), wooCommerce: summarize(woo), aiSearch: summarize(ai) };
console.log(JSON.stringify(results, null, 2));
if (results.wooCommerce.errors || results.aiSearch.errors) {
	process.exitCode = 1;
}
