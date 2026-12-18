# Search benchmark

Copy search-benchmark.example.json. Add a published product and a purchasable variation with known SKUs to a fixture catalog. Replace the example URLs, search terms, and quantities with values from that catalog. Include a known miss. Run the test once for a baseline and again after a known stock change and the next Cloudflare sync.

```sh
node tests/search-benchmark.mjs cases.json 'https://shop.example/wp-json/wc/store/v1/products' 'https://example.search.ai.cloudflare.com/search'
```

The script calls the WooCommerce Store API and the Cloudflare public search endpoint once per case. AI Search requests use the instance allowance. Use an approved fixture and budget. Record the plugin ref, endpoint settings, test location, and time when you changed the stock. A returned quantity is compared only when the fixture gives an expected WooCommerce count and the first matching Cloudflare result includes numeric stock metadata. Use the first report that shows the new count to bound index delay. Repeat the case set before drawing conclusions from percentiles.
