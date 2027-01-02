# Skyphusion AI for Cloudflare

[Install from WordPress.org](https://wordpress.org/plugins/skyphusion-ai/) or from a [GitHub release zip](https://github.com/skyphusion-labs/skyphusion-ai/releases). Current release: **0.9.10**.

This is a free GPL WordPress plugin for Cloudflare® [Workers AI](https://developers.cloudflare.com/workers-ai/), [AI Gateway](https://developers.cloudflare.com/ai-gateway/), and [AI Search](https://developers.cloudflare.com/ai-search/).

## Why it exists

Other plugins did not meet the need. The harness should not be a paid product of its own. You already have a Cloudflare account. You should put AI Search and agent calls on WordPress or WooCommerce without a second vendor fee.

The plugin fee is $0. It talks to Cloudflare services only. The plugin sends nothing to Skyphusion. Cloudflare free plans work. Past those plan limits, you pay Cloudflare. See [Cost](#cost) for the numbers.

## What you get

1. **Search for visitors.** A search box, plus Ctrl+K or Command+K keyboard search. An optional chat button is off until you turn it on. Connect search from **Settings, then Skyphusion AI**. You can set the same options with WP-CLI.
2. **A provider for WordPress and WooCommerce.** The WordPress AI Client provider id is `skyphusion-ai`. It covers text, vision, JSON, tools, images, and speech. Plugin code can also call embeddings and the public AI Search endpoint. This plugin does not take over another provider that already exists. Ask for Cloudflare with `using_provider( 'skyphusion-ai' )`.
3. **Optional site tools.** Store embeddings in your Vectorize index. Add related pages, member search, and a site assistant. Fill empty alt text and empty SEO descriptions. Use translation and internal-link suggestions. Each stays off until an admin turns it on.

The plugin also registers four read-only abilities: `skyphusion-ai/search`, `skyphusion-ai/related`, `skyphusion-ai/member-search`, and `skyphusion-ai/status`. Steps are in `docs/search-ability.md`. Install the WordPress MCP Adapter when a client should call them. This plugin does not open an MCP server.

The comparison tables below cover search, chat, and agents against plugins that charge for each job.

## The token stays off the page

The search box is Cloudflare's own snippet. The page does not contain an API token. Workers AI reads the `CLOUDFLARE_API_KEY` environment variable first. It then tries a PHP constant of the same name. It falls back to the token from **Settings, then Connectors**, when that screen exists. This plugin does not store the token. The Skyphusion AI screen says which source is in use. It does not show the token. It does not link to Connectors when that page is missing.

The license is GPL-2.0-or-later. The plugin needs WordPress 6.4 and PHP 8.0. The AI Client provider registers on WordPress 7.0 and later. It needs the text and image generation interfaces to be present. Search and the embeddings helper still run without those interfaces.

Deactivating the plugin clears its WordPress cron jobs and keeps its settings and embedding progress. Reactivating resumes an active embedding pass. Deleting the plugin clears its local settings, the API token saved for it in **Settings, then Connectors**, job state, and database cache. Cache entries held only by an external object cache expire on its own schedule. Existing post text, post metadata, the Connectors credentials of other providers and Vectorize data stay in place. Deleting the plugin tries once to remove the assistant Worker, and the Worker stays when that try fails. See [docs/worker.md](docs/worker.md). A plugin update, a reset or a changed setting does not change a live Worker. On a network, that try removes the Worker of one site only. Deleting the plugin clears the same data on each site, up to 1000 sites in about 20 seconds. Sites that it did not reach keep their settings, events and saved API token. A site where another copy of the plugin is active keeps all its data. If a must-use plugin loads another copy, see the limits in docs/worker.md.

## Connect a site

1. In the Cloudflare dashboard, create an AI Search instance that crawls the site. Turn on the public endpoint.
2. In WordPress, open **Settings, then Skyphusion AI**.
3. Paste the endpoint address (`https://something.search.ai.cloudflare.com/`) and save.
4. Choose the search box, the keyboard search, and the chat button. Save again.
5. Open **Check the connection**. Enter a product name or SKU. Press **Check search**. Add the public product URL to match one exact page. Leave both fields blank to check reachability.

Search-only setup needs no Workers AI token. The search box uses the public endpoint only. Add a Workers AI token when you enable a feature that needs it. Then save the account ID first, and set the token after it. Connectors refuses a good token when the plugin has no account ID.

### Before the first crawl (new WooCommerce store)

A new store has three settings that change what the crawler sees. Set them before the first crawl.

- Turn off WooCommerce "coming soon" (WooCommerce, then Settings, then Site visibility). While it is on, the crawler indexes a placeholder page.
- Set **Publish WooCommerce stock** to visible on the Skyphusion AI screen. The default is off. While it is off, the pages print no stock and the index has no stock.
- Look at **Discourage search engines** (Settings, then Reading). Leave it off on a live store. It did not block the AI Search crawl in our test.

A product that WooCommerce hides from the catalog is still crawled by its URL. Its stock is not published in visible mode.

### The endpoint address

The address has this form: `https://<public_endpoint_id>.search.ai.cloudflare.com/`. The id appears after you first turn on the public endpoint. It does not change later.

### What the check tells you

One click sends one search to your endpoint. The result shows two things:

1. Whether AI Search was reachable, with the HTTP status. HTTP 200 means reachable. A 200 reply does not prove that the index holds your products.
2. Whether the product you named came back in the results.

If AI Search is reachable but the product is missing, look at the crawl status (below) and try again after the next sync. Only an administrator can run the check. It does not store your query text. The page shows a fixed message, never the reply from Cloudflare.

### Public access, limits, and crawl status

- The public endpoint answers anyone who has the address. Make only pages you want searchable part of the index.
- Set a rate limit in the [public endpoint settings](https://developers.cloudflare.com/ai-search/configuration/retrieval/public-endpoint/). The default is 60 requests a minute. Above that, Cloudflare returns HTTP 429. The check reports a 429 as a rate limit. Wait and try again.
- Each search uses your [AI Search allowance](https://developers.cloudflare.com/ai-search/platform/limits-pricing/). The check uses one search.
- Find the crawl status in the Cloudflare dashboard. Open AI Search, then your instance, then the Jobs tab. It lists each sync and its result.
- A stock change reaches the index only at the next sync. In our test it took 65 minutes with a sync interval of 3600 seconds. For this reason, the result cards show stock from WooCommerce, not from the index.

### Search results

Search results stay as WordPress or WooCommerce left them by default. They change once you turn on **Show an AI Search answer above WordPress and WooCommerce search results**. That switch is off by default. Visitors never see a failed request. The search results page lists the pages under the sentence. A page with an address is a link. A page with no address stays as text. The cart and checkout stay quiet when that option is on. The settings screen and `wp skyphusion-ai status` show how many searches used AI Search or the site results.

**Search results needs chat on the public endpoint.** The site calls `/chat/completions` on your endpoint. Turn on chat in the public endpoint settings in Cloudflare. Without it, no answer shows.

Know the risk before you turn it on:

- The public endpoint has no login. Anyone who has the address can run answers on your Cloudflare account.
- The search box, keyboard search, and the chat button put the address in your store pages.
- A chat request can name a [model](https://developers.cloudflare.com/ai-search/configuration/models/). The caller chooses it. The model in your instance settings does not limit a stranger.
- The plugin daily neuron budget does not count these calls.

Set these limits in Cloudflare:

1. Connect an AI Gateway to your AI Search instance.
2. Add [AI Gateway policies](https://developers.cloudflare.com/ai-gateway/features/policies/) that allow only your chosen models and cap the spend per day. After the first policy, the gateway blocks each request that no policy matches. So include every model that your instance uses.
3. Set a low rate limit on the public endpoint.

A spend cap is not exact. Cloudflare says that the cost is an estimate, and requests at the same time can go past the cap. A model with no known price does not count. A cached reply is not checked against the cap. If the gateway cannot check a policy, it allows the request. We did not test this setup.

The assistant Worker is a second public address with its own limits. See [docs/worker.md](docs/worker.md).

## Screenshots

Shots from a local sample store on plugin 0.9.8, and the site assistant shot on 0.9.9. The account ID and the search address are placeholders.

![Skyphusion AI settings with placeholder search address and account ID](.wordpress-org/screenshot-1.png)

*Settings, then Skyphusion AI. Paste the AI Search address and the account ID. Save the account ID before you save the token on Connectors. The values shown are placeholders.*

![Site assistant settings](.wordpress-org/screenshot-2.png)

*Site assistant settings. It is off until you turn it on. A deployed Worker does not apply blocked topics, the safety check, extra instructions, or the daily limits.*

![Product page Stock block with SKU](.wordpress-org/screenshot-3.png)

*A product page prints stock as plain text when Publish WooCommerce stock is on. A new install has it off.*

![Embeddings section with Count the posts](.wordpress-org/screenshot-4.png)

*Embeddings. Related posts stay off until you turn them on. A run sends post text to Workers AI and stores vectors in your Vectorize index.*

The same screen links to Workers AI, AI Gateway, and AI Search. It links to both the dashboard and the docs. Paste the account id there. The account id is 32 hex characters.

Leave the gateway blank to call `api.cloudflare.com` directly. Set a gateway id to send model calls through that gateway. Chat calls go to `gateway.ai.cloudflare.com`. Embedding, text tool, image and speech calls go to `api.cloudflare.com` and name the gateway in a header. If the gateway refuses a call with a refusal code, calls of that kind go direct to Workers AI for one hour and the screen says so. Chat calls also do this when the connection fails with no reply. A timeout does not. A direct call gets no log, cache, rate limit, guardrail or spend rule of the gateway. A rate limit or a model error does not start that hour. An empty gateway id stays on api.cloudflare.com. The AI Gateway field also shows which calls use the gateway, the fallback state, the dynamic route, and prompt logging. The Log prompts choice applies only to calls that use the gateway. For embedding calls, the plugin and the Worker ask AI Gateway not to store the text. AI Gateway can still keep a log entry with no text. A Logpush job on the gateway exports the encrypted text of the model calls that go through it, whatever the choice is. The log names the tool. With a dynamic route saved, an image failure does not start the hour. A saved dynamic route sends text and chat calls on the chat path. The model id is dynamic/ plus the route. Image, speech, and embeddings stay on the run route. The PHP assistant and the AI Client share the chat path. The assistant Worker uses that gateway after you deploy it. A blank gateway id clears the Worker gateway option on the next deploy. The screen says when the live Worker is behind the saved gateway settings. Vectorize stays on the Vectorize binding. Text calls on the Worker use a saved dynamic route. Embeddings on the Worker stay on the embedding model. Retry and timeout headers stay blank until you set them. Image and speech calls do not send those headers until you opt in.

Turn on **Publish /llms.txt for AI crawlers** when you want `/llms.txt`. The file is llms.txt at the home address. A file of that name in another folder is not served. The file names the site, the home URL, and the AI Search address when set. It is off by default. It does not edit posts.

Save the account ID first. Then set the Workers AI API token. Connectors refuses a good token when the plugin has no account ID. Prefer **Settings, then Connectors**, when that screen exists (WordPress 7.0 and the AI Client). Or set `CLOUDFLARE_API_KEY` in the environment or as a PHP constant. You can put the account id in front of the token as `account-id:api-token`. Only the token half is sent. The plugin accepts `CLOUDFLARE_ACCOUNT_ID` from the environment, then from a PHP constant, when the setting is empty. The settings screen does not link to Connectors when that page is missing.

On the Connectors screen, Connected does not mean that Cloudflare accepted the token. The check of a token that you type there tests only its form: it is not empty, it has no space, and an account ID is known. It sends no request to Cloudflare.

With `CLOUDFLARE_API_KEY` set and an account ID known, that screen shows Connected, also when no token is saved there. **Remove** deletes only the saved token. The screen then says that the provider is disconnected, but Workers AI stays connected through `CLOUDFLARE_API_KEY`, and the screen shows Connected again after a reload. A token that you save there is kept, but it is not used while `CLOUDFLARE_API_KEY` is set.

Put the search box in one spot with the shortcode `[cloudflare_ai_search]`. Then set placement to "Only where I place the shortcode".

A published post can be stored in Cloudflare Vectorize. Press Count the posts on the settings screen to see passages, neurons, days, and stored dimensions before the first run. The count reads the posts in small steps, so a large store does not slow the screen. A post that did not change is not sent again. A password-protected post is left out. An editor can leave one post out. The embeddings daily limit does not stop the other tools. Deleting the plugin removes the saved choice and leaves the index in the Cloudflare account. The same jobs run from WP-CLI, and the commands are in docs/embed-cli.md.

The plugin records the account and the index that accept or may hold each stored entry, and it removes an entry from that place. It sends a delete only for the account that is saved now. The settings screen and `wp skyphusion-ai embed status` count the hidden or deleted posts that wait, and they give the id of each other account. After you save another account or index, the next run stores the posts in the new place. That uses Workers AI neurons, within the daily embeddings limit. Version 0.9.1 and earlier did not record the place. The plugin shows those records as place not known. A run reads them by id in the index in use now, 20 posts in one request, and records the ones that it finds. A removal for such a record reads first and deletes only what it finds. Limits: an entry that the read does not find stays counted, and the plugin does not remove it until the account and index that hold it are saved. A reset, a rebuild, or a changed setting does not delete entries. A hidden or deleted post is removed, or waits to be removed, also when no index is set up. Delete index finishes the records for that account and index only, not the records with no known place. An entry with no recorded place is looked for only in an index that this site knows as its own. Before the plugin stores text in an index or deletes an index, it checks that the index belongs to this site. If it cannot confirm that, save another index name. Each site needs its own. Limit: the check reads at most 40 entries of an index that version 0.9.2 or earlier made, so it can miss another site. See docs/embed-cli.md for all limits. After an update from 0.9.1, press Run before you use Reset, because a run records the places.

A signed-in member in a chosen role can search those stored pages with `[skyphusion_ai_member_search]`. The result is a list of pages. It is not a generated answer. A logged-out visitor keeps the normal search and spends nothing. A repeated search is remembered for one hour. The same list can sit above the normal search for those members.

A single post or product can list related pages. The list uses the stored vectors. A page view does not call the model. The settings screen has a switch for this list. The shortcode is `[skyphusion_ai_related]`.

The assistant, member search, and related pages check each match before they show it. The post must exist, have no password, and be public or readable by the current user. An attachment has the password of its parent. An image of a post in the trash is not stored or shown. When you edit, attach or detach an image, the plugin checks that image again. An upload sends nothing. A run stores new images. When you delete an image permanently, the plugin removes its stored entry. An image that the plugin removed is stored again when you save it or rebuild the index. A post type that visitors cannot view is not stored. When you save a post and visitors can no longer open it, the plugin also removes its stored images. When you delete a post permanently, WordPress moves its images to the parent of that post. The plugin removes them from the index when visitors cannot open that parent. A match shows the title and address that the post has now. A match that the plugin cannot check is not shown. A result for one signed-in user is not shown to another user. The site keeps the last assistant result of a signed-in user for two minutes. It does not keep one for a signed-out visitor, so a reload shows that visitor an empty form.

The assistant Worker cannot check who reads an answer. The plugin deploys it only when the assistant is on, its audience is public, Include private posts is off, and the site records name no hidden stored post. The plugin reads those records. It does not read the index. A deploy that finds hidden posts removes them and stops. A deploy also stops for five minutes after a removal, and while a removal has not finished. The plugin tries that removal again, at most 20 entries in one run. An index that no longer exists has nothing to remove. The plugin accepts only the Cloudflare reply that names a missing or deleted index. On an install that uses the bridge token, the plugin cannot read that reply, so a deploy stays blocked. The plugin keeps each unfinished removal with its account and index. A removal for an earlier index of the saved account still goes to that index. A removal for another account waits until you save that account. Neither one stops a deploy for the place in use now. The daily task and each run try the waiting removals again. A removal that fails goes to the back of the list. A deploy also stops when an edited public post could not be stored again. The message then gives that cause. You cannot turn on Include private posts while a Worker is saved. Limit: these rules are checked at deploy time. An update or a setting change does not change a live Worker. Deploy it again, or remove it. To remove it, select Remove the Worker. If you cannot reach that Worker, or it is already deleted, use Forget this Worker. That does not stop a live Worker. Before you include private posts, check in the Cloudflare dashboard that the Worker is deleted.

A copy of a site, such as a staging copy, has the records of the original. When the Site Address is not the confirmed one, the plugin is on hold: it changes no index entry and no Worker at Cloudflare until an administrator says if the address changed or if the site is a copy. Until then, a hidden or deleted post stays in the answers of the old index. A site with no index, no Worker and no record of them is not asked. The hold does not protect every copy. A copy with the same Site Address, or with an earlier version of the plugin, is not on hold. It can replace and remove entries of the original, and a copy with the same address can remove its Worker. Before you use such a copy, clear the account ID and the token on it. See [docs/embed-cli.md](docs/embed-cli.md#a-copy-of-a-site-or-a-changed-address) for the two answers and the other limits.

Private posts are stored only when the plugin finds no assistant Worker that can read this index. The check reads only the Worker named `skyphusion-ai` on this account. Another Worker, or a person with the API token, can read the index. A private entry that was stored before another site deployed a Worker can stay for up to one day. The daily task needs WP-Cron. Before the plugin stores a post that is not public, it reads the Worker settings on the account. It stores the post when the account has no `skyphusion-ai` Worker, or when that Worker serves another site and reads a different index. If the plugin cannot check, it does not store the post. The API token needs the Workers Scripts, Read permission for this check. With no permission, private entries that are already stored stay in the index, and the settings screen says so. A daily task removes them when it can see that a Worker reads the index. A stored public post that becomes private is removed at its save when the plugin sees such a Worker.

The settings screen lists searches that found no page. The words stay in this site's database. An IP address is not stored. A repeat from the same visitor within one hour is skipped. Rows older than 90 days are removed. An admin can ask once for a topic to write.

The site assistant finds the pages that match a question and lists them. It sends the text model the question and the titles of those pages. It does not send the text of the pages. So an answer can hold facts that are not on your site. Check the listed pages. It is off until you turn it on. You can deploy an assistant Worker from this screen, or with `wp skyphusion-ai worker deploy`. A blank address keeps the PHP call and streams the answer. The page does not show the token. A saved address streams from that Worker when it was deployed by this version or a later one, for the present Site Address. The Worker also finds the pages and asks the site each hour for the next empty text. When no page matches, it says so and does not call the text model. When it cannot search, it says so and gives no answer. A live Worker does this only after you deploy it again. See `docs/worker.md`. Signed-in people with one capability can ask. You can open it to every visitor instead. The chat button stays as it is. A saved chat needs the visitor to agree. An IP address is not stored. A deployed Worker reads the visitor's IP address and gives it to Cloudflare Workers rate limiting on your account for 60 seconds. It does not write it to storage or to a log. The rate limit is not a spend cap. A product answer shows the image, and it links to the product. It adds the SKU, the stock status, and the managed count only when the Publish WooCommerce stock setting allows that product. It does not add the product to the cart. The assistant on your site stops when the daily neuron budget is spent. It can also stop at its own daily limit. That limit does not stop the other tools. Zero means this job has no limit of its own. A deployed Worker is outside that budget and has no daily limit. An assistant Worker does not apply every setting of the site. It does not apply blocked topics, the check of the question, extra instructions, Turnstile, the daily neuron budget, the daily assistant limits, a saved assistant prompt or saved chats. See `docs/worker.md`.

While a Worker is saved, the plugin adds suggested text to the privacy policy guide, under **Settings, then Privacy**. Check the text and edit it before you publish it.

An hourly job can fill empty alt text and an empty SEO description. It is off until you turn it on. It does not replace text you wrote. It writes the field used by Yoast, Rank Math, All in One SEO, or SEOPress. It stops when the daily neuron budget is spent. Each hour continues until the empty fields are done or today's backfill limit is reached. That limit does not stop the other tools. The SEO job sends the title and the page text. It skips a page with fewer than 40 characters of text. It cuts the text at 6000 characters. The alt text job reads the image. A decorative image is marked and the alt field stays empty.

A theme or plugin can translate one string with `skyphusion_ai_translate()`, and the call stops when the daily neuron budget is spent. See `docs/translate.md`.

The post editor can suggest an internal link when the phrase is already in the post. It can also suggest a return link when this title is already a whole word in another published post or page. Neither page is changed. The same screen lists published posts and pages that nothing links to. Outbound suggestions still use the stored vectors. The editor does not call the model.

The settings screen lists each prompt this plugin sends. You can reset one prompt. A test runs one call and shows the neuron cost. Developers can replace the text with the `skyphusion_ai_prompt` filter. The empty text job, the site assistant, the link chat, and the search list use the saved text. The translation helper does not send its instruction.

If the box does not appear, check the site's content security policy. It has to allow `https://*.search.ai.cloudflare.com` for scripts and connections.

## WordPress and WooCommerce

With an AI Search address set, a complete SKU in the WooCommerce product search opens the product result. A variation SKU selects its attributes in the product link when that variation can be bought. The site assistant reads the SKU, status, and managed stock from WooCommerce when it can load the cited product. It follows the Publish WooCommerce stock setting. When that setting hides a product, the assistant shows no SKU, status, or count for it. The Cloudflare dropdown still quotes the crawled product page.

```php
wp_ai_client_prompt( 'Write a product summary.' )->using_provider( 'skyphusion-ai' );

$vectors = skyphusion_ai_provider_embeddings( array( 'linen shirt' ) );

$answer = skyphusion_ai_query( 'shipping times' );
```

`skyphusion_ai_provider_embeddings()` returns a list of vectors, or a `WP_Error`. That error message never includes the token. The model is `@cf/baai/bge-large-en-v1.5`.

`skyphusion_ai_query()` posts to the public `{endpoint}/chat/completions` address. It returns `answer` and `sources`, or a `WP_Error`. It does not send a token. `{endpoint}/search` returns pages and no sentence. The connection check uses that path. `cloudflare_ai_search_query()` still calls the same helper.

WooCommerce code that calls `wp_ai_client_prompt()` can use the same provider. The shop already shows the search box when the public endpoint is set.

To publish stock, open Settings, then Skyphusion AI. Set **Publish WooCommerce stock** to **Storefront products and variations**. Product pages then print stock as text. Each variation names its attributes, its SKU, its price, and its stock. A simple product names its stock. The text sits in the page itself. A crawler that does not run JavaScript can index it.

The storefront mode follows WooCommerce visibility, including the setting to hide out-of-stock items. A new installation starts with stock publishing off. An existing installation with a saved AI Search address keeps the previous behavior until you choose a mode. That behavior includes hidden products and variations. Use `wp skyphusion-ai set --stock-mode=visible` to switch to storefront mode.

The plugin prints the section inside `main`, once per request. On a block theme it sits next to the add to cart form. On a classic theme it goes on `woocommerce_single_product_summary`. The section does not turn on browser rendering, image indexing, OCR, or query rewriting.

The plugin reads at most 100 variations per page, because each row costs one product load. Raise the cap on a store that needs every row indexed:

```php
add_filter( 'cloudflare_ai_search_stock_max_variations', fn() => 400 );
```

The visible strings go through `__()` and `_n()` on the `skyphusion-ai` text domain. Those strings are `Stock`, `In stock.`, `Out of stock.`, `On backorder.`, `SKU %s.` and the unit count. The `cloudflare-ai-search-stock` class name does not, because a stylesheet and a crawler match on it.

Search results print that same count on each product. The line is `N available.` It is printed only when the product manages stock and the count is a whole number of zero or more. A product that does not manage stock prints nothing. A negative count is not printed. The class is `cloudflare-ai-search-stock-count`.

A variable product that manages stock at the parent uses the parent count. When each variation manages its own stock, the search card does not add those counts together. That total is not the quantity of any one variation. The product page already lists each variation with its own count.

The search box is Cloudflare's snippet. The card shows the product image, the title, and the product page meta description. The image is the page image. The snippet already quotes it. You do not add a field for the image. This plugin does not draw the dropdown, and the snippet does not draw its own stock line. On a single product page this plugin adds the SKU, the stock status, and the managed stock count to that description. Rank Math and Yoast both receive it. A product that does not manage stock gets the SKU and the status, and no count. A variable product adds a count only when the parent manages stock. Variation counts are not added together. A negative count is not printed. Zero is printed.

The dropdown shows the new sentence after the next crawl. A browser refresh does not start that crawl. You do not add a custom field for this sentence. The description is already one of the fields the snippet quotes.

A single product page prints `<meta name="stock_quantity" content="N">` in the page head. The plugin prints that tag only when the product manages stock and the count is a whole number of zero or more. A product that does not manage stock prints no tag.

AI Search does not read the tag until you add the field on the instance. You do this in the Cloudflare account that owns the instance. The plugin cannot do it. The plugin has no token for that account.

1. In WooCommerce, open the product. Turn on stock management. Enter the quantity. Save the product.
2. In the Cloudflare dashboard, go to AI, then AI Search, then your instance.
3. Open Parser options, then Custom metadata. These controls are in the instance settings.
4. Add a field. Set the name to `stock_quantity`. Set the type to `number`. Keep every field you already have.
5. Save. Cloudflare indexes the site again. This is not instant.

An instance allows five custom fields. This field uses one of them. The name is stored in lowercase. Do not use the names `timestamp`, `folder`, or `filename`.

The search box does not show this field. The field is a filter on the search API. The SKU, the status, and the count that the dropdown quotes are in the meta description, not in this field. The product page also prints the same facts as text inside `main`.

If you set the field with the API, add this object to `custom_metadata` together with the fields you already have:

```json
{ "field_name": "stock_quantity", "data_type": "number" }
```

Do not send this object as the only field. That removes the other fields. Cloudflare documents the control at https://developers.cloudflare.com/ai-search/configuration/indexing/metadata/ and the page tag at https://developers.cloudflare.com/ai-search/configuration/data-source/website/custom-metadata/.

### Crawl the new sentence

Install this plugin, then crawl the site again. The dropdown keeps the old sentence until that crawl finishes.

In the Cloudflare dashboard, open the instance and choose Sync index. The same job from Wrangler, logged into the account that owns the instance:

```bash
npx wrangler ai-search jobs create your-instance
npx wrangler ai-search jobs list your-instance
```

Replace `your-instance` with the instance name. The namespace defaults to `default`. The job is not instant. A new job can be started every 30 seconds. The commands are documented at https://developers.cloudflare.com/ai-search/wrangler-commands/ (that page was updated on 2026-07-08).

### Wrangler and the stock filter

`npx wrangler ai-search update` does not set custom metadata. Do not use it to add `stock_quantity`.

The create command does, and only when you are creating the instance. Repeat every field you want to keep. Five is the maximum.

```bash
npx wrangler ai-search create your-instance --custom-metadata title:text --custom-metadata description:text --custom-metadata image:text --custom-metadata stock_quantity:number
```

Do not create a second instance to add this one field. On an instance you already have, use the dashboard or the API object above. You still do not need this field for the dropdown.

The default text model is `@cf/meta/llama-3.3-70b-instruct-fp8-fast`. A prompt that includes an image uses `@cf/mistralai/mistral-small-3.1-24b-instruct` first. Settings, then Skyphusion AI, has one picker for writing, vision, image, speech, and embeddings. The plugin reads the account's model list and keeps that list for 12 hours. A failed read keeps these built-in ids. An empty picker uses the built-in id for that job. A light model is optional. Titles, excerpts, meta descriptions, moderation, and alt wording use it when it is set. Leave it empty and the writing model stays in use. A model the editor already picked stays that model. The field does not fill in a model on its own. A model id that is not in the built-in list and not on the account list is refused with the same catalog error as before. `@cf/meta/llama-3.2-11b-vision-instruct` needs a one-time `{"prompt":"agree"}` request on that model before it will answer. It does not take tools or JSON.

The default image model is `@cf/black-forest-labs/flux-1-schnell`, and it takes a JSON prompt. FLUX.2 dev and FLUX.2 klein 4B are also listed. Their docs say multipart. This plugin still sends a JSON prompt. So only those two fail if Cloudflare rejects it.

Speech is `@cf/deepgram/aura-1` (MP3). Voices: angus, asteria, arcas, orion, orpheus, athena, luna, zeus, perseus, helios, hera, stella.

## Command line

`wp skyphusion-ai` writes the same option the dashboard saves. A later save in **Settings, then Skyphusion AI** shows those values.

```bash
wp skyphusion-ai status
wp skyphusion-ai smoke
wp skyphusion-ai llms 1
wp skyphusion-ai set --endpoint=https://abc.search.ai.cloudflare.com/ --accent-color=#1B3A32 --chat=0
wp skyphusion-ai set --account-id=0123456789abcdef0123456789abcdef --gateway-id=store --lead-search=0
```

Flags:

- `--endpoint`, `--placeholder`, `--accent-color`, `--max-results`
- `--search-bar`, `--modal`, `--chat`, `--hide-checkout`, `--hide-branding`, `--lead-search`
- `--placement`, which takes `top` or `shortcode`
- `--theme`, which takes `auto`, `light`, or `dark`
- `--account-id`, `--gateway-id`

Use `0` or `1` for the on and off flags. Omitted flags stay as they are.

`--accent-color` is the option that sets the accent color. An old script that passes `--color=<hex>` still works, with a warning. WP-CLI uses `--color` as its own global flag, so `wp help` does not list it for this command. Use `--accent-color`. If you give both, `--accent-color` wins.

The search box only lists pages. The chat button answers in a sentence. It uses more of the Cloudflare allowance. Leave `--chat=0` unless that cost is accepted.

## Cost

This plugin does not charge a price. There is no subscription. The figures below are Cloudflare's. They were on the pages linked at the end of this section on 2027-01-01. Confirm them on those pages before you budget. Cloudflare can change them.

### Cloudflare free plans and their limits

You need a Cloudflare account. Free plans work.

**Workers AI.** Both Workers Free and Workers Paid include 10,000 neurons a day. The count resets at 00:00 UTC. On Workers Free, past 10,000 neurons the next Workers AI call fails until the next day. There is no overage price on Free. Upgrade to Workers Paid if you need more. On Workers Paid, past 10,000 neurons you pay $0.011 per 1,000 neurons. Some models need a paid billing method even when neurons remain. Check the Workers AI pricing page for that list.

**AI Search.** Each month an account includes 5 million ingestion tokens. It also includes 10 GB-month of storage. It includes 1,000 semantic queries and 1,000 full-text queries. Image-processing tokens share the ingestion allotment. Past those caps, Cloudflare bills the rates in the table. Embedding and reranking inside AI Search are included. They do not also appear on the Workers AI bill. Generation does. The chat button and the search-results answer are generation. Query rewriting and any external model are generation too.

A small catalog can stay inside those four AI Search caps. That shop adds $0 of AI Search usage for crawl and search. The public search box that only lists pages is not a PHP neuron call in this plugin.

### What this plugin budgets

The plugin stops Workers AI at a daily neuron budget. The default is 10,000 neurons, matching the free allocation. Settings, then Skyphusion AI, can raise it. The settings screen and the admin bar show today's total. The plugin mails the site admin once at 80% and once at 100%, each UTC day. On a later UTC month it mails the previous month's neurons and calls, once. That mail is the stored totals. It has no prompt and no IP address. A month with no stored use sends nothing. A repeated prompt is answered from memory for 10 minutes and costs no neurons. A regenerate asks again. The public search box is not cached. The cache key has no IP address. At the budget, the next Workers AI call stays on the site until 00:00 UTC. You can instead send a plain text call to the cheapest priced model on the account. Backfill, embeddings, the site assistant, translation, vision, images, and speech still pause. A deployed assistant Worker is outside this budget. Each tool can have its own daily limit. Zero means that tool has no limit of its own. Embeddings start at 3,000 neurons. The site assistant starts at 1,000 neurons, and that limit counts only while the assistant is on. A tool at its limit stops. The other tools continue. The screen shows today's use for each tool. It warns when those limits, including the backfill limit while that job is on, add up to more than the daily budget. The totals do not store an IP address. The public search box and the chat button are not in this total and they are not in the tool limits. PHP does not see those calls. The AI Search instance rate limit remains their cap. A search-results answer is counted when Cloudflare reports neurons or tokens. A missing figure does not stop that answer. The call ceiling on that answer stays. The admin bar says free next to 10000 when no budget is saved. After a call, an editor can see the feature, the model, the neurons, and the time. The receipt does not store an IP address.

The default text model is `@cf/meta/llama-3.3-70b-instruct-fp8-fast`, at $0.293 per million input tokens and $2.253 per million output tokens. The embeddings helper uses `@cf/baai/bge-large-en-v1.5` at $0.204 per million input tokens. That embeddings call is Workers AI. It is separate from the embeddings AI Search runs while it indexes.

| meter | included | this plugin | marginal |
| --- | --- | --- | --- |
| Plugin price | | no subscription | $0 |
| AI Search ingestion | 5 million tokens / month | a crawl of the catalog | $0.75 / million tokens past the cap |
| AI Search image processing | shares the ingestion cap | off unless you enable OCR | $0.50 / million tokens extra |
| AI Search storage | 10 GB-month | the indexed pages | $2.00 / GB-month past the cap |
| AI Search semantic, vector, or hybrid query | 1,000 / month | one per search | $0.75 / 1,000 past the cap |
| AI Search full-text query | 1,000 / month | one per keyword search | $0.10 / 1,000 past the cap |
| Workers AI Neurons | 10,000 / day | chat and the search-results answer | $0.011 / 1,000 past the daily cap |
| Default text model | the Neuron cap above | `@cf/meta/llama-3.3-70b-instruct-fp8-fast` | $0.293 / $2.253 per million input / output tokens |
| Embeddings helper | the Neuron cap above | `@cf/baai/bge-large-en-v1.5` | $0.204 per million input tokens |

**At rest, with no crawl and no query, and with the index inside the included 10 GB, the AI Search marginal cost is $0.** The search box sends no API token. The token for Workers AI stays in the site owner's Cloudflare account. Nothing is sent to Skyphusion.

## Compared with other plugins

Prices below were read on 2026-10-25 from each vendor's own page, and checked again the same day. They are introductory or listed prices, in the currency that page uses, and they renew on that vendor's terms. Confirm them before you budget.

This plugin is the harness for three jobs: search, chat, and the AI Client. It does not charge a license for any of them. The other rows are plugins that sell one of those jobs, plus AIPCF, which is also a Cloudflare provider. A blank cell means that page did not say.

### Search

These plugins are keyword or instant search. They are not Cloudflare AI Search.

| plugin | license | what a result shows |
| --- | --- | --- |
| SearchWP Standard | $99 for the first year, renewal $199, 1 site | the pricing page does not list SKU or stock |
| SearchWP Pro | $199 for the first year, renewal $399, 3 sites. WooCommerce product data is on this tier | the pricing page does not list a stock count |
| SearchWP All Access | $399 for the first year, renewal $699, up to 100 sites. Includes WPFilters | the pricing page does not list a stock count |
| FiboSearch | free. Pro is $59, $99, or $249 for the first year, for 1 site (10,000 products), 3 sites (50,000 each), or 25 sites (150,000 each). Renewals are 15% off: $50.15, $84.15, and $211.65 | the pricing page lists image, price, and SKU. It does not list a stock count |
| Relevanssi | free. Premium is €100 per year, or €335 once. Unlimited sites. The page says prices exclude tax | the buy page does not list SKU or a stock count |
| YITH WooCommerce Ajax Search | a free plugin, plus a premium license. The product page did not print a price | the Free vs Premium table lists an optional price, SKU, and stock line in YITH's own results |
| Skyphusion AI | $0 | the card shows the product image, the title, and the description. The image is the page image. The description carries the SKU, the stock status, and the managed count. The search results page also prints the managed count |

### Chat

The chat button in this plugin is the Cloudflare snippet. It answers in a sentence from the indexed site. That answer is generation, so it spends Workers AI Neurons. The button is off until you turn it on. It is not a staff inbox. It has no seats, no tickets, and no handoff to a person. The chat button is AI Search. It does not use this gateway id. Other code calls the Cloudflare provider for text, vision, JSON, tools, images, speech, and embeddings. Leave the gateway id blank to call `api.cloudflare.com`. Set a gateway id to send those calls through that gateway. `skyphusion_ai_provider_run_url()` returns the direct address. A call built from that address alone does not use the gateway.

| plugin | license | what the visitor gets |
| --- | --- | --- |
| Tidio | Free is $0, with 50 billable conversations and 10 seats. Starter is $24.17 a month on annual billing, for 100 conversations. Growth starts at $49.17 a month, from 250 conversations. Plus starts at $300 a month plus usage. Premium did not print a price. Lyro, the AI agent, starts at $32.50 a month for 50 AI conversations. The first 50 Lyro conversations are one-off, not a monthly allowance | live chat, tickets, and an AI agent that can hand the thread to a person. Tidio ships a WordPress plugin. This is a help desk |
| AIPCF | the plugin is free. The plugin page lists no paid tier. The site assistant spends neurons on your Cloudflare account | a chat that answers from the site's posts and pages. It is off until you turn it on. It is not a help desk |
| Skyphusion AI | $0 for the plugin. Generation uses the Neuron cap above, then $0.011 per 1,000 Neurons | one chat button and a sentence from the index. The site assistant streams its answer. A product answer shows the image, and it links to the product. It adds the SKU, the stock status, and the managed count only when the Publish WooCommerce stock setting allows that product. No inbox and no add to cart. The plugin does not send the site to another company |

### Agents

The agent harness in WordPress is the AI Client. This plugin registers the provider id `skyphusion-ai`. A caller can ask for text, vision, JSON, tools, images, or speech. Embeddings are a separate helper. The call is `using_provider('skyphusion-ai')`. You can expand those calls the same way, with Cloudflare Workers AI or with Cloudflare AI Gateway. Leave the gateway id blank to call `api.cloudflare.com`. Set a gateway id to send them through that gateway. If the gateway refuses a call with a refusal code, calls of that kind go direct for one hour. Chat calls also do this when the connection fails with no reply. A timeout does not. A saved gateway id adds five fields to each Workers AI log. The fields are the site, the feature, the model, the user id, and the tool. A visitor has an empty user id. The prompt is not a field. A direct call to api.cloudflare.com does not add the fields. The assistant Worker sends the same five fields after you deploy a gateway id. This plugin does not edit posts and it does not install other plugins. The four agent tools sit next to WooCommerce in docs/agent-tools.md. You still do not pay a plugin fee to make the Cloudflare call. Cloudflare free plans work. Past those plans, you pay Cloudflare.

| plugin | license | what the agent can do |
| --- | --- | --- |
| AI Engine (Meow Apps) | the plugin is free. Pro is $69 a year for 1 site, $99 for 5 sites, or $179 for 20 sites. Lifetime is $499 for 5 sites, $799 for 20, $999 for 500, or $1,699 for 2,500. You still pay the model vendor. The Pro page says a refund is available within 14 days | a chatbot, and, on Pro, MCP so Claude or ChatGPT can act on the site. Pro also lists embeddings, AI forms, and voice |
| AIPCF | the plugin is free. The plugin page lists no paid tier. You use your own Cloudflare account. Cloudflare free plans include 10,000 neurons a day. Past that, you pay Cloudflare. The readme also offers Qdrant and PostgreSQL as places to store embeddings | a Cloudflare provider for the WordPress AI Client. It needs WordPress 7.0 and PHP 8.2. It writes titles, excerpts, meta descriptions, and alt text, and a background job fills empty fields. It also has embeddings, a site assistant, related posts, and member search. The page lists version 1.11.2 |
| Skyphusion AI | $0 for the plugin. Workers AI rates are in the table above. Embeddings stay in Cloudflare Vectorize. The plugin does not send the site to another company | the Cloudflare provider those calls use. You can expand them with Workers AI or with AI Gateway. Tools are part of the provider |

Sources: <https://developers.cloudflare.com/ai-search/platform/limits-pricing/> (page updated 2026-11-17, read 2027-01-01), <https://developers.cloudflare.com/workers-ai/platform/pricing/> (page updated 2026-12-23, read 2027-01-01), <https://searchwp.com/pricing/>, <https://fibosearch.com/pricing/>, <https://www.relevanssi.com/buy-premium/>, <https://yithemes.com/themes/plugins/yith-woocommerce-ajax-search/>, <https://www.tidio.com/pricing/>, <https://meowapps.com/products/ai-engine-pro/>, <https://wordpress.org/plugins/aipcf-ai-provider-for-cloudflare/>.

## External services

- AI Search. The browser loads the snippet from the public endpoint address you paste. The site sends a question to `{endpoint}/search` when you check the connection. `skyphusion_ai_query()` and the search-results switch send the question to `{endpoint}/chat/completions`. No API token is sent. Search feeds and embeds do not print the answer.
- Workers AI and AI Gateway. Prompts, images, speech text, and embedding texts go to `api.cloudflare.com`. With a gateway id set, chat calls go to `gateway.ai.cloudflare.com`. The other model calls still go to `api.cloudflare.com` and name the gateway. The request carries the API token as a bearer token. Account ids and gateway ids are not secrets. The plugin reads that token from `CLOUDFLARE_API_KEY` in the environment first. It then tries a PHP constant of the same name. The last source is the token that the AI Client passes to the provider. WordPress reads it from Settings, then Connectors, or from `SKYPHUSION_AI_API_KEY`. The plugin does not read the saved Connectors option itself. The Skyphusion AI screen says which of those is in use. It does not show the token. The assistant Worker calls Workers AI on the AI binding. A deploy sends the saved gateway id. Vectorize does not use the gateway. The Worker has no API token.

## Directory

The display name is Skyphusion AI for Cloudflare. Submit it under the permalink `skyphusion-ai`. That permalink is permanent, and it must not begin with `cloudflare`. The text domain is `skyphusion-ai`, the same as that permalink.

The settings page slug stays `cloudflare-ai-search`. The saved option is `skyphusion_ai_settings`. An install that has only `cloudflare_ai_search_settings` is copied to `skyphusion_ai_settings` on the first request after an update. Until that copy, a read uses the old key. A save on the settings screen writes the new key. `wp skyphusion-ai` writes it too. `Contributors` in readme.txt stays the wordpress.org username `skyphusion`.

## Develop

```bash
php tests/endpoint-test.php
```

The test does not need WordPress. It defines ABSPATH before it loads the endpoint and route files, so their direct-access guards stay in place. It checks the AI Search address, the Workers AI and AI Gateway URLs, the credential split, and the response parsers. It uses stand-in account ids and tokens, never a real secret.

The test also covers the stock text builder. It checks the row wording. It checks that an out-of-stock variation survives. It checks that a negative quantity prints its status without a count. It checks that a translated label really goes through `__()`. It also checks that neither product data nor a translation file can open a tag. `tests/stock-test.php` reads the ABSPATH the harness already defined, and does not set its own.

### Plugin Check

Run `tests/plugin-check.sh` before you open a pull request. It runs `wp plugin check` on the plugin as it ships. It builds that archive with `git archive`, so it checks the last commit and not your edits. Commit first.

The script builds a WordPress harness with SQLite in `~/.cache/skyphusion-ai-plugin-check` the first time. It needs `wp`, `php`, `jq`, `curl` and `unzip`. It locks that directory for the run. A second run waits, and says so, instead of deleting the plugin directory the first run is checking.

It exits 0 when no error is new, 1 when a new error appears, and 2 when it could not measure. Exit 2 is never a pass.

`tests/plugin-check-baseline.txt` lists the errors the plugin still owes. A listed error does not fail the run. Any other error does. Fix an error, then delete its line.

### Syntax

Run `bash tests/php-lint.sh` before you open a pull request. It checks every PHP file that git tracks. A file that does not parse fails the run. The first run installs a pre-push hook, so a later push runs the same check.

The script exits 0 when every file parses, 1 when a file does not parse or the file list is too short, and 2 when it could not measure. Exit 2 is never a pass.

The CI job named `coverage` runs the same check. The job stays in the workflow. Branch protection requires a check by that name.

### Coding standards

Run `bash tests/phpcs.sh` before you open a pull request. It runs the WordPress coding standard on the plugin PHP. It does not check the test files.

It exits 0 when no finding is new, 1 when a finding is new or a count went up, and 2 when it could not measure. Exit 2 is never a pass.

`tests/phpcs-baseline.txt` lists the findings the plugin still owes. A listed count does not fail the run. A higher count does. Fix a finding, then lower its count in that file. Do not raise a count to make the run pass.

## Distribution

A distributed build carries the runtime only. That is `skyphusion-ai.php`, `includes/`, `assets/`, `worker/index.js`, `docs/`, `readme.txt`, `README.md`, `LICENSE` and `uninstall.php`. `worker/index.js` is the file `wp skyphusion-ai worker deploy` uploads. `docs/` holds the pages the readme points to. The test files, the workflow and the dotfiles stay out of it. The coding-standard config stays out of it too. That is `composer.json`, `composer.lock` and `phpcs.xml.dist`. The directory listing images stay out of it too. They are in `.wordpress-org/`.

`tests/endpoint-test.php` and `tests/account-order.php` define `ABSPATH` themselves, so the harness can load `includes/` directly. That is the opposite of what a shipped file should do. `tests/provider-test.php` also calls `shell_exec()`. None of that belongs in an archive a site owner installs.

Two files hold that list, because two mechanisms build archives here. Neither one reads the other's file.

- `.distignore` is read by `wp dist-archive` and by the WordPress.org deploy action.
- `.gitattributes` (`export-ignore`) is what GitHub applies to the "Source code" zip and tarball. GitHub generates those for every tag and release. They are published automatically and cannot be removed. Without `export-ignore` they carry the test files, whatever the attached asset contains.

Keep the two lists in step. To check what a build would contain:

```bash
git archive --format=zip --prefix=skyphusion-ai/ HEAD | tar -tf - 2>/dev/null || \
  git archive --format=tar --prefix=skyphusion-ai/ HEAD | tar -tf -
```

### Releasing to WordPress.org

A published GitHub Release deploys itself to `plugins.svn.wordpress.org/skyphusion-ai` through `.github/workflows/wporg-deploy.yml`. The steps live in `.github/scripts/wporg-deploy.sh`. The workflow uses only GitHub's own `actions/checkout`, the `svn` command line, and a pinned `gitleaks` binary that is checked against its sha256.

To release:

1. Bump the version in three places: the `Version:` line in `skyphusion-ai.php`, `SKYPHUSION_AI_VERSION`, and `Stable tag:` in `readme.txt`. Add the changelog. If `tests/changelog-test.php` says that the section is too long, move the oldest entries to `docs/changelog.md`. Merge that as a pull request.
2. Tag the merge commit `vX.Y.Z` and publish the GitHub Release.
3. The `wporg-deploy` run starts on its own. Watch it. Approve it if the `wordpress-org` environment asks for a reviewer.

The run refuses before it commits when:

- the tag is not `vX.Y.Z`, or the header `Version`, `SKYPHUSION_AI_VERSION` and `Stable tag` are not all equal to the tag without its `v`;
- the archive made with `git archive --prefix=skyphusion-ai/` holds `tests/`, `.github/`, `CLAUDE.md`, a `composer.*` file or `phpcs.xml.dist`, or lacks `skyphusion-ai.php`, `readme.txt` or `worker/index.js`;
- `gitleaks` finds anything in the unzipped tree;
- `tags/X.Y.Z` already exists on SVN. A tag is never overwritten.

Then it checks out SVN with `--depth immediates`, syncs the archive into `trunk` (deleting what the release no longer has), copies `trunk` to `tags/X.Y.Z`, and syncs the images in `.wordpress-org/` into `assets/` with `svn:mime-type` set. It makes one commit. The password reaches `svn` on standard input. It is never on a command line. After the commit it reads `trunk/readme.txt` and `tags/X.Y.Z/skyphusion-ai.php` back over https and fails if either does not say `X.Y.Z`.

To run it again, or to try it: Actions, `wporg-deploy`, Run workflow. Type the tag. Tick `dry_run` to do every step except the commit and the read-back. A re-run of a tag that is already on SVN stops at the tag check, so a failed read-back is fixed by hand, not by running it again.

The `wordpress-org` environment holds the two secrets `WP_SVN_USERNAME` and `WP_SVN_PASSWORD`. Its deployment branches are limited to `main` and tags `v*`. It has no required reviewers. To make a person approve each deploy: Settings, Environments, `wordpress-org`, tick Required reviewers, add the people, and save. A run then waits at the job until one of them approves.

Test it without touching wordpress.org: `bash tests/wporg-deploy-test.sh` runs the script against a local `svnadmin` repository. It needs `svn`, `svnadmin`, `rsync`, `unzip` and `gitleaks`. The `ci` job runs it on every pull request.

## Trademarks

Cloudflare, the Cloudflare logo, and Cloudflare Workers are trademarks and/or registered trademarks of Cloudflare, Inc. in the United States and other jurisdictions. This plugin is an independent work. Cloudflare, Inc. does not sponsor or endorse it. WordPress and WooCommerce are trademarks of their respective owners.
