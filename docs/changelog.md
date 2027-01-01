# Changelog, 0.8.0 and older

The entries for newer versions are in `readme.txt`.

## 0.8.0

* New setting: Publish WooCommerce stock. Choose Off, Storefront products and variations, or Include hidden products and variations. A new installation starts with Off. An existing site with a saved AI Search address keeps its earlier behavior until you choose a mode.
* The site assistant follows the Publish WooCommerce stock setting. With Off, or for a hidden product, the product card shows no SKU, stock status, or count. When stock is allowed, the card uses current WooCommerce availability.
* Check the connection can check a known product. Enter a product name or SKU and its public URL. The check tells you whether AI Search is reachable and whether it returns that product. Search-only setup does not need a Workers AI token.
* A complete SKU in the WooCommerce product search opens that product. A variation SKU selects its attributes in the product link.
* The assistant announces loading, completion, an empty answer, and a connection error. Keyboard focus stays in place. Focus returns to the earlier control when the search modal closes.
* Deactivation stops the plugin cron jobs. Reactivation resumes an active embedding pass. Uninstall removes local settings, job state, and database cache. It keeps post content, Vectorize data, and deployed Workers.
* Settings labels are translatable.
* CI installs the release archive on WordPress 6.4 with PHP 8.0 and WooCommerce 8.5.2, and on WordPress 7.2 with PHP 8.3 and WooCommerce 11.4.1.

## 0.7.2

* Tested up to WordPress 7.2.
* `wp skyphusion-ai status` prints array settings as JSON. It no longer prints `tool_caps=Array` with a PHP warning.

## 0.7.1

* Settings no longer links to Connectors when WordPress AI Client is absent. Set `CLOUDFLARE_API_KEY` instead.
* WordPress.org assets include the ggc.sh screenshots.
* Most PHPCS indent and spacing debt is cleared.

## 0.7.0

* Upgrading, if you use embeddings: open Settings, then Skyphusion AI. A notice says the stored vectors lack the category and tag line. Press Count the posts to see the cost, then press Rebuild the index. Nothing is embedded again until you press it. `wp skyphusion-ai embed rebuild` does the same.
* Upgrading, if you use the assistant Worker: deploy it again after you change the gateway. The Worker now sends its model calls through the saved gateway.
* The site assistant sends chat calls through AI Gateway when a gateway id is saved. A saved dynamic route sets the chat model. Alt text stays on the vision model.
* Gateway logs keep five fields and name the tool.
* Retry and timeout settings for AI Gateway. A blank field sends no header. Image and speech stay off until you turn them on. The values are cut to fit the 30 second limit of the call. A timeout no longer starts the one hour on the direct API.
* The Worker fills empty text when the gateway route answers in the chat shape. It no longer asks the model again for the same item every hour.
* The embedding run works in small steps. The Run button does one step and WP-Cron does the next. `--batch=N` sets the size. A site with no WP-CLI can call `POST /wp-json/skyphusion-ai/v1/embed/step`.
* Two steps never run at once, so one run is not billed twice. A step that finds another one running says so. A blocked run says it is blocked and how to resume it.
* The settings screen counts the posts in small steps when you press Count the posts. It does not count on page load. Each admin has a count of their own. A count left for an hour is dropped.
* Status, estimate, retry, reconcile, move and related refresh read the posts in batches. A retry stops at the daily embeddings limit.
* The category and tag filter works for real posts and WooCommerce products. A product stores its categories and tags with its vector.
* A block editor save now uses the new categories and tags. A post moved to an excluded category leaves the index.
* A rebuild deletes the vectors of a post that is no longer included.
* A site whose host sets up the Workers AI and Vectorize bindings uses them. Every other site keeps the REST API.
* The editor link box reads the pages 100 at a time. It keeps the list of pages that nothing links to for one day.
* The plugin registers four read-only abilities: search, related pages, member search and status. Related pages return an empty list for a private post, a password post, and an unknown post. A match the caller cannot read is left out.
* The settings screen shows the gateway status. It keeps the saved gateway id while calls use the direct API for one hour.
* `wp skyphusion-ai smoke` checks the WordPress AI Client locally. It sends no request to Cloudflare.
* An optional llms.txt for crawlers. Unticking llms.txt in Settings turns the file off. It is served only at the home path and sends X-Content-Type-Options: nosniff.

## 0.6.3

* The plugin gets the Workers AI token from the WordPress AI Client registry. It does not read the Connectors option.
* The site assistant scripts load as enqueued files. The page has no inline script.
* The streamed assistant answer uses the WordPress HTTP API.
* The External services section names each Cloudflare service, the data it receives, when, and the Cloudflare terms and privacy links.
* The readme no longer says an MCP server is planned.
* The provider id is now `skyphusion-ai`. It was `cloudflare`. Another plugin also registers `cloudflare`. Call `using_provider('skyphusion-ai')`.
* Upgrading from 0.6.2 or earlier: open Settings, then Connectors, and save the token again under Skyphusion AI for Cloudflare. WordPress keeps each token under the provider id, so the old saved token is not used.

## 0.6.2

* The search snippet version is the snippet pin, 0.0.25. It is not the plugin version.
* The embedding form no longer uses a query parameter named exclude for a label. The saved value is unchanged.

## 0.6.1

* The settings screen groups the same controls into panels. A short list of links sits at the top. No field was added.

## 0.6.0

* The site assistant streams its answer when the Worker URL is blank. A saved Worker URL still streams.
* A product answer shows the image, and it links to the product. It adds the SKU, the stock status, and the managed count only when the Publish WooCommerce stock setting allows that product. It does not add the product to the cart.
* The plugin registers one read-only search ability, `skyphusion-ai/search`. See docs/search-ability.md. The call sends no token.
* The site assistant answers from stored pages. You choose who can ask. A saved chat needs consent. A chat longer than ten turns sends one summary of the older turns.
* Posts can be stored in Vectorize as short passages. Related pages can say why they match. A signed-in member in a chosen role can search those pages.
* An hourly job can fill empty alt text and an empty SEO description. One click applies the recommended defaults. Reset clears plugin settings and keeps text already stored on posts.
* The activity log stores each Workers AI call, including a failed call. Site Health tests the connection and the Vectorize index.
* English into the 22 Indian languages uses IndicTrans2. Every other pair uses M2M100.
* The provider id stays cloudflare. The plugin fee stays $0.

## 0.5.3

* The readme says license and color. The chat row says the site assistant streams its answer and cites the product. It does not add the product to the cart.
* The plugin registers one read-only search ability, `skyphusion-ai/search`. See docs/search-ability.md. The call sends no token.
* The plugin records four agent tools next to WooCommerce. See docs/agent-tools.md. This release does not open an MCP server.
* The comparison says the dropdown already shows the product image, with the title and the description. The image is the page image. You do not add a field for it. The description still carries the SKU, the stock status, and the managed count.
* The comparison says you can expand the chat button and the agent calls with Workers AI or with AI Gateway. An MCP server is planned. This release does not open one.

## 0.5.2

* A single product page adds the SKU, the stock status, and the managed stock count to the meta description. The AI Search dropdown quotes that description. A product that does not manage stock gets no count. A variable product prints a count only when the parent manages stock. Variation counts are not added together. A negative count is not printed.
* The readme says how to start the next crawl with Wrangler, and how to add the optional stock_quantity filter. The dropdown does not need that field. `wrangler ai-search update` does not set custom metadata.
* The readme compares this plugin with search plugins, with Tidio for chat, and with AI Engine for agents. This plugin is the search box, the chat button, and the Cloudflare provider on the AI Client. It does not charge a licence for those.

## 0.5.1

* The readme tells you how to add the stock_quantity field on your AI Search instance. You add that field in the Cloudflare account that owns the instance. The plugin already prints the meta tag. Nothing else changed.

## 0.5.0

* Search results print the managed stock count on each product. The sentence is the same "N available." line the product page already uses.
* A product that does not manage stock prints no count. A negative count is not printed. A variable product prints a count only when the parent manages stock. Variation counts are not added together on the search card.
* A single product page adds a stock_quantity meta tag. AI Search reads it only after the instance schema defines that number field. The search snippet still does not display the tag.

## 0.4.1

* The plugin directory is now `skyphusion-ai`, matching the slug the plugin is submitted under. Earlier releases installed to `cloudflare-ai-search`.
* Upgrading from 0.4.0 or earlier: install this release, then remove the old `cloudflare-ai-search` directory from disk. Do NOT use "Delete" in the plugins screen for the old copy, because that runs its uninstall routine and drops the saved settings. Settings live in the database and are not tied to the directory, so a disk removal keeps them.

## 0.4.0

* Every shipped function is named `skyphusion_ai_*`. The old `cloudflare_ai_*` names keep working through shims, so existing snippets and child themes do not break.
* Settings carry forward once on update, so a stored configuration survives the rename instead of reverting to defaults.
* A rejected setting now says which submitted value was rejected and what was kept, instead of failing silently.
* User-facing strings are translatable, and the translation surface is gated so an untranslated string is a test failure rather than a surprise.
* `wp skyphusion-ai` accepts `--accent-color`; `--color` keeps working.
* A variable product no longer reports its parent stock pool as a variation quantity.
* Cloudflare trademark attribution and first-use designation, per Cloudflare's published guidelines.

## 0.3.3

* Grouped products print their children, so AI Search can index them.
* An unknown product type prints a row for itself instead of nothing.
* A malformed product no longer raises a PHP warning on every page view.

## 0.3.2

* The search-results answer caps question length, caches answers, and limits calls per window.
* A repeated question costs no model call and no worker time.
* A failed or empty answer is cached for five minutes.

## 0.3.1

* The plugin documentation uses Simplified Technical English.
* No code changed in this release.

## 0.3.0
* Product pages print variation and stock text as server-rendered HTML inside main, so AI Search can index it without browser rendering.
* Each variation row names its attributes, its SKU when it has one, its price and its stock status. Out of stock rows are kept.
* A negative stock count prints its status without the number.
* The number of variation rows is capped. The filter cloudflare_ai_search_stock_max_variations changes the cap.
* Development files are kept out of distributed archives by .distignore and by .gitattributes export-ignore.

## 0.2.2
* The text domain is skyphusion-ai, matching the permalink to request. Saved settings stay on the same option.
* Search snippet markup is escaped before it is printed. Workers AI error text is escaped before it is thrown.
* A direct request for the WP-CLI file exits.

## 0.2.1
* The plugin name is Skyphusion AI for Cloudflare. The author is Conrad Rockenhaus (skyphusion).
* On a block theme, the search-results answer is inserted in the results block so it stays inside the document.
* Direct requests for the endpoint and route files exit before they define anything.

## 0.2.0
* Register a WordPress AI Client provider for Workers AI text, vision, images, and speech, through AI Gateway when a gateway id is set.
* Link Workers AI, AI Gateway, AI Search, and Connectors from the settings screen.
* Add embeddings and public AI Search helpers for WordPress and WooCommerce.
* Optional AI Search answer above search results, off by default. The helper asks /chat/completions and reads chunks as sources. Search feeds and embeds do not print that answer.

## 0.1.0
* Settings screen, WP-CLI command, search box, keyboard search, and optional chat button.
