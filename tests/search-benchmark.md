# Search benchmark

Copy search-benchmark.example.json. Add a published product and a purchasable variation with known SKUs to a fixture catalog. Replace the example URLs, search terms, and quantities with values from that catalog. Include a known miss. Run the test once for a baseline and again after a known stock change and the next Cloudflare sync.

```sh
node tests/search-benchmark.mjs [--repeat N] cases.json 'https://shop.example/wp-json/wc/store/v1/products' 'https://example.search.ai.cloudflare.com/search'
```

The script calls the WooCommerce Store API and the Cloudflare public search endpoint once per case, once per repeat. AI Search requests use the instance allowance. Use an approved fixture and budget. Record the plugin ref, endpoint settings, test location, and time when you changed the stock. A returned quantity is compared only when the fixture gives an expected WooCommerce count and the first matching Cloudflare result includes numeric stock metadata. Use the first report that shows the new count to bound index delay. Repeat the case set before drawing conclusions from percentiles.

## Repeats

`--repeat N` runs the whole case set N times. The default is 1. The percentiles use every sample. The report gives `cases`, `repeat`, and `samples` (cases times repeats, errors included) for each engine. Read the sample size before you trust p95 or p99. With fewer than 20 samples, p95 is close to the maximum.

The script refuses to start, before the first request, when `--repeat` is over 20 or when cases times repeats is over 500. These are the constants `MAX_REPEAT` and `MAX_REQUESTS` in the script. Each request times out after 15 seconds.

## Scores

Each AI Search row has `topScore`. It is `chunks[].score` of the first chunk, a number from 0 to 1 (Cloudflare AI Search search response, https://developers.cloudflare.com/ai-search/api/search/workers-binding/). The summary has `topScore` with `n`, `min`, and `max`. Use the scores of the no-match cases to see where a threshold would sit. The script applies no threshold. A row without a numeric score has `topScore: null`.

## Reading the report

- An error is an error row. It has `error` and no `zeroResults`. It counts in `errors`, not in the rates, and the script exits 1. An error is never a zero-result row.
- `stockComparisons: 0` means stock was not measured. It does not mean no mismatch. Only `stockComparisons` above 0 gives `stockMismatches` any meaning.

## Demo store case file

`search-benchmark.shopdemo.json` is the judged set for the `shopdemo` store (WooCommerce sample catalog, 18 products, 2 variable). It holds only the public demo hostname. The AI Search URL is never in it; pass that on the command line.

Expected URLs and `stockQuantity` come from the live Store API, never by hand. The queries are written by hand in `search-benchmark-shopdemo.mjs`, which resolves each target by SKU and stops on an unknown SKU. A variation case names the purchasable variation URL. `stockQuantity` is left out for unmanaged stock.

```sh
# rebuild (GET only), then check that every expected URL answers 200
node tests/search-benchmark-shopdemo.mjs build https://shopdemo-sm1218.pftest-75dlo.site > tests/search-benchmark.shopdemo.json
node tests/search-benchmark-shopdemo.mjs check https://shopdemo-sm1218.pftest-75dlo.site tests/search-benchmark.shopdemo.json
```

Rebuild after the catalog or its stock changes, and read the diff.

## Result rows print no unexpected URLs

A row's `topResult` is the top URL only when it is in the case's expected set. Otherwise it is `null`. `resultCount` is the number of distinct URLs returned.
