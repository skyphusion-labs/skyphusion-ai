=== Skyphusion AI for Cloudflare ===
Contributors: skyphusion
Tags: search, cloudflare, ai, woocommerce
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.9.9
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Workers AI, AI Gateway, and AI Search for WordPress and WooCommerce. Plugin fee is zero.

== Description ==

Skyphusion AI for Cloudflare is a free GPL plugin. Put Cloudflare® AI Search, Workers AI, and AI Gateway on your own Cloudflare account. Install from WordPress.org. Open Settings, then Skyphusion AI. Paste your public AI Search endpoint. You can set the same options with `wp skyphusion-ai`.

Why it exists: other plugins did not meet the need. The harness should not be a paid product of its own. You already have a Cloudflare account. You should put AI Search and agent calls on WordPress or WooCommerce without a second vendor fee.

The plugin fee is $0. It talks to Cloudflare services only. The plugin sends nothing to Skyphusion. Cloudflare free plans work. Past those plan limits, you pay Cloudflare. See the FAQ for the free-plan numbers.

= What you get =

Visitors get a search box. They can also open keyboard search with Ctrl+K or Command+K. You can turn on a chat button. The chat button is off until you turn it on.

WordPress and WooCommerce get a provider on the WordPress AI Client. The provider id is `skyphusion-ai`. It covers text, vision, JSON, tools, images, and speech. First save the account id on the Skyphusion AI screen. Then open Settings, then Connectors, and save the API token there. Connectors refuses a good token until the account id is saved. This plugin does not store the token.

Add a gateway id only when Workers AI calls should go through AI Gateway. Leave it blank to call api.cloudflare.com. The screen links to Workers AI, AI Gateway, and AI Search.

One switch prints an AI Search answer above WordPress and WooCommerce search results. The switch is off until you turn it on. Errors stay off the page.

Optional tools stay off until you turn them on. Embeddings go into your Vectorize index. Related pages and member search use those vectors. A site assistant can find the pages that match a question. It answers with the titles of those pages as context. An hourly job can fill empty alt text and empty SEO descriptions. Translation and internal-link suggestions are available. The plugin registers four read-only abilities for agents. See docs/search-ability.md. This plugin does not open an MCP server.

= For a WooCommerce shop =

A single product page prints its stock as text. Each variation names its attributes, its SKU, its price, and its stock. A simple product names its stock. The text sits in the page itself. A crawler that does not run JavaScript can index it.

The same page adds the SKU, the stock status, and the managed stock count to the meta description. Rank Math and Yoast both receive that sentence. The AI Search dropdown quotes it after the next crawl. A product that does not manage stock gets the SKU and the status, and no count. You do not add a custom field for this sentence.

You can also add a stock_quantity number field on the AI Search instance. That field is a filter. It is not what the dropdown prints. The steps, including Wrangler, are in the FAQ.

The assistant and the chat button do not add a product to the cart. Checkout stays a person.

Shortcode: `[cloudflare_ai_search]`

Example:

`wp_ai_client_prompt( 'Write a product summary.' )->using_provider( 'skyphusion-ai' );`

Other plugins can call `skyphusion_ai_provider_embeddings()` and `skyphusion_ai_query()`. `cloudflare_ai_search_query()` still calls the same helper. The search helper posts to the public chat/completions path. It does not send a token.

Cloudflare, the Cloudflare logo, and Cloudflare Workers are trademarks and/or registered trademarks of Cloudflare, Inc. in the United States and other jurisdictions. This plugin is an independent work. Cloudflare, Inc. does not sponsor or endorse it.

== External services ==

This plugin connects to Cloudflare services. Each service is in the Cloudflare account of the site owner. The plugin does not connect to a service of the plugin author. Nothing is sent until you set the values that turn on that service. Cloudflare, Inc. provides all of these services.

* Cloudflare terms of service: https://www.cloudflare.com/terms/
* Cloudflare service-specific terms for Workers AI, AI Gateway, Vectorize and Workers: https://www.cloudflare.com/service-specific-terms-developer-platform/
* Cloudflare privacy policy: https://www.cloudflare.com/privacypolicy/

= Cloudflare AI Search =

What it is: the search box, the keyboard search and the chat button. Host: your own instance on search.ai.cloudflare.com.

The plugin loads a JavaScript file from your own AI Search instance. Your browser runs that file. The file is search-snippet.es.js, pinned to snippet build 0.0.25. The plugin builds the address from the public endpoint you paste. It accepts only an https address on search.ai.cloudflare.com. It rejects any path, query, fragment or user information in that address. It checks the address again every time it reads the setting. The plugin loads no script until you paste an endpoint. It also loads none until you turn on the search box, keyboard search or chat.

What is sent and when: the visitor's browser sends the search words or the chat question to the instance when the visitor searches or asks. The browser request also carries the visitor's IP address and user agent, as every web request does. The site sends a test request to /search when an admin checks the connection. The site sends the search words to /chat/completions when the search-results answer is on and a visitor searches the site, and when another plugin calls the search helper. None of these requests send an API token.

= Cloudflare Workers AI =

What it is: the AI models that write, read images, make images, speak, translate and make embeddings. Host: api.cloudflare.com.

What is sent and when: the plugin sends a request only when a feature that you turned on needs a model, or when an admin or another plugin calls the AI Client with the provider skyphusion-ai. The request contains the prompt for that job. That can be a prompt from another plugin, a site assistant question with the titles of the pages that match it and the earlier turns of that chat, and your extra instructions when the site gives the answer, the post title and up to 6000 characters of post text for an empty SEO description, an image for empty alt text, text to translate, text to speak, or post passages for embeddings. The request also carries the account id and the API token. The plugin also reads the list of models on the account when it needs that list. It keeps the list for 12 hours. A failed read waits 10 minutes before the next try. That request sends the account id and the API token only.

= Cloudflare AI Gateway =

What it is: an optional proxy for the same Workers AI calls. It can log, cache and limit those calls. Hosts: gateway.ai.cloudflare.com and api.cloudflare.com.

What is sent and when: only when you save a gateway id. The same Workers AI requests then use this gateway. Chat requests go to gateway.ai.cloudflare.com. Embedding, text tool, image and speech requests go to api.cloudflare.com and name the gateway. Each request also sends a tag with the site, the feature, the model, the user id, and the tool. A visitor sends an empty user id. The tag does not contain the prompt. With Log prompts off, the plugin and the assistant Worker ask AI Gateway not to store the prompt or the response. With Log prompts on, AI Gateway can store them. For the calls of the plugin, your gateway settings decide if there is a log entry, except for the paid calls named below. The assistant Worker uses the Log prompts choice from its last deploy. With that choice on, it asks for a log of its text calls also when logging is off in your gateway. With that choice off, it asks for no log entry. For embeddings, both always ask AI Gateway not to store the text. AI Gateway can still keep a log entry with no prompt and no response. A call paid through Unified Billing is logged even when logging is off in your gateway or the Worker asks for no log. Cloudflare says that such an entry holds no prompt and no response. A Logpush job on your gateway exports the encrypted prompts and responses whatever you choose.

The Workers AI calls of the plugin use this gateway, and the assistant Worker uses it after you deploy that id. Vectorize and AI Search do not. If the gateway refuses a call with a refusal code, calls of that kind go direct to Workers AI for one hour. A direct call gets no log, cache, rate limit, guardrail or spend rule of the gateway. See "Which calls use my AI Gateway?" in the FAQ.

= Cloudflare Vectorize =

What it is: the store for post embeddings. Related pages, member search and the site assistant read it. Host: api.cloudflare.com.

What is sent and when: only when embeddings are on. When a published post is saved, or when an admin runs the sync, the plugin sends that post's vectors and this data for each passage: the post id, the post type, the title, the address, the terms, and for a product the image address, the SKU, the stock status and the stock count. A search by a signed-in member or by the site assistant sends the vector of the question. Each request carries the account id and the API token. When private posts are included, the plugin also reads the settings of the skyphusion-ai Worker on the account, before it stores a post that is not public and once a day. That request carries the account id and the API token.

= Cloudflare Workers =

What it is: an optional assistant Worker that finds the matching pages and answers with their titles as context. Host: api.cloudflare.com for the deploy, and your own address on workers.dev for the Worker.

What is sent and when: when an admin deploys or removes the Worker from the settings screen or with WP-CLI, or uninstalls the plugin. When private posts are included, the plugin also reads the Worker settings, as written under Cloudflare Vectorize. The removal sends the account id, the token and the script name. The deploy sends the Worker code, the site address, the model id, the index name and a new shared secret, which Cloudflare stores as a secret binding. The deploy also sends the gateway id, the dynamic route, and the cache choice. After the deploy, the visitor's browser sends the question, the earlier turns of that chat and the site address without the scheme to the Worker. The Worker calls the site once each hour with the shared secret to ask for the next empty text. When the saved Worker is current for this site, a member search also sends the search words to the Worker, and your site sends the shared secret with them.

The assistant Worker reads the visitor's IP address on each chat request. It gives that address, or the first 64 bits of an IPv6 address, to Cloudflare Workers rate limiting on your own Cloudflare account, as the key of a counter that covers 60 seconds. The purpose is to limit the number of requests. The Worker does not write the address to storage or to a log. It does not send it to your site, to the model, to the gateway tag or to Skyphusion. Cloudflare's own Worker logs are a separate choice on your account. The plugin does not control them. The rate limit is not a spend cap, and the Worker is outside the daily neuron budget. For a spend ceiling, use AI Gateway with its own limits on the Worker. See the Search results block in this readme for the public search box.

An assistant Worker does not apply every setting of the site. It does not apply blocked topics, the check of the question, extra instructions, Turnstile, the daily neuron budget, the daily assistant limits, a saved assistant prompt or saved chats.

To remove the Worker, select Remove the Worker on the settings screen, or run `wp skyphusion-ai worker remove`. Then always check under Workers and Pages in the Cloudflare dashboard. The Worker can stay, for example if Cloudflare does not answer or the token is not valid. On a network, uninstall removes the Worker of one site only, so remove the Workers of the other sites first. Uninstalling the plugin tries the removal once, with the saved account id and API token. While a Worker is saved, the Plugins screen shows a notice below the row of the active plugin. If you uninstall with WP-CLI, it shows a warning when the removal is not confirmed. Uninstall on a network also has limits for settings and tokens. See "What does uninstall remove on a network?" in the FAQ.

The removal reads the Worker settings at api.cloudflare.com and then deletes the script. For a record that an older version saved, the removal and the deploy first read your workers.dev name there and compare it with the saved address. If you cannot reach the account, or you already deleted the Worker, select Forget this Worker or run `wp skyphusion-ai worker forget`. That only clears the saved record. It does not stop a live Worker. Before you include private posts, check in the Cloudflare dashboard that the Worker is deleted.

A plugin update, a reset or a changed setting does not change a live Worker. After a plugin update, deploy the Worker again. The old script stays live until you do. The site does not send visitors or member search to a Worker that version 0.9.1 or earlier deployed, or that was deployed for another Site Address. The settings screen says when the live Worker is behind.

== Screenshots ==

1. Settings, then Skyphusion AI. Paste the AI Search address and the account ID. Save the account ID before you save the token on Connectors. The values shown are placeholders.
2. Site assistant settings. It is off until you turn it on. A deployed Worker does not apply blocked topics, the safety check, extra instructions, or the daily limits.
3. A product page prints stock as plain text when Publish WooCommerce stock is on. A new install has it off.
4. Embeddings. Related posts stay off until you turn them on. A run sends post text to Workers AI and stores vectors in your Vectorize index.

== Installation ==

1. Upload the plugin and activate it.
2. In Cloudflare, turn on the public endpoint for your AI Search instance.
3. In WordPress, open Settings, then Skyphusion AI. Paste that address.
4. Open Check the connection. Enter a known product name or SKU. Press Check search. You can add the public product URL to match one exact page.

Search-only setup needs no Workers AI token. It uses the public endpoint only. Add the account id and Workers AI token when you enable a feature that needs them. Save the account id first, then the token. On WordPress 7.0 and later, Connectors refuses a good token when the plugin has no account id.

Before the first crawl on a new WooCommerce store:

* Turn off WooCommerce "coming soon". While it is on, the crawler indexes a placeholder page.
* Set Publish WooCommerce stock to visible. The default is off. While it is off, the index has no stock.
* Look at Discourage search engines (Settings, then Reading). Leave it off on a live store. It did not block the AI Search crawl in our test.

A product that WooCommerce hides from the catalog is still crawled by its URL. Its stock is not published.

The endpoint address has this form: `https://<public_endpoint_id>.search.ai.cloudflare.com/`. The id never changes.

The check sends one search. It shows whether AI Search was reachable, with the HTTP status, and whether your product came back. HTTP 200 alone does not prove that the index holds your products. If the product is missing, look at the Jobs tab of your instance in Cloudflare (AI Search, then your instance, then Jobs) and try again after the next sync. Only an administrator can run the check. It does not store your query.

The public endpoint answers anyone who has the address. The default rate limit is 60 requests a minute. Above that, Cloudflare returns HTTP 429. The check uses your AI Search allowance. Set rate limits in the public endpoint settings: https://developers.cloudflare.com/ai-search/configuration/retrieval/public-endpoint/

A stock change reaches the index only at the next sync. In our test it took 65 minutes with a 3600 second interval. The result cards take stock from WooCommerce for this reason.

= Search results =

The Search results setting is off until you turn it on. It needs chat on the public endpoint. The site calls /chat/completions there.

Know the risk before you turn it on. The public endpoint has no login. Anyone who has the address can run answers on your Cloudflare account. The search box, keyboard search and chat button put the address in your store pages. A chat request can name a model, and the caller chooses it. The model in your instance settings does not limit a stranger. The plugin daily neuron budget does not count these calls.

Set these limits in Cloudflare. Connect an AI Gateway to your AI Search instance. Add AI Gateway policies that allow only your chosen models and cap the spend per day: https://developers.cloudflare.com/ai-gateway/features/policies/ After the first policy, the gateway blocks each request that no policy matches. So include every model that your instance uses. Also set a low rate limit on the public endpoint.

A spend cap is not exact. Cloudflare says that the cost is an estimate, and requests at the same time can go past the cap. A model with no known price does not count. A cached reply is not checked against the cap. If the gateway cannot check a policy, it allows the request. We did not test this setup.

The assistant Worker is a second public address with its own limits. See docs/worker.md.

== Frequently Asked Questions ==

= Where do I get the endpoint address? =

Open the Cloudflare dashboard. Go to AI Search, then your instance, then Settings, then Public endpoint. Copy the address that ends in search.ai.cloudflare.com. The Skyphusion AI screen links there.

= Where does the API token go? =

Set `CLOUDFLARE_API_KEY` in the environment, or as a PHP constant. You can put the account id in front of the token as `account-id:api-token`. On WordPress 7.0 and later, Settings, then Connectors, is also available. Save the account id before you save the token there. WordPress passes that Connectors token to the skyphusion-ai provider through the AI Client. WordPress also reads the `SKYPHUSION_AI_API_KEY` environment variable or constant for that provider. The plugin does not read the Connectors option itself. The environment and the constant win over Connectors. This plugin's own option never stores the token. The Skyphusion AI screen says which source is in use. It does not show the token. It does not link to Connectors when that screen is missing.

On the Connectors screen, Connected does not mean that Cloudflare accepted the token. The check of a token that you type there tests only its form: it is not empty, it has no space, and an account ID is known. It sends no request to Cloudflare.

With `CLOUDFLARE_API_KEY` set and an account ID known, that screen shows Connected, also when no token is saved there. **Remove** deletes only the saved token. The screen then says that the provider is disconnected, but Workers AI stays connected through `CLOUDFLARE_API_KEY`, and the screen shows Connected again after a reload. A token that you save there is kept, but it is not used while `CLOUDFLARE_API_KEY` is set.

= Do Cloudflare free plans work? =

Yes. You need a Cloudflare account. The plugin fee is $0. Confirm the numbers on Cloudflare's pricing pages before you budget. These figures were on Cloudflare's pricing pages on 2027-01-01.

Workers AI: both Workers Free and Workers Paid include 10,000 neurons a day. The count resets at 00:00 UTC. On Workers Free, past 10,000 neurons the next Workers AI call fails until the next day. There is no overage price on Free. On Workers Paid, past 10,000 neurons you pay $0.011 per 1,000 neurons. Some models need a paid billing method even when neurons remain.

AI Search: each month an account includes 5 million ingestion tokens. It also includes 10 GB-month of storage. It includes 1,000 semantic queries and 1,000 full-text queries. Past those caps, Cloudflare bills its published rates. A small catalog can stay inside those four caps. That shop adds $0 of AI Search usage for crawl and search. The chat button and the search-results answer are generation. Generation spends Workers AI neurons. The public search box that only lists pages is not a PHP neuron call in this plugin.

= Does the plugin stop at a neuron budget? =

Yes. The default is 10,000 neurons a day. That matches the Cloudflare free allocation. Past it on Workers Paid, you pay Cloudflare. The plugin does not add a fee, and it does not send the site to another company. You can raise it under Settings, then Skyphusion AI. At that number, the next Workers AI call stays on the site until 00:00 UTC. You can instead send a plain text call to the cheapest priced model on the account. Backfill, embeddings, the site assistant, translation, vision, images, and speech still pause. A deployed assistant Worker is outside this budget. Each tool can have its own daily limit. Zero means that tool has no limit of its own. Embeddings start at 3,000 neurons. The site assistant starts at 1,000 neurons, and that limit counts only while the assistant is on. A tool at its limit stops. The other tools continue. The screen shows today's use for each tool. It warns when those limits, including the backfill limit while that job is on, add up to more than the daily budget. The totals do not store an IP address. The public search box and the chat button are not in the total and they are not in the tool limits. The plugin mails the site admin at 80% and at 100%. On a later UTC month it mails the previous month's neurons and calls, once. That mail is the stored totals. It has no prompt and no IP address. A month with no stored use sends nothing. A repeated prompt is answered from memory for 10 minutes and costs no neurons. A regenerate asks again. The public search box is not cached. The cache key has no IP address. The AI Search rate limit is their cap. The admin bar says free next to 10000 when no budget is saved. After a call, an editor can see the feature, the model, the neurons, and the time. The receipt does not store an IP address.

= Does AI Gateway see which feature ran? =

Yes, when a gateway id is saved. Each Workers AI call sends the site, the feature, the model, the user id, and the tool. A visitor sends an empty user id. The prompt is not in that tag. A direct Workers AI call does not send the tag.

= Does the search answer show its sources? =

Yes. The search results page lists the pages under the sentence. A page with an address is a link. A page with no address stays as text. A failed search shows no sentence and no list.

= Does a saved post get an embedding? =

Press Count the posts on the settings screen to see passages, neurons, days, and stored dimensions before the first run. The count reads the posts in small steps, so a large store does not slow the screen. Run the sync there, or run `wp skyphusion-ai embed run` when embeddings are on. The sync goes in steps of 25 posts. WP-Cron runs the next step until the sync is done. A stopped sync starts again after the last post it did. A published post is stored in Cloudflare Vectorize. A post that did not change is not sent again. A password-protected post is left out. An editor can leave one post out. The embeddings daily limit does not stop the other tools. Deleting the plugin leaves the index in the Cloudflare account.

The plugin records the account and the index that accept or may hold each stored entry, and it removes an entry from that place. It sends a delete only for the account that is saved now. The settings screen and `wp skyphusion-ai embed status` count the hidden or deleted posts that wait, and they give the id of each other account. After you save another account or index, the next run stores the posts in the new place. That uses Workers AI neurons, within the daily embeddings limit. Version 0.9.1 and earlier did not record the place. The plugin shows those records as place not known. A run reads them by id in the index in use now, 20 posts in one request, and records the ones that it finds. A removal for such a record reads first and deletes only what it finds. Limits: an entry that the read does not find stays counted, and the plugin does not remove it until the account and index that hold it are saved. A reset, a rebuild, or a changed setting does not delete entries. A hidden or deleted post is removed, or waits to be removed, also when no index is set up. Delete index finishes the records for that account and index only, not the records with no known place. An entry with no recorded place is looked for only in an index that this site knows as its own. Before the plugin stores text in an index or deletes an index, it checks that the index belongs to this site. If it cannot confirm that, save another index name. Each site needs its own. Limit: the check reads at most 40 entries of an index that version 0.9.2 or earlier made, so it can miss another site. See docs/embed-cli.md for all limits. After an update from 0.9.1, press Run before you use Reset, because a run records the places.

= Can a member search the stored pages? =

Yes. Place `[skyphusion_ai_member_search]` on a page. A signed-in member in a chosen role gets a list of pages. There is no generated answer. A logged-out visitor keeps the normal search and spends nothing. A repeated search is remembered for one hour. The same list can sit above the normal search for those members.

= Do single posts show related pages? =

The list uses the stored vectors. A page view does not call the model. The settings screen has a switch. You can also place `[skyphusion_ai_related]`.

= Does the site record searches? =

The settings screen lists searches that found no page. The words stay in this site's database. An IP address is not stored. A repeat from the same visitor within one hour is skipped. Rows older than 90 days are removed. An admin can ask once for a topic to write.

= Can the site answer from its own pages? =

In part. The site assistant finds the pages that match a question and lists them. It sends the text model the question and the titles of those pages. It does not send the text of the pages. So an answer can hold facts that are not on your site. Check the listed pages.

The site assistant is off until you turn it on. You can deploy an assistant Worker from this screen, or with `wp skyphusion-ai worker deploy`. A blank address keeps the PHP call and streams the answer. The page does not show the token. A saved address streams from the Worker when that Worker was deployed by this version or a later one, for the present Site Address. The Worker finds the pages in one step. When no page matches, it says so and does not call the text model. When it cannot search, it says so and gives no answer. A live Worker does this only after you deploy it again. It asks the site each hour for the next empty text. The site writes that text. Signed-in people with one capability can ask. You can open it to every visitor instead. The chat button stays as it is. A saved chat needs the visitor to agree. An IP address is not stored. A deployed Worker reads the visitor's IP address and gives it to Cloudflare Workers rate limiting on your account for 60 seconds. It does not write it to storage or to a log. The rate limit is not a spend cap. The assistant on your site stops when the daily neuron budget is spent. It can also stop at its own daily limit. That limit does not stop the other tools. Zero means this job has no limit of its own. A deployed Worker is outside that budget and has no daily limit. Place `[skyphusion_ai_assistant]` on a page.

= Who can see a match from the stored pages? =

The assistant, member search, and related pages check each match before they show it. The post must exist and must have no password. The post must be public, or the current user must be able to read it. An attachment has the password of its parent. An image of a post in the trash is not stored or shown. An image that the plugin removed is stored again when you save it or rebuild the index. A post type that visitors cannot view is not stored. When you save a post and visitors can no longer open it, the plugin also removes its stored images. When you delete a post permanently, WordPress moves its images to the parent of that post. The plugin removes them from the index when visitors cannot open that parent. A match shows the title and address that the post has now. A match that the plugin cannot check is not shown. A list can then have fewer pages. A result for one signed-in user is not shown to another user. The site keeps the last assistant result of a signed-in user for two minutes. It does not keep one for a signed-out visitor. That visitor sees the answer as it arrives. A reload shows an empty form. WP-CLI `embed search` is an operator report and lists every match.

The assistant Worker cannot check who reads an answer. So the plugin deploys it only when the assistant is on, its audience is public, and Include private posts is off. You cannot turn on Include private posts while a Worker is saved. When you turn that setting off, the private entries stay in the index for a time. The next deploy removes them and stops. The same applies to a post that now has a password, is a draft, or is in the trash. A deploy also stops for five minutes after the plugin removes an entry. It stops while a removal has not finished. The plugin tries that removal again, at most 20 entries in one run. An index that no longer exists has nothing to remove. The plugin accepts only the Cloudflare reply that names a missing or deleted index. On an install that uses the bridge token, the plugin cannot read that reply, so a deploy stays blocked. The plugin keeps each unfinished removal with its account and index. A removal for an earlier index of the saved account still goes to that index. A removal for another account waits until you save that account. Neither one stops a deploy for the place in use now. A deploy also stops when an edited public post could not be stored again. The message then gives that cause. The check reads the records that the site keeps about stored posts. It does not read the index.

A copy of a site, such as a staging copy, has the records of the original. When the Site Address is not the confirmed one, the plugin is on hold: it changes no index entry and no Worker at Cloudflare until an administrator says if the address changed or if the site is a copy. Until then, a hidden or deleted post stays in the answers of the old index. A site with no index, no Worker and no record of them is not asked. The hold does not protect every copy. A copy with the same Site Address, or with an earlier version of the plugin, is not on hold. It can replace and remove entries of the original, and a copy with the same address can remove its Worker. Before you use such a copy, clear the account ID and the token on it. To answer, open Settings, then Skyphusion AI, or use `wp skyphusion-ai embed site`. The file docs/embed-cli.md has the two answers and the other limits.

Private posts are stored only when the plugin finds no assistant Worker that can read this index. The check reads only the Worker named skyphusion-ai on this account. Another Worker, or a person with the API token, can read the index. A private entry that was stored before another site deployed a Worker can stay for up to one day. The daily task needs WP-Cron. Before the plugin stores a post that is not public, it reads the Worker settings on the account. It stores the post when the account has no skyphusion-ai Worker, or when that Worker serves another site and reads a different index. If the plugin cannot check, it does not store the post. The API token needs the Workers Scripts, Read permission for this check. With no permission, private entries that are already stored stay in the index, and the settings screen says so. A daily task removes them when it can see that a Worker reads the index. A stored public post that becomes private is removed at its save when the plugin sees such a Worker.

Limit: the plugin checks these rules at deploy time. An update or a setting change does not change a live Worker. Deploy it again, or remove it. To remove it, select Remove the Worker. If you cannot reach that Worker, or it is already deleted, use Forget this Worker. That does not stop a live Worker. Before you include private posts, check in the Cloudflare dashboard that the Worker is deleted. An admin notice tells you when a Worker is saved and the assistant is off or not public.

= Can empty alt text be filled? =

An hourly job can fill empty alt text and an empty SEO description. It is off until you turn it on. It does not replace text you wrote. It writes the field used by Yoast, Rank Math, All in One SEO, or SEOPress. It stops when the daily neuron budget is spent. Each hour continues until the empty fields are done or today's backfill limit is reached. That limit does not stop the other tools. The screen shows a skipped item and a retry. The SEO job sends the title and the page text. It skips a page with fewer than 40 characters of text. It cuts the text at 6000 characters. The alt text job reads the image. A decorative image is marked and the alt field stays empty.

= Can a theme translate a string? =

Yes. Call `skyphusion_ai_translate()` with the text and a language code. See docs/translate.md. The call stops when the daily neuron budget is spent. The error text does not include the API token.

= Can the editor suggest internal links? =

Yes. The post editor lists a page when its title is already in the post. It also lists a return link when this title is already a whole word in another published post or page. Neither page is changed. The same screen lists published posts and pages that nothing links to. It reads the pages 100 at a time, so a large store does not load every page in one request. Both lists show the newest pages first. The site keeps the result of the check for pages that nothing links to for one day. When a page, its address, or the list of pages changes, the next screen checks again. Outbound suggestions use the stored vectors. The editor does not call the model.

= Can I edit the prompts? =

Yes. Settings, then Skyphusion AI, lists each prompt this plugin sends. Reset restores one prompt. A test runs one call and shows the neuron cost. The empty text job, the site assistant, the link chat, and the search list use the saved text. The translation helper does not send its instruction.

= Can I choose the model? =

Yes. Settings, then Skyphusion AI, has a picker for writing, vision, image, speech, and embeddings. The plugin reads the models on your Cloudflare account and keeps that list for 12 hours. If the list cannot be read, the built-in models stay. An empty picker uses the built-in model for that job. A light model is optional. Titles, excerpts, meta descriptions, moderation, and alt wording use it when it is set. Leave it empty and the writing model stays in use. A model the editor already picked stays that model. The field does not fill in a model on its own.

= Does the chat button cost extra? =

This plugin does not charge a subscription. Cloudflare bills the account that owns the AI Search instance. The search box only lists pages. The chat button answers in a sentence and uses more of that allowance. You can leave the chat button off. The chat button is AI Search. It does not use this gateway id. The prices are in the Cost section of README.md.

= Does search show how many are in stock? =

Yes. Turn on Publish WooCommerce stock in Settings, then Skyphusion AI. Choose Storefront products and variations to follow WooCommerce visibility. A new installation starts with publishing off. An existing site with a saved AI Search address keeps its earlier stock behavior until you choose a mode. That earlier mode includes hidden products and variations. The dropdown card shows the product image, the title, and the meta description. The image is the page image. You do not add a field for it. On a single product page the plugin adds the SKU, the stock status, and the managed stock count to that description. The card quotes the new description after the next crawl. A browser refresh does not start that crawl.

The search results page also prints the managed count under each product, for example "4 available." A product that does not manage stock prints the status and no count. A variable product prints a count only when the parent manages stock. Variation counts are not added together. A negative count is not printed. Zero is printed.

= How do I give AI Search the stock count? =

The dropdown does not need a new field. It already quotes the meta description. Install this plugin. Turn on stock management in WooCommerce and save a quantity when you want a number. Then crawl the site again.

In the Cloudflare dashboard, open the instance and choose Sync index. With Wrangler, in the account that owns the instance:

`npx wrangler ai-search jobs create your-instance`

Replace your-instance with the instance name. The namespace defaults to default. Then list the job:

`npx wrangler ai-search jobs list your-instance`

The job is not instant. A new job can be started every 30 seconds.

The stock_quantity meta tag is a separate filter. AI Search ignores that tag until you add the field. You add it in the Cloudflare account that owns the instance. The plugin cannot add it. You do not add it for the dropdown.

1. In WooCommerce, open the product. Turn on stock management. Enter the quantity. Save the product.
2. In the Cloudflare dashboard, go to AI, then AI Search, then your instance.
3. Open Parser options, then Custom metadata. These controls are in the instance settings.
4. Add a field. Set the name to stock_quantity. Set the type to number. Keep every field you already have.
5. Save. Cloudflare indexes the site again. This is not instant.

An instance allows five custom fields. This field uses one of them.

`npx wrangler ai-search update` does not set custom metadata. Do not use it to add this field. The create command does, and only for a new instance. Repeat every field you want to keep:

`npx wrangler ai-search create your-instance --custom-metadata title:text --custom-metadata description:text --custom-metadata image:text --custom-metadata stock_quantity:number`

Do not create a second instance to add this one field. On an instance you already have, use the dashboard or the API.

If you use the API, add `{"field_name": "stock_quantity", "data_type": "number"}` to custom_metadata with the fields you already have. Do not send that object as the only field. That removes the other fields.

The Wrangler commands are documented at https://developers.cloudflare.com/ai-search/wrangler-commands/ . That page was updated on 2026-07-08.

= Does this replace another AI provider? =

No. A caller that wants this provider uses `using_provider('skyphusion-ai')`. You can expand those calls with Workers AI or with AI Gateway. The four agent tools sit next to WooCommerce in docs/agent-tools.md. The plugin registers four read-only abilities. See docs/search-ability.md.

= What does uninstall remove on a network? =

Remove the Worker on each site first, with Remove the Worker. Uninstall removes the Worker of one site only: the site where uninstall runs. Then always check under Workers and Pages in the Cloudflare dashboard.

Uninstall also deletes the settings, the events and the saved API token of each site of the network. It reads at most 1000 sites in about 20 seconds. Sites that it did not reach can keep them. If another copy of the plugin is active on a site, uninstall deletes nothing of that site.

Uninstall does not see another copy that a must-use plugin loads on some of the other sites only. Those sites lose their data. In the Network Admin, the notice on the Plugins screen always shows. Text and records that the plugin saved with your posts stay.

= What if an uninstall ends with a PHP error? =

Run the uninstall again.

When a PHP error stops the uninstall, the saved token of the Connectors screen is deleted on that first try, also with `wp plugin uninstall`. In these cases it can stay until the second uninstall:

* In a terminal, WP-CLI asks to run the command again, and you answer no.
* A `wp-content/php-error.php` file on the site ends the request.
* WordPress recovery mode is active, and WordPress redirects.

The second uninstall can finish and leave the Worker. So check under Workers and Pages in the Cloudflare dashboard.

= Which calls use my AI Gateway? =

Workers AI calls use your gateway when you save a gateway id.
The calls are the AI Client, the PHP assistant, embeddings, and backfill.
Translate, prompts, links, and insights use it too.
The assistant Worker uses it after you deploy that id.
A saved dynamic route sends text and chat calls on the chat path.
The model id is dynamic/ plus the route.
Image, speech, and embeddings stay on the run route.
The Worker does the same for its text calls.
Vectorize stays on the Vectorize binding.
AI Search does not use this gateway id.
Retry and timeout headers stay blank until you set them.
Image and speech do not send those headers until you opt in.
If the gateway refuses a call with a refusal code, calls of that kind go direct to Workers AI for one hour.
Chat calls also do this when the connection fails with no reply. A timeout does not.
A direct call gets no log, cache, rate limit, guardrail or spend rule of the gateway.

= How does it compare with other plugins? =

This plugin does three jobs, and it does not charge a license for any of them.

Search. The box is Cloudflare AI Search. The card shows the product image, the title, and the description. SearchWP, FiboSearch, Relevanssi, and YITH WooCommerce Ajax Search are keyword or instant search. They charge a license. They are not this search.

Chat. The chat button answers in a sentence from the index. The site assistant streams its answer. A product answer shows the image, and it links to the product. It adds the SKU, the stock status, and the managed count only when the Publish WooCommerce stock setting allows that product. It is not a staff inbox. Tidio is a help desk. AIPCF is a free Cloudflare provider with its own site assistant.

Agents. Call Workers AI through the AI Client with `using_provider( 'skyphusion-ai' )`. You can expand those calls with Workers AI or with AI Gateway. This plugin does not edit posts by default. AI Engine Pro starts at a yearly license and you still pay the model vendor. Here the plugin fee is $0. Embeddings stay in Cloudflare Vectorize.

The tables, the renewal figures, and the page each price came from are in the Compared section of README.md. Every price was read on 2026-10-25 from that vendor's own page.

== Changelog ==

= 0.9.9 =

* On a network, uninstall now also deletes the settings and the scheduled events of the other sites. It already deleted their saved tokens and indexing records. It reads at most 1000 sites in about 20 seconds. Sites that it did not reach can keep this data, and WP-CLI then shows a warning. It skips a site where another copy of the plugin is active. It does not see a copy that a must-use plugin loads, so the other sites lose this data then too. If PHP stops the request during the uninstall, a skipped site can still lose its token. Post meta stays.
* Uninstall now also removes the saved approval of this plugin for its own connector, if the site has one. Uninstall and Reset now also delete the cached lead answers.
* On a network, uninstall still removes the Worker of one site only. Remove the Worker on each other site before you uninstall.
* Uninstall no longer stops for good when the AI Client on the site does not fit the classes of this plugin. The first delete can still show an error. If a PHP error stops the uninstall, the saved token is deleted on that first try, also with `wp plugin uninstall`. It can stay until a second uninstall if you answer no when WP-CLI asks to run the command again, and in two other cases that the FAQ names. Delete the plugin again. For one day after the error, that delete does not load the AI Client, so it does not remove the Worker.
* The plugin now says that the Worker can stay. While a Worker is saved or a deploy is not confirmed, the Plugins screen shows a notice below the row of the active plugin. In the Network Admin, that notice reads the main site only. The Worker section of the settings screen says to remove the Worker before you delete the plugin.
* `wp plugin uninstall` now shows a warning when it cannot confirm the removal of the Worker. On a network it also names saved Workers of other sites, at most 20. A delete on the Plugins screen shows no warning after the delete. A warning can also be missing if the account ID changed after a deploy that the plugin did not record in full. Always check Workers and Pages in the Cloudflare dashboard.
* The settings screen and `wp skyphusion-ai worker deploy` now name settings that the assistant Worker does not apply, such as blocked topics and the daily limits. The screen shows this only when a Worker is saved or the audience is public. The Worker still does not apply these settings.
* When Cloudflare refuses a Worker deploy and the index does not exist, the message now says to press Run the embedding sync first. For an index that the plugin made a short time ago, you can still get the text from Cloudflare.
* The calls that your site sends to Cloudflare and to your Worker no longer follow a redirect. A redirect is now an error. The search box in the browser of the visitor is a script from Cloudflare, and this does not change it.
* Text only: the readme and the settings screen now say that the assistant sends the text model the question and the titles of the matching pages, not the text of the pages. So an answer can hold facts that are not on your site. The assistant already did this in 0.9.8. The readme also says to save the account ID before the token.
* The Worker code did not change. A Worker that 0.9.8 deployed needs no new deploy.

= 0.9.8 =

* Uninstall now tries to remove the assistant Worker also when the API token is only on the Connectors screen or in `SKYPHUSION_AI_API_KEY`. Before, the plugin did not get that token at uninstall when it was not active, so the Worker stayed live on your Cloudflare account.
* Uninstall now deletes the API token that is saved for this plugin on the Connectors screen. If you install the plugin again, save the token again. The token stays valid at Cloudflare. To end it, delete it in the Cloudflare dashboard.
* Uninstall keeps the saved token while another copy of the plugin is active on the site. It does not change a token in `wp-config.php` or in the environment.
* On a network, uninstall deletes the saved token of each site that it reads, up to 1000 sites in about 20 seconds. If one of the other sites uses another copy of the plugin, save the token there again. Uninstall removes the Worker of one site only. Before you uninstall, remove the Worker on each site that has one.
* At uninstall, a key in `SKYPHUSION_AI_API_KEY` is used before the saved one, as on a page load.
* `wp plugin uninstall --deactivate` now also tries to remove the Worker and deletes the saved token. Before, that command did not try to remove the Worker.
* The Worker can still stay, for example if Cloudflare does not answer or the site is on hold. After you uninstall, check under Workers and Pages in the Cloudflare dashboard. See docs/worker.md.
* The changelog for 0.8.0 and older is now in docs/changelog.md.

= 0.9.7 =

* A site whose Site Address is not the one saved with its index is now on hold. It changes no index and no Worker at Cloudflare until an administrator answers "The address of this site changed" or "This site is a copy". Answer at Settings, then Skyphusion AI, or with `wp skyphusion-ai embed site moved` or `wp skyphusion-ai embed site copy`. Both commands need `--confirmed` and `--now`. `wp skyphusion-ai embed status` prints the two addresses.
* A site that changed its address, or was copied, before this update starts on hold when a saved record that the plugin reads shows the old address. An old copy can have no such record: its index was made by 0.9.1 or earlier, or was there already, and was not rebuilt since, its post records are from 0.9.4 or earlier, and it has no Worker record from 0.9.2 or later. Then the plugin does not ask, and `embed site copy` is refused. On such a copy, clear the account ID in the settings of the plugin, and the token in Settings, then Connectors. Also remove `CLOUDFLARE_ACCOUNT_ID`, `CLOUDFLARE_API_KEY` and `SKYPHUSION_AI_API_KEY` from `wp-config.php` and from the environment.
* During the hold, a hidden or deleted post stays in the answers of the old index. Search and the assistant can still read the index and use neurons. Answer before you uninstall. During a hold, uninstall changes nothing at Cloudflare and deletes the list of waiting removals.
* The hold does not protect every copy. A copy with the same Site Address, or with 0.9.6 or earlier, is not on hold. See docs/embed-cli.md for the other limits.
* With a gateway id saved, embedding, text tool, image, speech and translation calls now go through the gateway on api.cloudflare.com and name it in a header. A gateway that needs authentication now takes these calls on the first try.
* Chat calls and the other model calls now have separate one hour fallbacks to direct Workers AI. The notice says which calls go direct, the code when the gateway gave one, and the end time in UTC. A direct call gets no log, cache, rate limit, guardrail or spend rule of the gateway.
* A fallback now starts only on a refusal code of the gateway, and for chat also on a failed connection with no reply. Chat no longer goes around a rate limit (429). The call returns the error.
* A chat call that times out no longer sends chat away from the gateway, with or without retry headers.
* For custom code: `skyphusion_ai_provider_post()` given the old gateway run address now returns a `WP_Error` and sends nothing. It takes a route, the current chat address, or an address under `https://api.cloudflare.com/client/v4/accounts/`. A call built from `skyphusion_ai_provider_run_url()` alone does not use the gateway.
* A spent embeddings limit now shows its own error message.
* Large deletes: after a post is stored again, the plugin removes the old record of a delete. That record could make a later delete skip entries that were in the index.
* A large post stored by 0.9.1 is now removed in groups of at most 100, with a time limit. It can need more than one run. A save that removes entries from two places waits one time limit, not two.
* A post that the plugin never sent to the index no longer leaves a removal that waits. Removals that wait already stay.
* `embed reconcile` now removes records of posts that are gone from the database, and says `unread` when it cannot list the records. `embed move` counts only the entries that are in the target index.
* With a category or tag filter, a failed read of the terms of a post no longer stores or removes it. The rules for posts that are not public still apply.
* Rebuild: if the reply to a new index was lost and the index is empty, the rebuild notice now clears. After a retry from WP-CLI that stores the failed posts, the last run shows as done.
* The settings screen no longer says that the index exists while the index name is refused. `wp skyphusion-ai set` no longer prints a warning about `--color`.
* Uninstall now also deletes the records that large deletes leave behind. On a network, it also deletes the local count, removal and cache rows of the other sites, up to 1000 sites in about 20 seconds. Their settings and scheduled events stay.

= 0.9.6 =

* A post with more than 100 stored passages is now removed from the search index when you hide or delete it. Cloudflare refuses a delete of more than 100 entries at once. So before this version such a post stayed in the index. The plugin now sends the delete in groups of 100.
* After the update, a removal that Cloudflare refused before goes through in a later run. You do nothing, but it needs WP-Cron. A very long post can need more than one run. Until the last group is deleted, the settings screen counts the post as one that waits for removal.
* Limit: if a save of a very long post is cut off while a delete of the same post is not complete, and the text is then made shorter, some old passages can stay in the index.
* If the site uses the assistant Worker, deploy the Worker again to get the Worker change below. The old Worker stays in use until then.
* Assistant Worker: when the text model call fails, or an answer stops before its end, a visitor gets a clear message.
* Assistant Worker form: when the script of the page does not run, the question of a visitor does not go into the page address. This needs no new deploy. Clear your page cache.
* The settings screen, the deploy notice and WP-CLI give a warning when the saved site address does not use https.
* The texts for a Worker removal that Cloudflare did not confirm are more exact.
* `wp skyphusion-ai embed reconcile` now also reads stored posts that the settings leave out, and removes their entries. It can remove more than before. Use `--dry-run` to see the counts first. It keeps, and counts, entries that are recorded for another site address.
* `wp skyphusion-ai embed` stops with a message when an action gets an option or a word that it does not use, such as `rebuild --yes` or `purge --yes`. Check your scripts. See docs/embed-cli.md.
* A post whose chosen fields hold only HTML comments, tags that show nothing, or dynamic blocks (such as a synced pattern or a query loop) now counts as a post with no text, when its title is empty or is not a chosen field. The next save or reconcile removes its old entry from the index.
* The 10 second limit of a run also applies after a failed database query.
* After Run or Rebuild, a refused index name shows at the top of the page, with a link to the field. The rebuild notice does not show next to it.
* WP-CLI does not print "invalid synopsis part" warnings for the commands of the plugin.
* The suggested privacy text and this readme say more exactly when AI Gateway can keep a log entry, and what a Logpush job exports. If you copied the text into your privacy policy, read the new one.
* docs/embed-cli.md has a warning for a copied site, such as a staging site. A copy that uses the same Cloudflare account and index can remove entries of the original site, also when you do nothing. Read the warning before the first visit to the copy.

= 0.9.5 =

* After the update, the plugin checks the index that you use now one time, and stores posts that are missing. It starts about 10 minutes after the update and needs WP-Cron. A complete index costs no neurons. The check is not planned when embeddings are off or when the site uses the Workers for Platforms bridge.
* If the site uses the assistant Worker, deploy the Worker again to get the two Worker changes below. The old Worker stays in use until then.
* Assistant Worker: when the index cannot be read, a visitor gets a clear message and no text model call is made.
* Assistant Worker: when no page of the site is found for a question, a visitor gets a fixed answer and no text model call is made.
* When the reply to a request to remove the Worker is lost, the plugin reads the account again, two times at most. It says that the Worker is removed only when Cloudflare says that it is not there.
* A removal that waits does not slow a run now. Removals have their own WP-Cron event.
* A retry of a long list of waiting removals sends the first removals before it reads the rest of the list.
* If a check finds missing posts and the request ends early, the next event starts the run that the check counted.
* The check does not skip an entry that has a saved time more than 5 minutes in the future.
* When the address of the site changes, a post is stored again at its next save or in the next run, so search can find it. This works for posts stored with 0.9.5 or later. For older ones, run `wp skyphusion-ai embed rebuild`, which spends neurons. Where `WP_HOME` follows the host of the request, a save or a run under another host stores posts again, and the daily limit counts it.
* `wp skyphusion-ai embed retry` counts each post that it stored.
* `wp skyphusion-ai embed status --store`, `embed reconcile`, and `related show` say when a read or a removal did not work. Site Health and the status show no count for an index that is not confirmed. A script that reads this output can see new values. They are in docs/embed-cli.md.
* The Delete index button gives one message for a box that is not selected and another when Cloudflare did not confirm the delete.

= 0.9.4 =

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

= 0.9.3 =

* After you update: press Run, or run `wp skyphusion-ai embed run`. Then look above Index name in the Embeddings settings. If the screen says that the name is already in use, remove the assistant Worker if the site has one, save another index name, and press Run again.
* The plugin marks each index that it makes. Before it stores entries, takes an index that is there, moves entries or deletes an index, it checks that the index belongs to this site. If it cannot confirm that, it asks for another index name. Each site needs its own.
* A new index name means that the site stores its content again. That spends Workers AI neurons, within the daily embeddings limit.
* When you delete a post permanently, the plugin checks the images of that post again. It removes the entries of the images that visitors cannot open.
* The records of stored entries hold up better when a save, a run and a move work at the same time.
* After a downgrade to 0.9.1 and an update, the plugin removes every passage that either version recorded.
* A run makes an index again when it was deleted outside the plugin. If the first entries fail just after that, run `wp skyphusion-ai embed retry`.
* A copy of a site has the same mark as the original. Clear the account ID and the token on the copy.
* The limits of these checks are in docs/embed-cli.md, under "Whose index it is".

= 0.9.2 =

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

= 0.9.1 =

* After you update: if you deployed the assistant Worker, deploy it again or remove it. An update does not change a live Worker. If your site uses a full-page cache, clear it.
* Remove the Worker: a new button on the settings screen, and `wp skyphusion-ai worker remove`. It deletes the Worker from your Cloudflare account. Forget this Worker clears only the saved record. Deleting the plugin tries the same removal once. A reset does not run while a Worker is saved.
* The assistant, member search, and related pages check each match for the current reader before they show it. The last assistant result is kept for a signed-in user only. A reload shows a signed-out visitor an empty form.
* A Worker deploy now needs the assistant on, its audience public, and Include private posts off. It waits five minutes after the plugin removes an entry from the index. See "Who can see a match from the stored pages?" in the FAQ.
* The assistant Worker limits the length of a question, the length of an answer, and the number of requests in a minute. Each deploy makes a new secret for the hourly call and stores it as a Worker secret.
* The hourly Worker task now writes empty SEO descriptions. Before, it wrote only image alt text.
* Settings labels are tied to their fields for screen readers.
* The old `cloudflare_ai_search_*` and `cloudflare_ai_provider_*` function names load only when no other plugin defines them.

= 0.9.0 =

* Search results link the right variation. When a query names a variation SKU, or attribute terms such as a colour that fit exactly one variation, the source link opens that variation. The card shows its SKU, stock status, and count from WooCommerce at the time of the search, as the Publish WooCommerce stock setting allows. With no fit or several fits, the link opens the parent product as before.
* The exact-SKU link for a variation leaves out attributes set to "any".
* Check the connection: the product URL is now optional. The result shows the HTTP status and says whether a result mentions your text. A text-only check needs at least 3 characters. Only an administrator can run the check, and it does not store your query. The check caps the response size and refuses unsafe URLs.
* The readme has a search-only setup guide for a new WooCommerce store: coming soon mode, the stock setting, the endpoint address, the public endpoint rate limit, and the delay before a stock change reaches the index.
* Development: the search benchmark repeats runs, records scores, and has request ceilings. CI answers the merge queue.

= Older versions =

The entries for 0.8.0 and older are in [the changelog file](https://github.com/skyphusion-labs/skyphusion-ai/blob/main/docs/changelog.md). The plugin folder has the same file, `docs/changelog.md`.

== Upgrade Notice ==

= 0.9.9 =
On a network, uninstall now also deletes the settings and events of other sites, within limits. Before you delete the plugin, select Remove the Worker on each site that has one, then check Workers and Pages at Cloudflare. A Worker from 0.9.8 needs no new deploy.

= 0.9.8 =
Uninstall now tries to remove the assistant Worker also when the API token is saved only on the Connectors screen, and deletes that saved token. If you install the plugin again, save the token again. Then check Workers and Pages at Cloudflare.

= 0.9.7 =
A changed or copied Site Address can stop changes to the index and Worker until you answer "copy" or "address changed" (Settings, Skyphusion AI, or wp skyphusion-ai embed site). Custom code that uses the old gateway address now gets an error.

= 0.9.6 =
Posts with more than 100 stored passages are now removed from the search index when you hide or delete them. Refused removals run again on their own. This needs WP-Cron. If the site uses the assistant Worker, deploy the Worker again.

= 0.9.5 =
The plugin checks your index one time after the update and stores missing posts again. This needs WP-Cron. If the site uses the assistant Worker, deploy the Worker again. The old Worker stays in use until then.

= 0.9.4 =
The plugin now checks a new search index after a run and stores missing entries again. The update does not check the index you use now. If you made that index again under a used name, run wp skyphusion-ai embed rebuild once. That spends neurons.

= 0.9.3 =
Press Run after the update. If the Embeddings settings say that the index name is already in use, remove the assistant Worker if the site has one, save another index name, and press Run again. Each site needs its own index name.

= 0.9.2 =
Deploy the Worker again, clear the page cache, press Run (and Run before Reset). Until then the site answers on its own. Give each site its own index name. A rebuild notice shows; a rebuild spends neurons. Private posts need the token permission Workers Scripts, Read.
