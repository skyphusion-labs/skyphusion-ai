// node tests/search-benchmark-test.mjs
// Runs search-benchmark.mjs against two loopback stub servers. No network.
import assert from "node:assert/strict";
import { spawn } from "node:child_process";
import { mkdtemp, readFile, writeFile, rm } from "node:fs/promises";
import http from "node:http";
import { tmpdir } from "node:os";
import path from "node:path";
import { fileURLToPath } from "node:url";

const script = path.join(path.dirname(fileURLToPath(import.meta.url)), "search-benchmark.mjs");
const hits = { woo: 0, ai: 0 };
const product = "https://catalog.example/product/linen-shirt/";

function stub(kind) {
	return http.createServer((request, response) => {
		hits[kind]++;
		let body = "";
		request.on("data", chunk => body += chunk);
		request.on("end", () => {
			const query = kind === "woo" ? new URL(request.url, "http://x").searchParams.get("search") : JSON.parse(body).messages[0].content;
			response.setHeader("Content-Type", "application/json");
			if (query === "boom") {
				response.statusCode = 500;
				response.end("{}");
			} else if (kind === "woo") {
				response.end(JSON.stringify([{ permalink: product }]));
			} else {
				response.end(JSON.stringify({ result: { chunks: [{ score: 0.61, item: { key: product, metadata: { stock_quantity: 7 } } }] } }));
			}
		});
	});
}

const listen = server => new Promise(resolve => server.listen(0, "127.0.0.1", () => resolve(`http://127.0.0.1:${server.address().port}/x`)));
const woo = stub("woo");
const ai = stub("ai");
const wooUrl = await listen(woo);
const aiUrl = await listen(ai);
const dir = await mkdtemp(path.join(tmpdir(), "sb-test-"));

async function writeCases(list) {
	const file = path.join(dir, "cases.json");
	await writeFile(file, JSON.stringify(list));
	return file;
}

function run(args) {
	hits.woo = hits.ai = 0;
	return new Promise(resolve => {
		const child = spawn(process.execPath, [script, ...args], { stdio: ["ignore", "pipe", "pipe"] });
		let out = "";
		let err = "";
		child.stdout.on("data", chunk => out += chunk);
		child.stderr.on("data", chunk => err += chunk);
		child.on("close", code => resolve({ code, out, err }));
	});
}

try {
	const good = [{ type: "exact", query: "SHIRT-01", expected: [product] }, { type: "typo", query: "lnen shirt", expected: [product] }];
	const goodFile = await writeCases(good);

	let result = await run([goodFile, wooUrl, aiUrl]);
	let report = JSON.parse(result.out);
	assert.equal(result.code, 0, result.err);
	assert.equal(report.aiSearch.repeat, 1);
	assert.equal(report.aiSearch.samples, 2);
	assert.equal(report.aiSearch.rows[0].topScore, 0.61);
	assert.deepEqual(report.aiSearch.topScore, { n: 2, min: 0.61, max: 0.61 });
	assert.equal(report.wooCommerce.rows[0].topScore, null);
	console.log("PASS single run default, score recorded");

	result = await run(["--repeat", "5", goodFile, wooUrl, aiUrl]);
	report = JSON.parse(result.out);
	assert.equal(result.code, 0, result.err);
	assert.equal(report.aiSearch.samples, 10);
	assert.equal(report.aiSearch.cases, 2);
	assert.equal(report.aiSearch.repeat, 5);
	assert.equal(hits.ai, 10);
	assert.equal(hits.woo, 10);
	console.log("PASS --repeat 5 sends 10 requests per endpoint");

	result = await run(["--repeat", "21", goodFile, wooUrl, aiUrl]);
	assert.notEqual(result.code, 0);
	assert.equal(hits.ai + hits.woo, 0);
	console.log("PASS repeat ceiling refused before any request");

	const many = Array.from({ length: 30 }, (_, i) => ({ type: "t", query: "q" + i, expected: [product] }));
	result = await run(["--repeat", "20", await writeCases(many), wooUrl, aiUrl]);
	assert.notEqual(result.code, 0);
	assert.equal(hits.ai + hits.woo, 0);
	console.log("PASS cases times repeats ceiling refused before any request");

	for (const bad of ["0", "-1", "2.5", "abc"]) {
		result = await run(["--repeat", bad, goodFile, wooUrl, aiUrl]);
		assert.notEqual(result.code, 0, "repeat " + bad);
		assert.equal(hits.ai + hits.woo, 0);
	}
	console.log("PASS invalid repeat values refused");

	result = await run(["--repeat", "2", await writeCases([...good, { type: "err", query: "boom", expected: [] }]), wooUrl, aiUrl]);
	report = JSON.parse(result.out);
	assert.equal(result.code, 1);
	assert.equal(report.aiSearch.errors, 2);
	const errorRow = report.aiSearch.rows.find(row => row.query === "boom");
	assert.match(errorRow.error, /HTTP 500/);
	assert.equal(errorRow.zeroResults, undefined);
	console.log("PASS error stays an error row and exits 1");

	// S6: an expected top result prints its URL; an unexpected one prints only a count.
	const other = "https://catalog.example/product/other/";
	result = await run([await writeCases([{ type: "hit", query: "a", expected: [product] }, { type: "miss", query: "b", expected: [other] }, { type: "none", query: "c", expected: [] }]), wooUrl, aiUrl]);
	report = JSON.parse(result.out);
	for (const engine of [report.aiSearch, report.wooCommerce]) {
		assert.equal(engine.rows[0].topResult, product.replace(/\/$/, ""));
		assert.equal(engine.rows[0].resultCount, 1);
		assert.equal(engine.rows[1].topResult, null);
		assert.equal(engine.rows[1].resultCount, 1);
		assert.equal(engine.rows[2].topResult, null);
		assert.equal(engine.rows[2].resultCount, 1);
	}
	assert.ok(!result.out.includes(other), "an unexpected URL must not appear in the output");
	console.log("PASS unexpected top result prints a count, not a URL");

	// The committed demo case file: shape, coverage, and nothing that is not the demo store (TM-SM1218 S1).
	const demoText = await readFile(path.join(path.dirname(script), "search-benchmark.shopdemo.json"), "utf8");
	const demo = JSON.parse(demoText);
	assert.ok(demo.length >= 30, "at least 30 cases");
	const types = new Set(demo.map(entry => entry.type));
	for (const type of ["exact SKU", "variation SKU", "full name", "typo", "attribute", "use case", "no match"]) {
		assert.ok(types.has(type), "case type " + type);
	}
	const urls = demo.flatMap(entry => entry.expected);
	assert.ok(urls.every(url => new URL(url).origin === "https://shopdemo-sm1218.pftest-75dlo.site"), "only the demo host");
	assert.ok(urls.some(url => url.includes("attribute_pa_")), "variation URLs are present");
	assert.ok(demo.filter(entry => entry.type === "variation SKU").every(entry => entry.expected.length === 1 && entry.expected[0].includes("attribute_pa_")), "variation SKU cases name the variation URL");
	assert.ok(demo.filter(entry => entry.type === "no match").every(entry => entry.expected.length === 0));
	assert.ok(!/search\.ai\.cloudflare|autorag|"endpoint"/i.test(demoText), "no AI Search endpoint in the case file");
	console.log("PASS demo case file shape, coverage and host");
} finally {
	woo.close();
	ai.close();
	await rm(dir, { recursive: true, force: true });
}
