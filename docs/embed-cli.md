# Embedding commands

`wp skyphusion-ai embed` runs the Vectorize jobs.
`wp skyphusion-ai related` builds and prints related lists.
An option that an action of `embed` does not use stops the command, and nothing is done. So a mistyped `--dry-run` does not run the real command.
Only `search` takes words after the action. An extra word stops each other action, so `reconcile dry-run` does not run the real command.
`--no-yes`, `--yes=false`, `--yes=0` and `--yes=no` are not a yes.
`--no-dry-run` and `--dry-run=false` stop reconcile. Use `--dry-run` alone, or leave it out.
The vectors stay in the merchant's Cloudflare account.
The commands do not send the text to Skyphusion.

`wp skyphusion-ai embed status` prints the index, the switch, and the local counts.
Add `--store` to also print the index's own vector count.
That count is `vectorCount` from the index info call.
The info call is documented at https://developers.cloudflare.com/api/resources/vectorize/.
`embed_vectors=unread` means that the plugin could not read the count.
`embed_vectors=unconfirmed` means that the index was not checked on the account that is saved now. The plugin reads no count then.
`embed_vectors=not_created` means that the settings record no index.

Status also prints where the stored entries are.
`embed_place_unknown=` counts the posts whose record from 0.9.1 or earlier has no known place.
`embed_unremoved_here=` counts the hidden or deleted posts that wait for removal from the saved account.
`embed_unremoved_other=` counts those that wait for another account.
`embed_unremoved_account=ID:N` gives each such account id and its count.
The ID is `invalid` when the stored value is not an account id.
Save that account again to remove them.
The daily task, a run, a rebuild, a retry and a reconcile try the waiting removals first.
One such try does at most 20 removals and stores. In a list of more than 200, posts that are not published or have a password come first.
The try sends the removals of those posts before it reads the rest of the list.
When there are many of those, one of the 20 is for the other removals, and one is for a store. The next try goes on in the list.
A try looks for its work for about 10 seconds. When one third of the PHP time limit is shorter, it uses that time, but not less than 2 seconds. It reads at least 200 rows.
After two times that time, the try sends no new removal or store, but it sends at least one of each kind that it found.
When the server ends a try early, the next try still goes on in the list. A store that the ended try did not do is done when the list comes round to it again.
One try runs at a time. A try holds its lock for 240 seconds at most, so a try that the server ends does not hold back the next one.
One delete that Cloudflare accepts ends a removal. When a store of the same post may still be on its way, the plugin sends one more delete at a later try, and the removal waits until then.
Cloudflare deletes at most 100 entries for one request. So a long post is removed in groups, the last passages first. When the time of one try ends, the removal waits, and the next try goes on from there. One save of a post has one time limit for all places of the post. The limit is about 10 seconds, or less when the PHP time limit is short. Each place gets at least one group.
A hidden or deleted post is removed, or waits, also when no index is set up.
When the store of a new post stops before its text is sent, no removal waits for that post later. For example, the model call fails. A removal that already waits, and that an earlier version made, stays.
For some seconds after an index is made, Cloudflare can refuse a delete. The plugin does not wait then. The removal waits for a later try, and the settings screen counts it until then.
A store that has fewer passages than before also deletes the extra passages. When that delete is refused, the post counts as failed, and a later try stores it again.
`embed_unremoved_unknown=` counts those with no known place.
`embed_unremoved_not_in_index=` counts the ones that a read did not find in the index in use now.
`embed_unremoved=unread` means that the list could not be read.
`embed_embedded=` counts only posts with a known place.

When private posts are included and cannot be stored, `embed status` prints `embed_private=not_stored_worker` or `embed_private=not_stored_unchecked`.
With either value it can also print `embed_private_in_index`, the number of posts that are not public and are still in the index.
A move does not copy a private post that may not be stored. It prints the number as `embed_skipped`.
`embed_skipped` also counts a post whose entry belongs to another site.
See [Private posts](worker.md#private-posts).
If the reply to a store is lost, the plugin records that the index may hold the post.
A later removal then deletes it.
A move to another index stops at the start when the site stores through the Workers for Platforms bridge.

Cloudflare Vectorize accepts a delete and applies it later.
So a page can stay in answers for some minutes after it is a draft, private or deleted.
The assistant Worker can still name its title in that time.
In one run of a live test on 2026-12-29, on one test account, this took more than 5 minutes.
No upper limit is known. One run does not give a usual time.
If a page must not stay in answers of the Worker, remove the Worker. That stops its answers at once.
See [A removed page can stay in answers](worker.md#a-removed-page-can-stay-in-answers).

`wp skyphusion-ai embed estimate` prints passages, neurons, days, and stored dimensions.
It does not call the model.
A post is split into passages of about 500 characters with a short overlap before Vectorize stores it.
A post has no text when its chosen fields hold only HTML comments, tags that show nothing and white space. It is not stored. A later save or reconcile removes it from the index. A dynamic block is saved as a comment only. So a post whose fields hold only dynamic blocks (a synced pattern, a query loop, a cart block) has no entry when the title is not in the chosen fields or is empty. An old entry of such a post goes at the next save or the next reconcile.

`wp skyphusion-ai embed run` stores the posts that changed.
Each stored entry holds the key of the Site Address, and the plugin saves that key with its record of the post.
After a change of the Site Address, a save of a post, or a run, stores it again also when its text is the same. The daily embeddings limit counts it.
A record that version 0.9.4 or earlier saved holds no key, so an update alone stores nothing again. Such a version could leave a post out of search after the Site Address changed and changed back. To correct that, run `wp skyphusion-ai embed rebuild`.
A host that is not ASCII, on a server with no PHP intl extension, is not compared.
The Site Address is read through `WP_HOME` and the `option_home` filter. Where those follow the host of the request, a save or a run under another host stores posts again.
`wp skyphusion-ai embed reconcile` deletes vectors for posts that no longer belong.
It reads the selected posts, and also each post that has a record of a store, of any type and status. So it also removes the entries of a post type that was turned off, and of a post in the trash.
It first prints `embed_outside_selection=`, the number of posts with a record that the settings leave out, and then sends removals.
`wp skyphusion-ai embed reconcile --dry-run` prints that number and `embed_state=counted`, and changes nothing. Run it first. The dry run does not count the posts that are not public and that leave while an assistant Worker is live. A removal that was wrong costs neurons to store again.
When the saved list of post types is empty, the command says so in one line.
While an assistant Worker is live, reconcile also removes the entries of a post that is not public, as a save does. `embed_outside_selection=` does not count those posts.
For a post that reconcile removes, entries that were stored under another site address are kept, such as entries from before a change of the address, or of the original of a copied site. `embed_kept_other_site=` gives the number of those posts. This protects only records written by version 0.9.5 or later. An older record has no site key, so its entries are removed. A site that is on hold removes nothing.
**On a copy of a site, read [A copy of a site, or a changed address](#a-copy-of-a-site-or-a-changed-address) first.**

After a change of your own Site Address, the entries that were stored under the old address stay for those posts. `embed_kept_other_site=` then stays above 0, and `embed_state=reconciled` prints next to it.
To remove the entries of such a post, save the post again. A save of a post that the settings leave out, or that has no text, removes its entries, also those of another address. A permanent delete of the post does the same. The command does not list these posts.
`embed rebuild` does not remove the entries of a post that the settings leave out, because it reads only the selected posts.
If you cannot save those posts, `embed delete-index --yes` removes every entry of the index, and you must then [give this site a new index](#give-this-site-a-new-index).
`embed_removed=` counts the removals made while the posts are read. It does not count the removals that were sent before the posts are read.
`embed_waiting=` counts the posts that wait to be stored. It is not the `waiting` state, which says that removals wait.
`embed_called=0` says that the embeddings model was not called.
`embed_unread_posts=` gives the number of posts with a record that could not be loaded. Nothing is removed for them, and the state is `unread`.
When the records cannot be listed, nothing is removed and the state is `unread`. When embeddings cannot be read as on, the command stops with `embed_state=off`.
When a removal of a post does not pass, reconcile prints `embed_state=failed`.
`embed_failed_in_reconcile=` gives the number of those posts, with the removals that the command sent before it read the posts.
`embed_removals_waiting=` gives the number of other posts whose removal still waits, for example for its account or for a later run.
When only such removals wait, reconcile prints `embed_state=waiting`. It prints `embed_state=reconciled` only when no removal was refused and none waits.
When the list of waiting removals cannot be read, the line is `embed_removals_waiting=unread` and the state is not `reconciled`.
`wp skyphusion-ai embed rebuild` stores the selection again.
Those three commands and `embed retry` stop while embeddings are off, with `embed_state=off`.
No command of this plugin turns embeddings on. The Run the embedding sync button on the settings screen does, and so does the [REST step](#run-a-step-with-no-wp-cli).
They do not call the model in that case.

Run and rebuild go in steps.
One step stores at most 25 posts, in post id order.
Add `--batch=N` to set the step size, from 1 to 200.
After each post, the plugin saves the last post id it did.
The next step starts after that id.
If a step stops part-way, only the post it was on is sent again.
Each step prints one `embed_step=` line.
The last line is `embed_state=ran` when every post is done.
If the daily embeddings limit stops a step, the last line is `embed_state=limit`, and the next step runs about an hour later.
A run that stopped resumes at the saved id.
If a post could not be stored or removed, the last line is `embed_state=failed`.
`embed_failed_in_run=` gives the number of those posts, and a rebuild is not marked as done.
<a id="a-new-index-can-refuse-a-write"></a>
For some seconds after an index is made, Cloudflare can refuse a write to it.
In the first two minutes the command then waits 20 seconds and tries the same post again, at most 6 times in one run.
If the index is still not ready, the last line is `embed_state=wait`, and WP-Cron goes on in about a minute.
Each new try calls the embeddings model for that one post again. The daily embeddings limit counts each call.
With no account ID or token, the run stops as `blocked`.
A step that is blocked with an account ID and a token stores nothing, but it still removes stored posts that are not public.
One such step checks at most 200 posts and removes at most 20. The next blocked step checks others.

The plugin saves the Cloudflare account that has the index.
After you change the account, the next run reads the new account first.
It creates the index if it is not there. A post save never creates an index, and stores nothing until the run.
If an index of the same name is there, the plugin uses it only when the index belongs to this site.
See [Whose index it is](#whose-index-it-is).
In other cases, save another index name and run again. Each site needs its own.
Until then `embed status` prints `embed_created=unconfirmed`.
If a create is refused or gets no answer, the plugin reads the index and does the same check.
For some minutes after a delete, Cloudflare can refuse the name while a read finds no index.
The run then stops as `blocked` and says that Cloudflare does not accept the name yet. Wait and run again, or save a name that was never used.

After you delete an index, use a name that was never used before.
Cloudflare can accept an entry and not keep it when an index is made again under a used name.
So the plugin checks an index that it made, or that it accepted for the first time.
Such an index has a creation time that the plugin did not save before. Only then does the plugin plan a check. It starts 10 minutes after the end of the run that made or accepted the index.
Other runs plan no check, with two exceptions. A run that ends while a check is planned moves that check to 10 minutes after its own end. A run that ends after a check that gave a number of missing posts plans a new check.
An update from version 0.9.4 or earlier plans one check of the index in use too. The plugin plans it on the first request after the update. When it cannot read the account or the token then, it tries again after 5 minutes. It plans none when embeddings are off then, or through the Workers for Platforms bridge. A check that gave a number of missing posts stays as it is.
WP-Cron runs the check, so with no WP-Cron there is no check:

- It compares the number of entries in the index with the records of this site.
- When there are fewer, it asks for the entries by id. One WP-Cron event makes 25 reads, or more for one long post. The next event goes on after about a minute.
- A write that is less than 10 minutes old is not judged. A saved time that is more than 5 minutes in the future counts as old, because only a clock that was set back gives such a time. When a check left one out and every other entry is there, one more check follows after 10 minutes. It is the last one for this index, unless one of the two exceptions above plans another. That check does not read a write that is less than 10 minutes old when it runs.
- A read with no clear answer changes nothing, and the check tries again after 10 minutes.
- When entries are not there, it starts one more run, which stores only those posts. The daily embeddings limit counts them.
- It starts at most 2 such runs in 24 hours for one account and index name. After that it gives the number of posts and stops.

`embed status` prints `embed_check=waiting` while a check is planned.
`embed_missing=` counts the posts whose entries Cloudflare did not keep after those runs. The settings screen shows the number too.
In that case, [give this site a new index](#give-this-site-a-new-index).
The check does not run while a run is in progress, while embeddings are off, or through the Workers for Platforms bridge.
Through that bridge the plugin gets no creation time of the index, so it does not compare it.
The check compares numbers first. Entries that the plugin has no record of can make the number high enough, and then the check does not find a missing one.
A move does not check the other index, and it compares no creation time after a copy. That index is checked after you save its name and run.

`wp skyphusion-ai embed retry` stores posts whose last store did not finish.
It prints three lines:

- `embed_state=` is `retried`, `limit` or `off`.
- `embed_retried=` is the number of posts that this command stored. It includes the posts that the try of the waiting removals stored.
- `embed_batches=` is the number of batches in which the command read the posts. The try of the waiting removals is not in this number.

The daily embeddings limit stops a retry on that post, as it stops a run step.
The retry then prints `embed_state=limit`, and the post stays failed for the next retry.
A retry does not wait for a new index, as a run does. When Cloudflare refuses the store, the post stays failed until the next run or retry. The check after a new index does not send it. See [A new index can refuse a write](#a-new-index-can-refuse-a-write).

Status, estimate, retry, reconcile, move, and `related refresh` read the posts in batches too.
They use the same post ids and the same batch size as a run, 25 by default.
Add `--batch=N` to set the size, from 1 to 200.
No command loads every post at once.
After each batch the plugin empties the object cache of the request only, with `wp_cache_flush_runtime()`. It never empties a persistent object cache.
A limit: with a persistent object cache that does not support `flush_runtime`, the posts of earlier batches can stay in memory, so memory grows with the number of posts. A very large site can then reach its PHP memory limit. Raise the memory limit for that command.
Each prints `embed_batches=` (or `related_batches=`), the number of batches it read.
These commands do not change the saved position of a run that is in progress.
Move creates the other index once, then reads and writes one batch at a time.
If one batch cannot be read or written, the move stops there with `embed_state=blocked`.
`wp skyphusion-ai embed search` followed by the words prints matches.
Search does not write the index.

`wp skyphusion-ai embed purge` deletes the index and turns embeddings off.
`wp skyphusion-ai embed delete-index` does the same only with `--yes`.
The Delete index button on the settings screen does it too, after you select the box.
An index that is already gone counts as deleted. The settings screen then says that the index is deleted.
To use embeddings again, see [Give this site a new index](#give-this-site-a-new-index). `embed run` alone prints `embed_state=off`.
After an update from 0.9.1, the first request on which an account can be read notes it. Until the first run, another account counts as not checked.
Both commands refuse an index when the plugin cannot confirm that it belongs to this site.
If no other site uses that index, delete it in the Cloudflare dashboard.

`wp skyphusion-ai embed move --index=other-name` copies stored vectors into that Vectorize index.
The copy reads vectors by id and upserts them.
One read has at most 20 ids. A post with more passages is read in groups.
It does not call the embeddings model.
It spends no neurons.
`embed_moved=` counts index entries, not posts. A post with 25 passages counts as 25.
A post can stop being allowed in the other index during the copy, for example when an assistant Worker reads that index. The move then removes it from the other index only. A post that may not be stored at all is removed from both.
Do not start a move in the first minute after a run or a save. Cloudflare can take that long before a read shows a new entry. Wait two minutes.
`embed_not_found=` counts the posts for which the index did not return all entries. The move copies the entries that it found and goes on.
Run the same command again to copy the rest. If you use the other index first, the next run there stores these posts.
`embed_reason=read_failed` means that Cloudflare did not answer a read. That batch writes nothing.
`embed_reason=write_failed` means that Cloudflare did not accept a write. Run the command again after either one.
A move does not wait for a new index, as a run does. Right after the move makes the other index, Cloudflare can refuse the write for some seconds. Run the command again after a minute. See [A new index can refuse a write](#a-new-index-can-refuse-a-write).
Create uses the preset of the saved model. A model with no preset stops the move before it writes.
If the other index is there already, it must belong to this site. The move checks this for each batch.
The upsert format is documented at https://developers.cloudflare.com/api/resources/vectorize/subresources/indexes/methods/upsert/.

`wp skyphusion-ai related refresh` stores related lists for the current selection.
`wp skyphusion-ai related refresh 123` stores the list for that post.
`wp skyphusion-ai related show 123` prints each saved row with its score and the reason.
With no saved list, it reads the index.
If that read does not work, it prints `related_state=unread` and exits with an error.
`related_state=empty` means that the post has no related rows.
A page view still reads the index when no list is saved.
Neither command calls the embeddings model.
The settings screen places that list after the content, before the content, or after one paragraph.
Each row can say why it matches.
The why line uses terms stored on the vectors, or the stored score.
It does not call a model.

No command of this plugin does backfill, translation, or usage.

## Run a step with no WP-CLI

The settings button runs one step.
After that, WP-Cron runs one step about every minute until the run is done.
A site with no WP-CLI and no WP-Cron can call the same step over REST.
Send `POST /wp-json/skyphusion-ai/v1/embed/step` as an admin, with an optional `batch` parameter.
The reply gives `state`, `processed`, `embedded`, `after`, and `remaining`.
Call it again while `state` is `step`.
When `state` is `wait`, a new index is not ready yet. Wait 20 seconds or more, then call it again. WP-Cron tries again in about a minute too.
The run is done when `state` is `done`.
The button and the REST step also turn embeddings on when the index is ready. After that, `embed run` works.

## A copy of a site, or a changed address

A copy, such as a staging copy, has the records of the original. With them it could remove and replace the index entries of the original.
So the plugin saves the confirmed address of the site: the host, the port and the path of the Site Address. A change from http to https is not a change of the address.
When the address of now is not the confirmed one, the site is on hold.

A site that has no index, no Worker and no record of them has nothing to protect. It confirms the new address by itself, and shows no question. This happens only on an admin screen or in Site Health, for a person who can manage the plugin, and on WP-CLI. A visitor request does not do it. The plugin reads each record from the database. One record, or one read that fails, keeps the hold. The site also does not confirm by itself in a request on the address in use when that address is not the saved Site Address (the host, the port or the path). This is so where `WP_HOME` or the `option_home` filter follows the request. A fixed `WP_HOME` that was there from the start and did not change causes no hold. In a request with a host, a saved Site Address that cannot be read keeps the hold. The host of the request is read from `Host` and `X-Forwarded-Host`. An address that follows a different header or server value is not seen, and the site confirms it and asks nothing. WP-CLI with no `--url` has no request host, so it does not make these checks, and a site with no record confirms by itself. After Reset, the install id stays, so the question stays too. With the bridge of a host, the site does not confirm by itself.

During the hold:

- The site changes no index and no Worker at Cloudflare. This applies to each button, command, save, delete and WP-Cron event, and to Reset and uninstall.
- A hidden or deleted post waits as a removal. It stays in the answers of the old index until you answer.
- Search, related posts and the assistant can still read, and they can still use neurons. The account of the saved token pays for them, and its gateway log shows them.
- An administrator sees a notice on each admin screen, and Site Health shows a critical problem.
- `wp skyphusion-ai embed status` prints `embed_hold=address`, `embed_site_confirmed=` and `embed_site_now=`. A command that would change something prints the same lines and stops with an error.

Give one of two answers, on the screen Settings, then Skyphusion AI, or with WP-CLI. Use the two addresses that `status` printed. There is no default answer, and `--yes` is not an answer.

**This site is a copy:**

`wp skyphusion-ai embed site copy --confirmed="shop.example" --now="staging.example"`

- The copy forgets its index records, its waiting removals and its Worker record, and gets a new index name. It sends no request to Cloudflare.
- It keeps the account ID, the token, the settings and the prompts. Use another account when the original must not pay for the copy.
- To make the index of the copy, press Run the embedding sync on the settings screen. When embeddings were on, `wp skyphusion-ai embed run` does it too. The copy works on localhost and on another account.
- The copy does not take the index name of the original on that account again.
- If a PHP error ends this answer, give the same answer again. If the server kills the request, wait up to 15 minutes first.
- On a large site, one press of the button can clear only a part. The site stays on hold. Give the same answer again. WP-CLI goes on by itself.

**The address of this site changed:**

`wp skyphusion-ai embed site moved --confirmed="shop.example" --now="www.shop.example"`

- Use this only when the old address is no longer a separate live site. If the old site is still live, this answer lets this site remove and replace its entries.
- The records stay, and the waiting removals are sent. A few minutes later, the site checks the hidden posts once. Then rebuild the index, and deploy the Worker again.
- A live Worker still names the old address, so `wp skyphusion-ai worker deploy` alone refuses. On the settings screen, deploy, then select the replace button under the message. With WP-CLI, run `wp skyphusion-ai worker deploy --replace='shop.example'`. The value is the old address exactly as the refusal shows it, with no `http://` or `https://`, such as `shop.example` or `example.com/blog`.
- If the answer was wrong, open the settings screen, or run the command for a copy. What the site sent before that is not undone.

If the real site is on hold and a hidden post must leave the answers now, turn off the assistant and AI search, or remove the Worker in the Cloudflare dashboard.
When you uninstall the plugin during a hold, it changes nothing at Cloudflare. The Worker and the index entries stay.
Uninstall also deletes the list of waiting removals. A post that you hid or deleted during the hold then stays in the old index, and no later try removes it. So give the answer first.
If you install the plugin again, the records on the posts can start the hold again.

Limits of the hold. It does not protect every copy:

- A copy with the same Site Address as the original is not on hold. Before the first visit to such a copy, clear the account ID and the token on it.
- A copy that has version 0.9.6 or earlier has no hold. Update the plugin on the copy before the first visit, or clear the account ID and the token on it. `define( 'WP_HTTP_BLOCK_EXTERNAL', true );` in `wp-config.php` stops the requests while you do this. It does not stop a host that sends the Cloudflare calls itself.
- The first request after the update finds the confirmed address in three saved records: the option `skyphusion_ai_embed_site`, the Worker record, and the post records. Version 0.9.2 and later save the address in the option when they make an index or finish a rebuild, and in the Worker record. Version 0.9.5 and later save it in post records. The plugin reads the 50 first and the 50 last post records, by post ID, not all of them. When no record that it reads shows the old address, a copy that was made before the update is not on hold. An old copy can be so: its index was made by 0.9.1 or earlier, or was there already, and was not rebuilt since, its post records are from 0.9.4 or earlier, and it has no Worker record from 0.9.2 or later. Then the plugin does not ask, and `wp skyphusion-ai embed site copy` is refused. On such a copy, clear the account ID in the settings of the plugin, and the token in Settings, then Connectors. Also remove `CLOUDFLARE_ACCOUNT_ID`, `CLOUDFLARE_API_KEY` and `SKYPHUSION_AI_API_KEY` from `wp-config.php` and from the environment.
- Where `WP_HOME` or the `option_home` filter follows the host of the request, a request to the copy with the host of the original ends the hold for that request. Site Health tells you when it sees this. Set a fixed `WP_HOME` on the copy.
- When the host sends the Cloudflare calls for the site, the plugin cannot separate a copy from its original. The answer for a copy is not there. Ask the host to give the copy its own index.
- A site that changed its address before the update starts in a hold when a record that the plugin reads shows the old address. One answer ends it. With no such record, there is no hold.
- When the plugin cannot read the confirmed address or the Site Address, the site is on hold too. No answer is taken until it can read them.

If a copy with an earlier version already changed the index, run `wp skyphusion-ai embed rebuild` on the original. It uses neurons. `embed run` is not enough, because it skips a post whose text did not change.

## Whose index it is

Two sites on one Cloudflare account can save the same index name.
So the plugin checks an index before it stores text there, uses an index that is there already, or deletes an index.
It never makes this check before it removes an entry from a place that it recorded.
A record from 0.9.1 or earlier can have no known place. For such a post, the plugin reads each recorded passage and does not delete one that names another site.
One try has a time limit. A post with many passages can need more than one try. The plugin saves how far it read, and the next try goes on from there. Until the read ends, the removal waits and a new store of the post does not run. A failed read does not count as read.

A new index gets a description that names this install. That index belongs to this site.
An index with the description of another install does not.
Version 0.9.2 and earlier wrote no description. For such an index, the plugin compares the creation time with the one that it saved.
With no saved time, it reads at most 40 entries. An entry with the key of another site decides first.
An empty index belongs to this site only when this site saved it before as its own on this account.
The dimensions and the metric must fit the model too.

When the index does not belong to this site, nothing is stored there.
The settings screen then asks for another index name.
Remove the assistant Worker before you save another name.
While the plugin uses the saved index, it does not change the name. It then says so. Delete the index first.
The entries of this site in the earlier index are removed when their post is hidden or deleted.
When Cloudflare gives no clear answer, the store waits for the next retry.

### Give this site a new index

1. Remove the assistant Worker, if there is one.
2. Press Delete index on the settings screen, or run `wp skyphusion-ai embed delete-index --yes`. This also deletes the entries of any other site that uses the index.
3. On the settings screen, save an index name that was never used on this Cloudflare account. No command of this plugin does this.
4. Press Run the embedding sync, or call the [REST step](#run-a-step-with-no-wp-cli). This makes the index and turns embeddings on. After a step that made the index you can go on with `wp skyphusion-ai embed run`.
5. Deploy the assistant Worker again, if you use it.

The run stores all posts again. For about five minutes after it, search and the assistant can miss pages.
A [new index can refuse a write](#a-new-index-can-refuse-a-write). Each try that Cloudflare refuses can use the model for that post again, and it counts to the daily limit.
When two sites share one index, do these steps on both sites, with a different name on each.

Version 0.9.3 and earlier have no Delete index button.
With no WP-CLI, a site on such a version needs Reset to change the name. First write down the plugin settings.
Remove the assistant Worker, then use Reset. Reset keeps the index in Cloudflare.
Reset clears the settings of this plugin and the saved prompts.
It clears the usage counts, the search log and its insights, the assistant chats, and the activity list.
It clears the backfill progress, the position of a run, the Worker records, the caches, and its other upkeep records.
It also removes the approval of the Cloudflare connector for this plugin, and it turns the scheduled backfill off.
Reset also turns off the daily task for waiting removals, until an index is made again.
Reset keeps the text that the plugin wrote on posts and the records on each post.
It keeps the API token that is saved on the Connectors screen, and a credential in `wp-config.php`.
Reset also keeps the plugin's own record of that index: the account ID, the index name, the creation time, and the marks of this install and this site. It keeps the list of waiting removals, the time of the last removal and the confirmed address too. So Reset does not end a [hold](#a-copy-of-a-site-or-a-changed-address).
With these records the plugin can still know its index and end the removals after you save the account again. Uninstall deletes them.
Save the account ID, the other settings and the new index name, then go on from step 4.
When no site uses the earlier index, delete it in the Cloudflare dashboard.

Limits (see also the advisory GHSA-cfqx-qj3w-732w):

- A copy of a site with the same Site Address, on the same account, passes as the original. Clear the account ID and the token on the copy. A copy with another address is [on hold](#a-copy-of-a-site-or-a-changed-address).
- The plugin reads the entries of an index with no description only at the first check after the update. An index that it accepted then is not refused later.
- Two sites can already share an index with no description. When the entries that the plugin reads at that first check show the other site, both sites are refused. Each needs its own index name.
- Two sites that shared an empty index with version 0.9.2 are not told apart. Each accepts the index at its first check when no entry shows the other site, and keeps it after that.
- The read of 40 entries can miss another site. An entry that version 0.9.1 or earlier stored does not name its site.
- One request keeps a good answer for up to 30 seconds. A change of the index in that time is not seen.
- Another site can delete an index with no description and make it again. If the other site has 0.9.2, that index can be accepted by mistake for about a minute after it is made again. If the other site has 0.9.1 or earlier, this is possible at any time before the first check. An index that was accepted stays accepted.
- A site that is not updated can still write into an index that it shares.
- A removal from a recorded place does not check the owner. It can remove the entry of another site that has the same post id in a shared index. The other site then rebuilds its index.
- Uninstall leaves the entries in the index and deletes the list of waiting removals. If you install the plugin again, it does not know its earlier index. Save another index name, or delete the earlier index in the Cloudflare dashboard.
- On a network, uninstall deletes the settings, the events, the indexing records, the cached answers and the saved API token of each site. It reads at most 1000 sites and stops after about 20 seconds. Sites that it did not reach can keep this data, and WP-CLI then shows a warning. A site where another copy of the plugin is active keeps all its data. If a must-use plugin loads another copy, see the limits in docs/worker.md. Uninstall sends no request for the other sites, and this is the same for a site on hold.
- Uninstall does not delete post meta on any site. This includes the record of the indexes where a post is stored.
- Uninstall deletes the confirmed Site Address, also on a site on hold. If you install the plugin again on a copied site whose posts have no such record, that site starts with no hold. Save another index name there before you start a run.
- After a change of the Site Address, an index with no description and no saved time can be refused. Removals continue.
- The plugin does not see a change of account or index that was made while version 0.9.1 was active.
- After you save another index name, entries that 0.9.1 or earlier stored can stay in the earlier index with no record.
- Version 0.9.1 could drop a waiting removal. The plugin cannot make that removal again.
- When two requests save the record of one post at almost the same moment, one change can still be lost.
