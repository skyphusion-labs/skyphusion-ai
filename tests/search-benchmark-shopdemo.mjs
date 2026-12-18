// node tests/search-benchmark-shopdemo.mjs build  https://shop.example  > tests/search-benchmark.shopdemo.json
// node tests/search-benchmark-shopdemo.mjs check  https://shop.example  tests/search-benchmark.shopdemo.json
//
// build: reads the live WooCommerce Store API (GET only) and writes the judged case file.
//   The queries below are written by hand. Every expected URL and stockQuantity is
//   resolved from the API by SKU, never typed. An unknown SKU stops the build.
// check: GETs every distinct expected URL and fails on any answer other than 200.
//   Only the demo store host is contacted. The AI Search endpoint is never an input here (TM-SM1218 S1).
import { readFile } from "node:fs/promises";

const UA = { "User-Agent": "sm1218-search-benchmark", Accept: "application/json" };

// [type, query, SKU list (empty means no match), options]. family: also accept the variation URLs of a variable product.
const SPEC = [
	["exact SKU", "woo-tshirt", ["woo-tshirt"]],
	["exact SKU", "woo-cap", ["woo-cap"]],
	["exact SKU", "woo-polo", ["woo-polo"]],
	["exact SKU", "woo-belt", ["woo-belt"]],
	["exact SKU", "Woo-beanie-logo", ["Woo-beanie-logo"]],
	["exact SKU", "woo-hoodie-with-zipper", ["woo-hoodie-with-zipper"]],
	["exact SKU", "wp-pennant", ["wp-pennant"]],
	["variation SKU", "woo-hoodie-red", ["woo-hoodie-red"]],
	["variation SKU", "woo-hoodie-green", ["woo-hoodie-green"]],
	["variation SKU", "woo-hoodie-blue", ["woo-hoodie-blue"]],
	["variation SKU", "woo-hoodie-blue-logo", ["woo-hoodie-blue-logo"]],
	["variation SKU", "woo-vneck-tee-red", ["woo-vneck-tee-red"]],
	["variation SKU", "woo-vneck-tee-green", ["woo-vneck-tee-green"]],
	["variation SKU", "woo-vneck-tee-blue", ["woo-vneck-tee-blue"]],
	["full name", "Hoodie with Zipper", ["woo-hoodie-with-zipper"]],
	["full name", "Long Sleeve Tee", ["woo-long-sleeve-tee"]],
	["full name", "Beanie with Logo", ["Woo-beanie-logo"]],
	["full name", "Sunglasses", ["woo-sunglasses"]],
	["full name", "WordPress Pennant", ["wp-pennant"]],
	["full name", "Logo Collection", ["logo-collection"]],
	["typo", "hoodie with zipr", ["woo-hoodie-with-zipper"]],
	["typo", "sunglases", ["woo-sunglasses"]],
	["typo", "beenie with logo", ["Woo-beanie-logo"]],
	["typo", "wordpres pennant", ["wp-pennant"]],
	["typo", "longsleve tee", ["woo-long-sleeve-tee"]],
	["attribute", "red hoodie", ["woo-hoodie-red"]],
	["attribute", "green hoodie", ["woo-hoodie-green"]],
	["attribute", "blue hoodie with logo", ["woo-hoodie-blue-logo"]],
	["attribute", "blue v-neck t-shirt", ["woo-vneck-tee-blue"]],
	["attribute", "green v-neck t-shirt", ["woo-vneck-tee-green"]],
	["attribute", "yellow cap", ["woo-cap"]],
	["attribute", "small v-neck t-shirt", ["woo-vneck-tee"], { family: true }],
	["attribute", "large v-neck t-shirt", ["woo-vneck-tee"], { family: true }],
	["use case", "something warm to wear in winter", ["woo-hoodie-with-zipper", "woo-hoodie-with-pocket", "woo-hoodie-with-logo", "woo-hoodie"], { family: true }],
	["use case", "keep my head warm", ["woo-beanie", "Woo-beanie-logo"]],
	["use case", "protect my eyes from the sun", ["woo-sunglasses"]],
	["use case", "hold up my trousers", ["woo-belt"]],
	["use case", "decorate my desk or wall", ["wp-pennant"]],
	["no match", "underwater welding equipment", []],
	["no match", "diesel generator", []],
	["no match", "garden hose reel", []],
	["no match", "wedding dress", []],
];

async function getJson(url) {
	const response = await fetch(url, { headers: UA, signal: AbortSignal.timeout(15_000) });
	if (!response.ok) {
		throw new Error("HTTP " + response.status + " for " + url);
	}
	return response.json();
}

// Managed stock only. "N in stock" gives N. Out of stock gives 0 only when the API also reports
// low_stock_remaining 0, which it does for managed stock. Unmanaged products give no quantity.
function stockOf(item) {
	const match = /^(\d+) in stock$/.exec(item.stock_availability?.text ?? "");
	if (match) {
		return Number(match[1]);
	}
	if (item.is_in_stock === false && item.low_stock_remaining === 0) {
		return 0;
	}
	return null;
}

async function build(host) {
	const base = host.replace(/\/$/, "") + "/wp-json/wc/store/v1/products";
	const products = await getJson(base + "?per_page=100");
	const variations = await getJson(base + "?type=variation&per_page=100");
	const bySku = new Map([...products, ...variations].map(item => [item.sku, item]));
	if (bySku.size !== products.length + variations.length) {
		throw new Error("Duplicate or empty SKUs in the catalog.");
	}
	return SPEC.map(([type, query, skus, options = {}]) => {
		const expected = [];
		let stock = null;
		for (const sku of skus) {
			const item = bySku.get(sku);
			if (!item) {
				throw new Error("SKU not in the Store API: " + sku);
			}
			expected.push(item.permalink);
			if (options.family) {
				for (const variation of variations.filter(row => row.parent === item.id)) {
					expected.push(variation.permalink);
				}
			}
			if (skus.length === 1 && !options.family) {
				stock = stockOf(item);
			}
		}
		return { type, query, ...(Number.isInteger(stock) ? { stockQuantity: stock } : {}), expected: [...new Set(expected)] };
	});
}

async function check(host, file) {
	const origin = new URL(host).origin;
	const cases = JSON.parse(await readFile(file, "utf8"));
	const urls = [...new Set(cases.flatMap(entry => entry.expected))];
	let bad = 0;
	for (const url of urls) {
		if (new URL(url).origin !== origin) {
			console.log("FAIL foreign host " + url);
			bad++;
			continue;
		}
		const response = await fetch(url, { headers: { "User-Agent": UA["User-Agent"] }, signal: AbortSignal.timeout(15_000) });
		if (response.status !== 200) {
			console.log("FAIL " + response.status + " " + url);
			bad++;
		}
		await response.arrayBuffer();
	}
	console.log((bad ? "FAIL" : "OK") + " " + (urls.length - bad) + " of " + urls.length + " distinct expected URLs answered 200 (" + cases.length + " cases)");
	process.exitCode = bad ? 1 : 0;
}

const [mode, host, file] = process.argv.slice(2);
if (mode === "build" && host) {
	const cases = await build(host);
	process.stdout.write("[\n" + cases.map(entry => "  " + JSON.stringify(entry)).join(",\n") + "\n]\n");
} else if (mode === "check" && host && file) {
	await check(host, file);
} else {
	console.error("Usage: search-benchmark-shopdemo.mjs build <store-url> | check <store-url> <cases.json>");
	process.exit(2);
}
