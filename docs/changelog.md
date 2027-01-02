# Changelog, 0.9.4 and older

The entries for newer versions are in `readme.txt`.

## 0.9.4

* Cloudflare can accept an entry and not keep it when an index is made again under a used name. The plugin now checks an index that it makes, or that it accepts for the first time. The check starts about 10 minutes after the run ends, and needs WP-Cron.
* When posts are missing, the plugin stores them again, at most 2 times in 24 hours. Each time spends Workers AI neurons, within the daily embeddings limit.
* The settings screen and `wp skyphusion-ai embed status` show the number of posts that are still not complete after that. To give the site a new index, see docs/embed-cli.md.
* An update from 0.9.3 does not start this check for the index that you use now. If you deleted that index before and made it again under the same name, run `wp skyphusion-ai embed rebuild` once. It stores all posts again and spends neurons.
* For some seconds after an index is made, Cloudflare can refuse a write to it. A run now waits and tries again. It does not count the post as failed.
* The Embeddings settings have a Delete index button with a box to confirm. A message then says what to do next. An index name that is not saved gives a message that says why.
* A move copies posts with more than 20 passages. It names the reason when it stops, and counts the posts that the index did not return in full.
* Related posts work for a post with more than 20 passages. A failed read keeps the saved list.
* No fatal error on WordPress 6.9 with version 0.1.1 to 0.4.1 of the AI plugin. The provider does not register there, and a notice in the admin area says so.
* The daily total of neurons now includes a store that called the model and then failed.
* General upkeep of the index records. A long list of waiting removals is done in parts.

## 0.9.3

* After you update: press Run, or run `wp skyphusion-ai embed run`. Then look above Index name in the Embeddings settings. If the screen says that the name is already in use, remove the assistant Worker if the site has one, save another index name, and press Run again.
* The plugin marks each index that it makes. Before it stores entries, takes an index that is there, moves entries or deletes an index, it checks that the index belongs to this site. If it cannot confirm that, it asks for another index name. Each site needs its own.
* A new index name means that the site stores its content again. That spends Workers AI neurons, within the daily embeddings limit.
* When you delete a post permanently, the plugin checks the images of that post again. It removes the entries of the images that visitors cannot open.
* The records of stored entries hold up better when a save, a run and a move work at the same time.
* After a downgrade to 0.9.1 and an update, the plugin removes every passage that either version recorded.
* A run makes an index again when it was deleted outside the plugin. If the first entries fail just after that, run `wp skyphusion-ai embed retry`.
* A copy of a site has the same mark as the original. Clear the account ID and the token on the copy.
* The limits of these checks are in docs/embed-cli.md, under "Whose index it is".

## 0.9.2

* After you update: deploy the assistant Worker again, clear your page cache, and then press Run or run `wp skyphusion-ai embed run`. Run before you use Reset, because a run records where the entries are. A live Worker keeps its old code until you deploy.
* Until the new deploy, the site does not use the old Worker. It answers on its own, inside the daily neuron budget.
* The settings screen asks you to rebuild the index. A rebuild embeds every included post again and spends Workers AI neurons. Until the rebuild, a page whose address is over 200 characters is missing from search, related pages and the assistant.
* Each stored entry holds the key of its site, and a site shows only its own entries. Give each site its own index name. An index of the same name is used only when it fits the model and is empty or known as this site's.
* A copy of a site, such as a staging copy, on the same Cloudflare account can replace or remove entries of the original. Use another account, or clear the account ID and the token on the copy.
* The Worker answers a chat only for its own site.
* A deploy does not replace the Worker of another site. You can choose to replace it. If another site replaced your Worker, select Forget this Worker.
* A Site Address with letters that are not ASCII now works when PHP has the intl extension. A deploy stops for an address that the Worker cannot check.
* If your site is served on https but its Site Address starts with http, correct the Site Address before you deploy. The deploy stops when the live Worker uses https. A first deploy with http works only on http pages.
* When a deploy gets no clear answer, the settings screen keeps a warning until a good deploy or a removal.
* The Worker makes its request limit key from an IP address only.
* The plugin records the account and the index of each stored entry, and removes an entry from that place. A removal that does not finish is tried again.
* After you change the account or the index, the next run stores the posts again. That spends Workers AI neurons, within the daily embeddings limit.
* Private posts are stored only when the plugin finds no assistant Worker that can read the index. The API token needs the Workers Scripts, Read permission. Without it, new and changed private posts are not stored.
* An upload of an image sends nothing. A run stores new images. An edited or deleted image is checked again or removed.
* A deleted index or turned off embeddings stops a WP-CLI run.
* The plugin suggests privacy policy text while an assistant Worker is saved.
* For scripts: an embeddings request with no reply now returns the error code `cloudflare_ai_embeddings_unreached`. The message is the same.
* For scripts: a run can end with `embed_state=failed` and `embed_failed_in_run=`. New lines are `embed_private=`, `embed_private_in_index=`, `embed_skipped=`, `embed_place_unknown=` and `embed_unremoved_*`. See docs/embed-cli.md.
* Development: the release deploy test no longer depends on the git settings of the person who runs it.

## 0.9.1

* After you update: if you deployed the assistant Worker, deploy it again or remove it. An update does not change a live Worker. If your site uses a full-page cache, clear it.
* Remove the Worker: a new button on the settings screen, and `wp skyphusion-ai worker remove`. It deletes the Worker from your Cloudflare account. Forget this Worker clears only the saved record. Deleting the plugin tries the same removal once. A reset does not run while a Worker is saved.
* The assistant, member search, and related pages check each match for the current reader before they show it. The last assistant result is kept for a signed-in user only. A reload shows a signed-out visitor an empty form.
* A Worker deploy now needs the assistant on, its audience public, and Include private posts off. It waits five minutes after the plugin removes an entry from the index. See "Who can see a match from the stored pages?" in the FAQ.
* The assistant Worker limits the length of a question, the length of an answer, and the number of requests in a minute. Each deploy makes a new secret for the hourly call and stores it as a Worker secret.
* The hourly Worker task now writes empty SEO descriptions. Before, it wrote only image alt text.
* Settings labels are tied to their fields for screen readers.
* The old `cloudflare_ai_search_*` and `cloudflare_ai_provider_*` function names load only when no other plugin defines them.

## 0.9.0

* Search results link the right variation. When a query names a variation SKU, or attribute terms such as a colour that fit exactly one variation, the source link opens that variation. The card shows its SKU, stock status, and count from WooCommerce at the time of the search, as the Publish WooCommerce stock setting allows. With no fit or several fits, the link opens the parent product as before.
* The exact-SKU link for a variation leaves out attributes set to "any".
* Check the connection: the product URL is now optional. The result shows the HTTP status and says whether a result mentions your text. A text-only check needs at least 3 characters. Only an administrator can run the check, and it does not store your query. The check caps the response size and refuses unsafe URLs.
* The readme has a search-only setup guide for a new WooCommerce store: coming soon mode, the stock setting, the endpoint address, the public endpoint rate limit, and the delay before a stock change reaches the index.
* Development: the search benchmark repeats runs, records scores, and has request ceilings. CI answers the merge queue.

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
