# Worker

The plugin can deploy one Worker on your Cloudflare account.
You use the button on the settings screen.
You can also run `wp skyphusion-ai worker deploy`.
Both actions call the same function.

The Worker needs the embedding index.
Press Run the embedding sync before the first deploy.
If the index does not exist, the deploy stops and names this step.
`wp skyphusion-ai embed run` does the same sync only when embeddings are on.
It does not turn them on.

A successful deploy saves a `workers.dev` address.
A failed deploy does not save an address.
A blank address keeps the call on your site.
That call streams the answer as it is written.
The page does not show the API token.

The Worker finds matching pages in one step.
It embeds the question with `@cf/baai/bge-large-en-v1.5`.
It reads the Vectorize index on your account.
It does not call your site between those two steps.

The Worker sends the text model the question and the titles of those pages.
It does not send the text of the pages.
Then it streams the answer.
When no page of this site matches the question, the Worker answers "No page on this site matches that question."
It does not call the text model for that answer.
The embedding call and the rate limit still apply.
When the Worker cannot search, for example when the index does not exist, it answers with status 503.
The chat shows "The assistant cannot search this site now. Try again later."
Member search then reports that it is not available. It does not report an empty list.
When the text model call fails before the answer starts, the Worker answers with status 503.
The chat shows "The assistant cannot answer now. Try again later."
The Worker does not make the call again. The request still counts for the rate limit.
When the answer stops after it started, the chat shows the part that came.
It then shows "The assistant did not finish the answer. Try again later."
The browser does not send that part as an earlier turn.
The same applies when the model sends an error inside the answer, or sends no text.
The chat shows these messages in English.
A product answer shows the image, the SKU, the stock status, and the managed count.
The answer links to the product.
It does not add the product to the cart.
A chat of more than ten turns does not send every earlier turn to the model.
The Worker summarizes the older turns in one short block.
That summary is one text call.
The page still shows every turn.
The Worker does not store the chat.
The Worker reads the visitor IP address. See Visitor IP address.
Member search asks for the page list only.
It does not ask for a generated answer.
A logged-out visitor does not call the Worker.

The Worker calls your site once each hour, at minute 0 UTC.
The site checks the limit and builds the prompt.
The Worker runs the model.
The site writes the text.
The site does not run that model on its own hourly task while the Worker address is saved.
A blank address keeps the hourly task on the site.

The Worker does not store posts.
The Worker does not store the neuron ledger.
The public search snippet is a separate script.
The snippet pin stays `0.0.25`.

A saved gateway id goes on each model call.
A blank gateway id leaves those calls on the AI binding.
The option name is gateway.
The five metadata fields match the PHP tags.
The fields are the site, the feature, the model, the user, and the tool.
The user field is empty.
The Worker does not know the WordPress user.
Embeddings stay on `@cf/baai/bge-large-en-v1.5`.
A saved dynamic route changes text calls.
The model id is dynamic/ plus the route.
Embeddings do not use that route.
Vectorize stays on the Vectorize binding.
It does not go through AI Gateway.
Cache follows the cache choice at deploy time.
A cache value of 1 sets 3600 seconds.
A cache value of 0 skips the cache.
A missing choice adds no cache field.
With a saved gateway id, each call also sends a log choice, `collectLog`.
For a text call, it is true only when Log prompts is on.
For an embedding call, it is false.
The choice replaces the log setting of the gateway for that call.
With true, AI Gateway stores a log of the call. A log can hold the prompt and the response.
With false, AI Gateway stores no log entry for the call, and so no request or response body.
A Logpush job on the gateway is different. It exports logs whatever the log choice is.
The export holds the encrypted request and response bodies, also when Log prompts is off.
Cloudflare names two exceptions for the stored log.
A request paid through Unified Billing or through Machine Payments (x402) is always logged.
That log holds metadata and billing details, and no request or response body.
A Workers AI call is paid that way when the gateway uses Unified billing for Workers AI.
With no saved gateway id, the Worker sends no log choice.
This follows the Cloudflare pages on [logging](https://developers.cloudflare.com/ai-gateway/observability/logging/)
and on [Logpush](https://developers.cloudflare.com/ai-gateway/observability/logging/logpush/).
It was not checked against a live gateway.
A later gateway or model change does not update a live Worker.
The settings screen says when that Worker is behind.
Deploy the Worker again to send the new values.
A blank gateway id clears the gateway option on that deploy.
The docs for the binding are at https://developers.cloudflare.com/ai-gateway/usage/worker-binding-methods/

## Settings that the Worker does not apply

An assistant Worker does not apply these settings of the site:

- Blocked topics and their reply.
- The check of the question before the answer.
- Extra instructions.
- Turnstile.
- The daily neuron budget.
- The daily assistant limit.
- A saved assistant prompt.
- Saved chats.

The Assistant Worker section of the settings screen names those that are in use on this site.
`wp skyphusion-ai worker deploy` prints the same warning.
To apply these settings, remove the Worker. Then the assistant runs on the site.

The Worker uses fixed English messages.
For a chat question, it does not run the `skyphusion_ai_prompt` filter.
The site does not count the neurons that the Worker uses.
The site can use a saved answer from its own prompt cache. The Worker has only the cache of the gateway.

## Limits

The Worker refuses a request that is past a limit.
It does not cut or repair the request.
The question holds at most 500 characters.
A chat request holds at most 20 earlier turns.
An earlier question holds at most 500 characters.
An earlier answer holds at most 1500 characters.
The request body holds at most 131072 bytes.
The browser sends the last 20 turns and cuts each one to these limits.
The page still shows every turn in full.
The answer holds at most 600 tokens.
The summary holds at most 120 tokens and 400 characters.
The caller cannot choose the model.
The Worker uses the model that the last deploy saved.

## Rate limit

Each client can ask 10 questions in 60 seconds.
All clients together can ask 30 questions in 60 seconds.
A client is one IPv4 address, or the first 64 bits of an IPv6 address.
An IPv4-mapped IPv6 address, in any spelling, counts as its IPv4 address.
The Worker answers with status 403 when the client address is not an IP address.
A Worker from an older version has older rules. Deploy again when the settings screen says that it is behind.
The Worker answers with status 429 past a limit.
If the limiter is not available, the Worker does not answer.
Cloudflare counts per location, and the counts are approximate.
The Worker is outside the daily neuron budget of the plugin.
The rate limit is not a spend cap.
It lowers the number of requests only.
If you need a spend ceiling, use AI Gateway with its own limits on the Worker.
The deploy sends the saved gateway id, so save one before you deploy.
Then add a [policy](https://developers.cloudflare.com/ai-gateway/features/policies/) on that gateway.
The public search box has its own settings.
See [Search results](../README.md#search-results).

## Member search and the site secret

The member search call needs the site secret.
That call returns the page list and no answer.
A chat answer needs no secret. It also lists up to five pages that match.
Your site sends that secret.
Cloudflare stores it as a secret binding.
Each upload that Cloudflare accepts carries a new secret.
Your site saves it, and the old one stops working.
If the reply from Cloudflare is lost, the Worker may hold the new secret.
Your site then keeps the old one and still accepts it.
Member search and the hourly task stop until you deploy again.
If the reply to a first deploy is lost, your site saves only the Cloudflare account id.
The address shows as not saved, and reset does not run.
Deploy again, or select Remove the Worker.
Only one deploy or removal runs at a time.
A Worker that an older plugin version deployed keeps the secret as plain text.
Deploy again to replace it.
The chat accepts only requests that name your site as their origin.
The origin is the scheme, the host and the port of the Site Address in Settings, General.
An origin has no path. So the chat page also sends the key of its site: the host, the port and the path.
The site key is public: every chat page holds it. A caller outside a browser can send it.
The Worker answers a chat only when that key is its own.
After a deploy, clear your page cache. A stored copy of a page without the key gets no answer.
The chat works only on that address, with its exact scheme and host.
A site that also answers on a second host, such as `www`, needs a redirect to the saved host.
A host with letters that are not ASCII is saved in its `xn--` form. That step needs the PHP `intl` extension.
Without it, the plugin does not deploy for such a host. It can still remove the Worker of this site.
The deploy stops when the Site Address does not give an origin that the Worker can check.
Deploy again after you change the Site Address.
Then rebuild the index. The assistant shows only pages that are stored for the present address.
This stops other web pages in a browser.
It does not stop a caller outside a browser, which can send any origin.

## Visitor IP address

The Worker reads the visitor IP address on each chat request.
It gives the address to Workers rate limiting on your own Cloudflare account.
For IPv6, it gives the first 64 bits only.
The address is the key of a counter. The counter covers 60 seconds.
The Worker does not write the address to storage or to a log.
It does not send the address to your site, to the model, to the gateway tag, or to Skyphusion.
The purpose is to limit the number of requests.
You can turn on Cloudflare Worker logs on your account.
That is your choice. The plugin does not control those logs.

## One Worker on one account

Two sites on one Cloudflare account use the same Worker name, `skyphusion-ai`.
One account holds one Worker of this plugin.
Before each upload, the plugin reads the site address saved in the live Worker.
If that address is this site, or there is no Worker, the deploy goes on.
The scheme does not count. The host, the port and the path must be equal.
If the Worker serves another site, the deploy stops and names that site.
To replace it, select the replace button under that message.
You can also run `wp skyphusion-ai worker deploy --replace='<address>'`.
Use the address that the message shows.
The chat on the other site then stops.
Its pages can still show the chat box, because that site does not know about the change.
Each question there gets the answer "This chat does not belong to this site."
On that site, select Forget this Worker. It then answers through the site again.
A site that changed its own address uses the same choice.
The plugin does not save the choice. The next deploy checks again.
On a multisite network, only a network administrator can use the replace button.
WP-CLI does not check a user role. A person with shell access can replace the Worker.
If the Worker does not name one site, the plugin does not replace it.
Check it in the Cloudflare dashboard.
If the plugin cannot read the Worker, it does not deploy.
The plugin reads the address again after the upload.
It tells you when another site deployed at the same time.
These checks stop a mistake. They do not stop a person who has a token for the account.

## Which pages a site shows

Give each site its own index name. Two sites must not share an index.
The plugin does not store text in an index when it finds that another site made it or uses it.
This check has limits. See [Whose index it is](embed-cli.md#whose-index-it-is).
If another site replaced or deleted an entry, rebuild the index.
Each entry holds the key of its site: the host, the port and the path of the Site Address.
Search, related posts, member search and the assistant show only entries of this site.
An entry that an older version stored has no key. Its address decides.
A page whose address is over 200 characters is missing until the rebuild.
Without the PHP intl extension, a host that is not ASCII gets no key. There such a page stays missing after a rebuild too.
A site at the root of a host also accepts such an entry of a site in a subdirectory of that host.
A rebuild on the site in the subdirectory ends this.
After you change the Site Address, a site with an index, a Worker or a record of them is on hold until you say if the address changed or if the site is a copy.
During the hold the plugin does not deploy, remove or forget a Worker, and it changes no index entry.
See [A copy of a site, or a changed address](embed-cli.md#a-copy-of-a-site-or-a-changed-address).
After you say that the address changed, deploy the Worker again and rebuild the index.
A copy that you separate from its original forgets the Worker record. The Worker of the original stays live.
Two installs with the same Site Address have the same key, so such a copy is not on hold.
It can replace and remove entries of the original, and it can remove the Worker of the original.
Before you use such a copy, clear the account ID and the token on it.

Deploy the Worker again after an update only when the changelog says that the Worker changed.
The site does not send visitors or member search to a Worker that version 0.9.1 or earlier deployed.
Until you deploy that Worker again, the assistant answers through the site, inside the daily neuron budget.
The site does the same for member search.
The old Worker address still answers a direct call.
Every site on the account that shares an index must update, and must deploy a Worker that old again.

The key is not a secret.
A person with a token for the account can store an entry with the key of this site.

`WP_HOME` and the `option_home` filter change the address that the plugin reads.
Do not build `WP_HOME` from the Host header of the request.

## http and https

The Worker accepts the chat only from pages with the same scheme as your Site Address.
If the Site Address starts with http, the chat works only on http pages.
The deploy says this when it succeeds.
The plugin reads the saved Site Address, which is the value that the deploy sends to the Worker.
If that address does not use https, the settings screen and the deploy also show a warning.
WP-CLI shows the same warning. The plugin warns only. It does not stop the deploy, so a local test site can go on.
The hourly task sends the Worker secret to your site. On http, the secret is not encrypted on the way.
A person who reads it can call the two task routes of your site, `backfill-next` and `backfill-save`.
That person can read the next task.
That person can save a short description or image alternative text on any post where that field is empty.
That person can also call the page lookup of your Worker, which has no rate limit.
A deploy that succeeds makes a new secret.
Set the Site Address to the final https address of your site.
A redirect can change the POST request of the hourly task.

If the Site Address changes from http to https, the site stops using the Worker until you deploy again.
A notice tells you to deploy.

A deploy does not move a live Worker from https to http.
It stops and uploads nothing. Change the Site Address to https in Settings, General, then deploy again.
If you want http, remove the Worker first, then deploy.

This stop covers a live Worker of this site only.
When you choose to replace the Worker of another address, the deploy goes on.
It says that the chat works only on http pages.

If the saved Site Address does not start with http or https, the plugin does not deploy.

## A deploy that is not confirmed

The reply from Cloudflare to an upload can be lost. A request can also stop during the upload.
The site then cannot know if the new Worker is live.
Before each upload, the plugin saves the time of the deploy.
For a first deploy, it also saves the account id.
If it cannot save them, it does not upload.
The settings screen shows a warning until the next good deploy, or until the Worker is removed.
Forget this Worker, a reset and an uninstall also delete the warning.
A 4xx reply in JSON means that Cloudflare refused the upload.
The site then keeps the state from before that try.
After each other failed reply, or no reply, the warning stays.
The warning changes nothing else. A deploy and a removal still read the live Worker.

## A removed page can stay in answers

Cloudflare Vectorize accepts a delete and applies it later.
So a page can stay in answers for some minutes after it is a draft, private or deleted.
The assistant Worker can still name its title in that time.
In one run of a live test on 2026-12-29, on one test account, this took more than 5 minutes.
No upper limit is known. One run does not give a usual time.
The Worker does not check the page with your site.
If a page must not stay in its answers, remove the Worker. That stops its answers at once.
The assistant on your site then answers, and it checks each post before it shows it.

## Upgrade and removal

A plugin update, a reset or a changed setting does not change a live Worker.
The old script and its values stay live until you deploy again or remove it.
The site sends visitors and member search only to a Worker that this version, or a later one, deployed for the present Site Address.
The settings screen says when the live Worker is behind.
A Worker that version 0.9.2 to 0.9.5 deployed stays in use after an update.
The settings screen says that it is behind.
It gets the changes of the Worker script only when you deploy again.

To remove the Worker, select Remove the Worker on the settings screen.
You can also run `wp skyphusion-ai worker remove`.
Both actions call the same function.
The deploy saves the Cloudflare account id.
If your current account id is different, the removal stops and names the account to use.
A deploy by an older version saved no account id.
For such a record, the removal and the deploy compare the saved address with the workers.dev name of your current account.
They stop when the names differ, or the name cannot be read, or the saved address is not on workers.dev.
The message names the account that was checked.
The removal message also names the account when it succeeds.
An older reset could clear the saved address too.
With no saved address there is nothing to compare, so check your other accounts in the dashboard if you changed your account id.
The plugin reads the site address saved in the Worker first.
It does not delete a Worker that serves another site.
It does not delete a Worker that does not name one site.
If the reply to the delete is lost, the plugin reads the Worker again.
If the Worker is still there, or the plugin cannot check, the plugin waits 2 seconds and reads one more time.
The second read decides.
If the Worker is gone, the removal is done.
If the Worker is still there, the message says so.
If the plugin cannot check, the message says that the Worker may be deleted. The saved record stays.
Then select Remove the Worker again.
If Cloudflare refuses the read or the delete, the message gives fixed text and the error code only.
A message with no error code does not name one.
If the reply to the delete is lost and the Worker on the account then serves another site, the plugin cannot tell if the delete worked.
The message says so, and the saved record stays.
The saved address is cleared only when Cloudflare confirms the removal, or says that there is no such Worker.
The button works with no saved address, because an older version could reset the address and leave the Worker live.

A deploy also stops when your current account id is different from the saved one.
Remove the saved Worker first.
It does this before any call to Cloudflare.
While the accounts differ, the site does not use the saved Worker.
The settings screen names the account that still has it, where the Worker is still live.

Reset does not run while a Worker is saved. Remove the Worker first.
Reset also does not run while a deploy or a removal is running.
After an update from 0.9.1, press Run before you use Reset, because a run records the places.

Uninstall tries the removal once, with a short time limit.
It needs the account id and the API token.
The token can be in the environment, in `wp-config.php` or on the Connectors screen.
The Worker stays if Cloudflare does not answer, or if the token is no longer valid.
It also stays in these cases:

- The site is on hold, because its address changed or it is a copy.
- A deploy or a removal is running.
- The account id in the settings is not the account of the saved Worker.
- The Worker serves another site, or does not name its site.
- Another copy of the plugin is active on the site.

On a network, uninstall removes the Worker of one site only: the site where uninstall runs.
The Workers of the other sites stay, and their records and saved tokens are deleted.
Before you uninstall on a network, remove the Worker on each site that has one.

There can be other causes, so always check.
To check, open the Cloudflare dashboard.
Open Workers and Pages and look for `skyphusion-ai`.
If it is there and it is yours, delete it in its settings.
The hourly trigger goes with the Worker.

While a Worker is saved, or a deploy is not confirmed, the Plugins screen shows a notice below the row of this plugin.
WordPress shows it only while the plugin is active, so remove the Worker before you deactivate the plugin.
In the Network Admin, the notice also shows when no site has a Worker.
WordPress shows it there only when the plugin is active on the network or on the main site. It does not read the records of the sites.

When you uninstall with WP-CLI, it shows a warning if the removal is not confirmed.
With no record of a Worker and no unconfirmed deploy, it shows a warning only when Cloudflare did not confirm a delete. So always check Workers and Pages in the Cloudflare dashboard.
The warning gives the reason, the script name, the account id and the address.
It shows the address without a path, and only in the form that a deploy saves: `https://skyphusion-ai.<name>.workers.dev`. For all other values, and for an address with a port, it shows "not saved".
On a network it also names the saved Workers of the other sites, at most 20, and then gives the number of the rest.
It names only the sites that uninstall read.
If you delete the plugin on the Plugins screen, there is no such warning after the delete.
A warning can also be missing for a Worker on an earlier account, if the plugin did not record that deploy in full and a later deploy used another account.

Uninstall then deletes the API token that is saved for this plugin on the Connectors screen.
If you install the plugin again, save the token again.
On a network it deletes the token, the settings and the events of each site that it reads, at most 1000 sites in about 20 seconds.
It deletes the tokens of all these sites first.
Sites that it did not reach can keep their settings, events and token. WP-CLI then shows a warning with the number of clean sites.

If another copy of the plugin is active on a site, uninstall deletes nothing of that site.
Its token, settings, events, Worker record and Worker stay, because the other copy uses them.
This is the same for the site where you uninstall and for the other sites of a network.
To delete this data, delete the last copy of the plugin too.
When data stays for this reason, WP-CLI shows a warning for the site where you uninstall, and one warning with the number of other sites that kept their data.
If uninstall stops at its limit, that number has only the sites that it read.
Uninstall reads the lists of active plugins of each site, and it sees a copy that is loaded while it runs.
If that loaded copy is not in the lists, a must-use plugin can load it on each site. Then uninstall deletes nothing on the whole network.
Uninstall does not see a copy that a must-use plugin loads on some of the other sites only. Those sites lose their data.
If such a copy is also in the lists of the site where you uninstall, the other sites that do not list it lose their data too.

Text and records that the plugin saved with your posts stay on each site.
It does not change a token in `wp-config.php` or in the environment.
The token stays valid at Cloudflare. To end it, delete it in the Cloudflare dashboard.

To use a token that is saved on the Connectors screen, uninstall loads the WordPress AI Client classes of this plugin.
If the AI Client on the site does not fit this version of the plugin, the first delete can show an error.
When a PHP error stops the uninstall, the saved token is deleted on that first try, also with `wp plugin uninstall`.
The settings and the Worker record can stay.
Delete the plugin again.
Do this in less than one day.
For one day after that error, a new delete does not load the AI Client.
So it finishes, but it cannot use the token and it does not remove the Worker.
Then look for the Worker in the Cloudflare dashboard, as above.
A later delete loads the AI Client again, because you can have repaired the site by then. If it shows the error again, delete the plugin once more.

If an uninstall ends with a PHP error, run it again.
The saved token can stay until then in these cases:

- In a terminal, WP-CLI asks to run the command again, and you answer no.
- A `wp-content/php-error.php` file on the site ends the request.
- WordPress recovery mode is active, and WordPress redirects.

### Private posts

Private posts are stored only when the plugin finds no assistant Worker that can read this index.
The check reads only the Worker named `skyphusion-ai` on this account.
Another Worker, or a person with the API token, can read the index.
A private entry that was stored before another site deployed a Worker can stay for up to one day.
The daily task needs WP-Cron.
Before the plugin stores a post that is not public, it reads the Worker settings on the account.
It stores the post when the account has no `skyphusion-ai` Worker, or when that Worker serves another site and reads a different index.
If the plugin cannot check, it does not store the post.
The API token needs the Workers Scripts, Read permission for this check.
With no permission, private entries that are already stored stay in the index, and the settings screen says so.
A daily task removes them when it can see that a Worker reads the index.
A stored public post that becomes private is removed at its save when the plugin sees such a Worker.
The plugin keeps the answer of that read for 30 seconds at most.
While this site has a saved Worker record, private posts are not stored.

### Forget this Worker

Use this only when you cannot reach the old account, you already deleted the Worker in the dashboard, or another site replaced it.
Select Forget this Worker on the settings screen, tick the box, and confirm.
You can also run `wp skyphusion-ai worker forget`. The command does not ask you to confirm.
It clears the saved record on this site and makes no call to Cloudflare.
It does not stop a live Worker.
A live Worker keeps its address and keeps using your account.
Before you include private posts, check in the Cloudflare dashboard that the Worker is deleted.
It names the account and the address that were saved.
If that Worker serves this site, delete it in the Cloudflare dashboard, under Workers and Pages.
After this, the reset and a new deploy run again.
