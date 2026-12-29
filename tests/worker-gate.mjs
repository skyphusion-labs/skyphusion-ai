// Runs the Worker's fetch() gate against stand-in bindings. Issue #286, threat
// model MUSTs N1 to N9 and SM-13, SM-22. The fakes prove the decision path
// only. They do not prove what Cloudflare does with the bindings.
//
// Run: node tests/worker-gate.mjs   (the PHP suite runs it)
// Prints "ok <label>" or "FAIL <label>"; exits 1 on any FAIL.
import { readFileSync } from 'node:fs';
import worker from '../worker/index.js';

let failures = 0;
function check(label, actual, expected) {
	if (JSON.stringify(actual) === JSON.stringify(expected)) {
		console.log('ok worker gate: ' + label);
		return;
	}
	console.log('FAIL worker gate: ' + label + '\n  actual: ' + JSON.stringify(actual) + '\n  expected: ' + JSON.stringify(expected));
	failures++;
}

const SITE = 'https://shop.example';
const SITE_KEY = 'shop.example';
const SECRET = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const MODEL = '@cf/meta/llama-3.3-70b-instruct-fp8-fast';

// A model stream that gives two pieces and then fails. One line is not text.
function broken2() {
	const lines = ['data: {"response":"One."}\n\n', 'data: not-json\n\n', 'data: {"response":"Two."}\n\n'];
	return new ReadableStream({
		pull(controller) {
			if (lines.length === 0) {
				controller.error(new Error('ZZMARK the model stream failed'));
				return;
			}
			controller.enqueue(new TextEncoder().encode(lines.shift()));
		},
	});
}

function fakeEnv(overrides = {}, options = {}) {
	const log = [];
	const limiter = (name, success) => ({
		limit: async ({ key }) => {
			log.push({ kind: 'limit', name: name, key: key });
			return { success: success };
		},
	});
	const env = {
		ALLOWED_ORIGIN: SITE,
		MODEL: MODEL,
		SITE_URL: SITE,
		SITE_KEY: SITE_KEY,
		BACKFILL_SECRET: SECRET,
		GATEWAY_ID: 'store',
		RL_CLIENT: limiter('client', options.client !== false),
		RL_GLOBAL: limiter('global', options.global !== false),
		AI: {
			run: async (model, input, extra) => {
				log.push({ kind: 'ai', model: model, input: input, extra: extra });
				if (input.text) {
					return { data: [[1, 2]] };
				}
				if (input.stream) {
					if (options.answerStream) {
						return options.answerStream;
					}
					if (options.answerThrows) {
						throw new Error('ZZMARK model is gone');
					}
					if (options.answerBreaks) {
						return broken2();
					}
					return new Response('data: {"response":"Yes."}\n\ndata: [DONE]\n\n').body;
				}
				if (options.summaryThrows) {
					throw new Error('summary failed');
				}
				return { response: options.summary || 'Short summary.' };
			},
		},
		VECTORIZE: {
			query: async () => {
				log.push({ kind: 'vectorize' });
				return { matches: [{ metadata: { post_id: 1, title: 'Linen shirt', url: SITE + '/linen' } }] };
			},
		},
		...overrides,
	};
	return { env, log };
}

// The test sends Content-Length itself. A browser and WordPress send it for a
// string body.
function request(body, options = {}) {
	// A chat from the site's own page names the site.
	const own = body && typeof body === 'object' && !Array.isArray(body) ? { site: SITE_KEY, ...body } : body;
	const text = typeof own === 'string' ? own : JSON.stringify(own);
	const headers = {
		Origin: SITE,
		'CF-Connecting-IP': '203.0.113.7',
		'Content-Length': String(new TextEncoder().encode(text).length),
		...options.headers,
	};
	for (const name of Object.keys(headers)) {
		if (headers[name] === null) {
			delete headers[name];
		}
	}
	const method = options.method || 'POST';
	return new Request('https://skyphusion-ai.example.workers.dev/', {
		method: method,
		headers: headers,
		body: method === 'POST' ? text : undefined,
	});
}

async function send(body, options = {}, env = {}, fake = {}) {
	const made = fakeEnv(env, fake);
	const response = await worker.fetch(request(body, options), made.env);
	const text = await response.text().catch((error) => 'THE REPLY STREAM FAILED: ' + error.message);
	const ai = made.log.filter((row) => row.kind === 'ai');
	return {
		status: response.status,
		headers: response.headers,
		text: text,
		log: made.log,
		ai: ai,
		spent: ai.length + made.log.filter((row) => row.kind === 'vectorize').length,
		keys: made.log.filter((row) => row.kind === 'limit').map((row) => row.key),
	};
}

async function refused(label, result, status, text) {
	check(label, [result.status, result.text, result.spent], [status, text, 0]);
}

const ask = { question: 'Is the shirt linen?' };
const good = await send(ask);
check('an honest question is answered', [good.status, good.text.indexOf('Yes.') !== -1, good.ai.length], [200, true, 2]);

// SM-13 and N2: each rule, at its limit and one past it.
const row = (q, a) => ({ question: q, answer: a });
const rows = (count) => Array.from({ length: count }, () => row('q', 'a'));
const EMPTY = 'The question is empty or too long.';
const TURNS = 'The earlier turns are not valid.';
const KEEP = 'The turn window is not valid.';

check('a 500 character question is accepted', (await send({ question: 'q'.repeat(500) })).status, 200);
check('the question limit counts after trim', (await send({ question: ' ' + 'q'.repeat(500) + ' ' })).status, 200);
await refused('a 501 character question is refused', await send({ question: 'q'.repeat(501) }), 400, EMPTY);
await refused('a blank question is refused', await send({ question: '   ' }), 400, EMPTY);
await refused('a question that is not a string is refused', await send({ question: ['q'] }), 400, EMPTY);
check('20 turns are accepted', (await send({ ...ask, turns: rows(20) })).status, 200);
await refused('21 turns are refused', await send({ ...ask, turns: rows(21) }), 400, TURNS);
await refused('turns that are not a list are refused', await send({ ...ask, turns: 'q' }), 400, TURNS);
await refused('a row that is not an object is refused', await send({ ...ask, turns: ['q'] }), 400, TURNS);
check('a 500 character turn question is accepted', (await send({ ...ask, turns: [row('q'.repeat(500), 'a')] })).status, 200);
await refused('a 501 character turn question is refused', await send({ ...ask, turns: [row('q'.repeat(501), 'a')] }), 400, TURNS);
check('a 1500 character turn answer is accepted', (await send({ ...ask, turns: [row('q', 'a'.repeat(1500))] })).status, 200);
await refused('a 1501 character turn answer is refused', await send({ ...ask, turns: [row('q', 'a'.repeat(1501))] }), 400, TURNS);
await refused('a turn answer that is not a string is refused', await send({ ...ask, turns: [{ question: 'q', answer: 1 }] }), 400, TURNS);
check('keep 0 is accepted', (await send({ ...ask, keep: 0 })).status, 200);
check('keep 10 is accepted', (await send({ ...ask, keep: 10 })).status, 200);
await refused('keep 11 is refused', await send({ ...ask, keep: 11 }), 400, KEEP);
await refused('keep -1 is refused', await send({ ...ask, keep: -1 }), 400, KEEP);
await refused('keep as a string is refused', await send({ ...ask, keep: '10' }), 400, KEEP);
await refused('an unknown action is refused', await send({ ...ask, action: 'run' }), 400, 'The action is not known.');
check('an unknown extra field is ignored', (await send({ ...ask, extra: 1 })).status, 200);
// Two sites on one origin have the same Origin header. The site value decides.
const OTHER = 'This chat does not belong to this site.';
await refused('a chat with no site value is refused', await send({ ...ask, site: undefined }), 403, OTHER);
await refused('a chat of a site in another path is refused', await send({ ...ask, site: SITE_KEY + '/a' }), 403, OTHER);
await refused('a chat of the root site is refused by a subdirectory Worker', await send(ask, {}, { SITE_KEY: SITE_KEY + '/staging' }), 403, OTHER);
await refused('a site value that is not a string is refused', await send({ ...ask, site: [SITE_KEY] }), 403, OTHER);
await refused('a Worker with no site key answers no chat', await send({ ...ask, site: '' }, {}, { SITE_KEY: '' }), 403, OTHER);
const siteCall = await send({ ...ask, action: 'retrieve', site: undefined }, { headers: { Origin: null, 'x-skyphusion-worker': SECRET } });
check('the site call needs no site value', siteCall.status, 200);
const stranger = await send({ ...ask, action: 'retrieve' }, { headers: { Origin: null, 'x-skyphusion-worker': 'b'.repeat(32) } });
check('the site call needs the secret', [stranger.status, stranger.spent], [403, 0]);
const marked = await send({ question: 'ZZMARK'.repeat(200) });
check('a refusal holds no byte of the request', marked.text.indexOf('ZZMARK'), -1);
await refused('a GET is refused', await send(ask, { method: 'GET' }), 405, 'Send a POST request.');

// N3: body size.
function sized(bytes) {
	const empty = JSON.stringify({ question: 'q', site: SITE_KEY, pad: '' }).length;
	return JSON.stringify({ question: 'q', site: SITE_KEY, pad: 'x'.repeat(bytes - empty) });
}
const LARGE = 'The request is too large.';
const LENGTH = 'The request has no valid length.';
const OBJECT = 'The request body is not a JSON object.';
check('the fixture is exact', new TextEncoder().encode(sized(131072)).length, 131072);
check('a 131072 byte body is accepted', (await send(sized(131072))).status, 200);
await refused('a 131073 byte body is refused', await send(sized(131073)), 413, LARGE);
await refused('a large body with a small declared length is refused', await send(sized(131073), { headers: { 'Content-Length': '10' } }), 413, LARGE);
await refused('a large declared length is refused', await send(ask, { headers: { 'Content-Length': '131073' } }), 413, LARGE);
await refused('a missing length is refused', await send(ask, { headers: { 'Content-Length': null } }), 411, LENGTH);
for (const bad of ['1.5', '-1', 'ten', '']) {
	await refused('the length "' + bad + '" is refused', await send(ask, { headers: { 'Content-Length': bad } }), 411, LENGTH);
}
for (const bad of ['[]', '"q"', 'null', '7', 'not json', '']) {
	await refused('the body "' + bad + '" is refused', await send(bad), 400, OBJECT);
}

// N1: the caller does not choose the model.
const chosen = await send({ ...ask, model: '@cf/openai/gpt-oss-120b' });
check('a model in the request is ignored', chosen.ai.map((call) => call.model), ['@cf/baai/bge-large-en-v1.5', MODEL]);
check('the request model does not reach the gateway tag', JSON.stringify(chosen.ai.map((call) => call.extra)).indexOf('gpt-oss'), -1);
await refused('an empty MODEL is refused', await send(ask, {}, { MODEL: '' }), 503, 'The assistant has no model.');

// N4 and SM-22: output ceilings and the largest request.
const long = await send({ ...ask, turns: rows(20), keep: 10 }, {}, {}, { summary: 's'.repeat(400) + 'PAST' });
check('the largest request makes one embedding call and two text calls', long.ai.map((call) => (call.input.text ? 'embed' : 'text')), ['embed', 'text', 'text']);
check('the summary and the answer have output ceilings', long.ai.filter((call) => call.input.messages).map((call) => call.input.max_tokens), [120, 600]);
const prompt = long.ai[2].input.messages[0].content;
check('the summary is cut to 400 characters', [prompt.indexOf('s'.repeat(400)) !== -1, prompt.indexOf('PAST')], [true, -1]);
const failed = await send({ ...ask, turns: rows(20), keep: 10 }, {}, {}, { summaryThrows: true });
check('a failed summary call still answers', [failed.status, failed.text.indexOf('Yes.') !== -1, failed.ai[2].input.messages[0].content.indexOf('Earlier talk:')], [200, true, -1]);

// N5: rate limits.
const RATE = 'Too many questions. Wait one minute.';
const overClient = await send(ask, {}, {}, { client: false });
await refused('a client over its limit gets 429', overClient, 429, RATE);
check('a client over its limit does not use the global limit', overClient.keys, ['skyphusion-ai:client:203.0.113.7']);
await refused('the global limit gives 429', await send(ask, {}, {}, { global: false }), 429, RATE);
check('both limits are checked before any model call', good.log.slice(0, 3).map((entry) => entry.kind), ['limit', 'limit', 'ai']);
check('the two keys are a client key and a constant', good.keys, ['skyphusion-ai:client:203.0.113.7', 'skyphusion-ai:global']);

async function keyFor(address) {
	const result = await send(ask, { headers: { 'CF-Connecting-IP': address } });
	return result.keys[0];
}
const block = await keyFor('2001:db8:1:2::1');
check('an IPv6 key is the first 64 bits', block, 'skyphusion-ai:client:2001:db8:1:2/64');
check('one /64 gives one key', [await keyFor('2001:db8:1:2:ffff:ffff:ffff:ffff'), await keyFor('2001:0DB8:0001:0002:0:0:0:9')], [block, block]);
check('another /64 gives another key', await keyFor('2001:db8:1:3::1'), 'skyphusion-ai:client:2001:db8:1:3/64');
check('an IPv4-mapped address keys on the IPv4 address', await keyFor('::ffff:198.51.100.4'), 'skyphusion-ai:client:198.51.100.4');
const NOCLIENT = 'The request has no client address.';
await refused('an absent address header is refused', await send(ask, { headers: { 'CF-Connecting-IP': null, 'X-Forwarded-For': '203.0.113.9' } }), 403, NOCLIENT);
await refused('a broken IPv6 address is refused', await send(ask, { headers: { 'CF-Connecting-IP': '1::2::3' } }), 403, NOCLIENT);

// Issue #303. Only an IP address is a rate limit key.
const notAddresses = [
	'abc', '203.0.113.7, 10.0.0.1', '1.2.3.4::', '999.1.1.1', '256.0.0.1', '01.2.3.4', '1.2.3', '1.2.3.4.5', '203.0.113.7:443',
	'[::1]', '[2001:db8::1]:443', 'fe80::1%eth0', '2001:db8::1, ::2', '2001 :db8::1', '2001:db8', 'g::1', ':::', ':1:2:3:4:5:6:7',
	'1:2:3:4:5:6:7:8:9', '1:2:3:4:5:6:7::8', '1.2.3.4::1', '::1.2.3.4:1', '1:2:3:4:5:1.2.3.4', '2001:db8::999.1.1.1', '::ffff:01.2.3.4',
	'0000:0000:0000:0000:0000:ffff:255.255.255.2550',
];
for (const bad of notAddresses) {
	const result = await send(ask, { headers: { 'CF-Connecting-IP': bad } });
	check('the address "' + bad + '" is refused with no limiter or model call', [result.status, result.keys.length, result.spent], [403, 0, 0]);
}
for (const mapped of ['::ffff:198.51.100.4', '::FFFF:198.51.100.4', '::ffff:c633:6404', '0:0:0:0:0:ffff:198.51.100.4', '0000:0000:0000:0000:0000:FFFF:C633:6404']) {
	check('the mapped address ' + mapped + ' keys on the IPv4 address', await keyFor(mapped), 'skyphusion-ai:client:198.51.100.4');
}
check('a dotted end that is not mapped keys on the block', await keyFor('::198.51.100.4'), 'skyphusion-ai:client:0:0:0:0/64');
check('the longest address is a key', await keyFor('ffff:ffff:ffff:ffff:ffff:ffff:255.255.255.255'), 'skyphusion-ai:client:ffff:ffff:ffff:ffff/64');
check('the highest IPv4 address is a key', await keyFor('255.255.255.255'), 'skyphusion-ai:client:255.255.255.255');

// N6: no limiter, no answer.
const NOLIMITER = 'The assistant is not available.';
await refused('no limiter bindings is 503', await send(ask, {}, { RL_CLIENT: undefined, RL_GLOBAL: undefined }), 503, NOLIMITER);
await refused('no client limiter is 503', await send(ask, {}, { RL_CLIENT: undefined }), 503, NOLIMITER);
await refused('no global limiter is 503', await send(ask, {}, { RL_GLOBAL: undefined }), 503, NOLIMITER);
const throwing = { limit: async () => { throw new Error('limiter down'); } };
await refused('a limiter that throws is 503', await send(ask, {}, { RL_GLOBAL: throwing }), 503, NOLIMITER);

// N7: retrieve needs the site secret, and no Origin.
const SITEONLY = 'This call is for the site only.';
const retrieve = { action: 'retrieve', question: 'linen' };
await refused('retrieve with no secret is refused', await send(retrieve), 403, SITEONLY);
await refused('retrieve with a wrong secret is refused', await send(retrieve, { headers: { 'x-skyphusion-worker': 'b'.repeat(32) } }), 403, SITEONLY);
await refused('retrieve with an empty saved secret is refused', await send(retrieve, { headers: { 'x-skyphusion-worker': SECRET } }, { BACKFILL_SECRET: '' }), 403, SITEONLY);
const listed = await send(retrieve, { headers: { Origin: null, 'x-skyphusion-worker': SECRET } }, { RL_CLIENT: undefined, RL_GLOBAL: undefined });
check('retrieve with the secret and no Origin gives the pages', [listed.status, JSON.parse(listed.text).pages], [200, [{ title: 'Linen shirt', url: SITE + '/linen' }]]);
check('retrieve makes no text call', listed.ai.length, 1);

// N8: the Origin compare.
const ORIGIN = 'This site is not allowed.';
await refused('an empty ALLOWED_ORIGIN refuses the chat', await send(ask, {}, { ALLOWED_ORIGIN: '' }), 403, ORIGIN);
await refused('an empty ALLOWED_ORIGIN refuses a request with no Origin', await send(ask, { headers: { Origin: null } }, { ALLOWED_ORIGIN: '' }), 403, ORIGIN);
await refused('another Origin is refused', await send(ask, { headers: { Origin: 'https://other.example' } }), 403, ORIGIN);
// Issue #304. One saved value, byte for byte.
for (const near of [SITE + '.evil.test', SITE.replace('://shop', '://SHOP'), 'null', SITE + ':8443', SITE + '/']) {
	await refused('the Origin ' + near + ' is refused', await send(ask, { headers: { Origin: near } }), 403, ORIGIN);
}

// N9: nothing is logged, and the address goes to the limiter only.
const source = readFileSync(new URL('../worker/index.js', import.meta.url), 'utf8');
check('the script writes no log line', source.indexOf('console.'), -1);
check('the gateway user tag is empty', good.ai.map((call) => call.extra.gateway.metadata.user), ['', '']);
check('the address reaches no AI call', JSON.stringify(good.ai).indexOf('203.0.113.7'), -1);

// The readers use only entries of this site. The key in the entry decides; an
// entry with no key is judged by its address.
const rowsOf = (list) => ({
	VECTORIZE: { query: async () => ({ matches: list.map((metadata) => ({ metadata: metadata })) }) },
});
const retrieved = async (list, env = {}) => {
	const made = await send({ question: 'q', action: 'retrieve' }, { headers: { Origin: null, 'x-skyphusion-worker': SECRET } }, { ...rowsOf(list), ...env });
	return JSON.parse(made.text).pages.map((page) => page.title);
};
const entry = (title, more = {}) => ({ post_id: title, title: title, url: SITE + '/' + title, ...more });
const KEY = 'shop.example';
const keyed = { SITE_KEY: KEY };

check('an entry of another site is dropped in retrieve', await retrieved([entry('theirs', { site: 'other.example' }), entry('ours', { site: KEY })], keyed), ['ours']);
const chatted = await send(ask, {}, { ...rowsOf([entry('theirs', { site: 'other.example' }), entry('ours', { site: KEY })]), ...keyed });
const prompts = JSON.stringify(chatted.ai.map((call) => call.input.messages || ''));
check('an entry of another site is not in the chat', [chatted.text.indexOf('theirs'), prompts.indexOf('theirs'), prompts.indexOf('ours') !== -1], [-1, -1, true]);
check('an entry of another site does not hide the own entry with its id', await retrieved([entry('theirs', { post_id: 7, site: 'other.example' }), entry('ours', { post_id: 7, site: KEY })], keyed), ['ours']);
const five = (name, site) => [1, 2, 3, 4, 5].map((n) => entry(name + n, { site: site }));
check('entries of another site take no place in the five', await retrieved([...five('theirs', 'other.example'), ...five('ours', KEY)], keyed), ['ours1', 'ours2', 'ours3', 'ours4', 'ours5']);
check('the key decides over an address that looks like this site', await retrieved([entry('theirs', { site: 'shop.example/shop' })], keyed), []);
check('an entry with the own key and no address is kept', await retrieved([{ post_id: 1, title: 'ours', site: KEY }], keyed), ['ours']);
check('an empty SITE_KEY drops an entry with a key', await retrieved([entry('a', { site: KEY }), entry('b')], { SITE_KEY: '' }), ['b']);
check('an empty SITE_URL drops an entry with no key', await retrieved([entry('a', { site: KEY }), entry('b')], { SITE_URL: '', SITE_KEY: KEY }), ['a']);

const kept = async (base, url) => (await retrieved([{ post_id: 1, title: 't', url: url }], { SITE_URL: base })).length === 1;
for (const url of ['https://ex.com/x/', 'http://ex.com/x/', 'https://EX.com/x', 'https://ex.com/?p=4', 'https://ex.com/index.php/x/']) {
	check('an entry with no key is kept at the root: ' + url, await kept('https://ex.com', url), true);
}
for (const url of ['https://ex.com:8443/x', 'https://ex.com.evil.test/x', 'https://u@ex.com/x', 'ftp://ex.com/x', '', 'not a url']) {
	check('an entry with no key is dropped at the root: ' + url, await kept('https://ex.com', url), false);
}
for (const url of ['https://ex.com/a', 'https://ex.com/a/', 'https://ex.com/a/?p=4']) {
	check('an entry with no key is kept under a path: ' + url, await kept('https://ex.com/a', url), true);
}
for (const url of ['https://ex.com/ab', 'https://ex.com/']) {
	check('an entry with no key is dropped outside the path: ' + url, await kept('https://ex.com/a', url), false);
}
check('a host in another form is the same host', await kept('https://b\u00fccher.example', 'https://xn--bcher-kva.example/x'), true);

// Issue #354. With no page left, the answer is fixed and no text model runs.
const NOPAGE = 'data: {"text":"No page on this site matches that question."}\n\n';
for (const [name, list] of [['no match', []], ['only another site', [{ post_id: 1, title: 'theirs', url: SITE + '/x', site: 'other.example' }]]]) {
	const none = await send({ question: 'ZZMARK', turns: rows(20), keep: 10 }, {}, rowsOf(list));
	check('with ' + name + ' the answer is fixed', [none.status, none.text], [200, NOPAGE]);
	check('with ' + name + ' only the embedding model runs', none.ai.map((call) => (call.input.text ? 'embed' : 'text')), ['embed']);
}
check('with no match the site call still gets an empty list', await retrieved([]), []);

// Issue #376, threat model N12. A failed lookup is not "no pages", and its
// error text stays in the Worker.
const LOOKUP = 'The assistant cannot search this site now. Try again later.';
const gone = () => { throw new Error('VECTOR_QUERY_ERROR (code = 3005): ZZMARK index does not exist'); };
const okRun = fakeEnv().env.AI.run;
const broken = {
	'a missing index': { VECTORIZE: { query: async () => gone() } },
	'a failed embedding call': { AI: { run: async (model, input, extra) => (input.text ? gone() : okRun(model, input, extra)) } },
	'an embedding reply with no vector': { AI: { run: async () => ({}) } },
	'a query reply with no list': { VECTORIZE: { query: async () => ({}) } },
	'no index binding': { VECTORIZE: undefined },
};
for (const [name, env] of Object.entries(broken)) {
	for (const [kind, result] of [
		['chat', await send(ask, {}, env)],
		['site call', await send(retrieve, { headers: { Origin: null, 'x-skyphusion-worker': SECRET } }, env)],
	]) {
		check(kind + ' with ' + name + ' gives the fixed refusal', [result.status, result.text], [503, LOOKUP]);
		check(kind + ' with ' + name + ' makes no text call', result.ai.filter((call) => call.input.messages).length, 0);
	}
}
const overWithNoIndex = await send(ask, {}, broken['a missing index'], { client: false });
await refused('a missing index does not pass the rate limit', overWithNoIndex, 429, RATE);

// Issue #390, threat model N24. A failed text model call is one fixed refusal.
const ANSWER = 'The assistant cannot answer now. Try again later.';
const textCalls = (result) => result.ai.filter((call) => call.input.messages).length;
const noAnswer = await send(ask, {}, {}, { answerThrows: true }).catch(() => null);
check('a failed text model call gives the fixed refusal', noAnswer && [noAnswer.status, noAnswer.text], [503, ANSWER]);
check('the refusal of a failed text model call has the CORS header', noAnswer && noAnswer.headers.get('access-control-allow-origin'), SITE);
check('a failed text model call is not made again', noAnswer && textCalls(noAnswer), 1);
await refused('a failed text model does not pass the rate limit', await send(ask, {}, {}, { client: false, answerThrows: true }), 429, RATE);
await refused('a failed text model does not pass the origin check', await send(ask, { headers: { Origin: 'https://other.example' } }, {}, { answerThrows: true }), 403, 'This site is not allowed.');

// N25. A stream that fails after its start ends with one fixed event.
const cut = await send(ask, {}, {}, { answerBreaks: true });
const events = cut.text.split('\n\n').filter((line) => line !== '');
check('a cut stream keeps its pieces and ends with one error event', [cut.status, events.slice(1)], [200, ['data: {"text":"One."}', 'data: {"text":"Two."}', 'data: {"error":"answer"}']]);
check('a cut stream has no error text', cut.text.indexOf('ZZMARK'), -1);
const noStream = await send(ask, {}, { AI: { run: async (model, input) => (input.text ? { data: [[1, 2]] } : {}) } });
check('a model reply that is not a stream ends with the error event', noStream.text.endsWith('data: {"error":"answer"}\n\n'), true);

// An error inside a stream that does not throw, and a stream with no text.
const ERRORED = 'data: {"error":"answer"}';
const piece = 'data: {"response":"One."}';
async function answerOf(lines, end = '\n\n') {
	// end follows the last line.
	const stream = new Response(lines.join('\n\n') + (lines.length ? end : '')).body;
	const result = await send(ask, {}, {}, { answerStream: stream });
	// The first event is the citations.
	return { text: result.text, events: result.text.split('\n\n').filter((line) => line !== '').slice(1) };
}
const errorOnly = await answerOf(['data: {"error":"ZZMARK capacity"}', 'data: [DONE]']);
check('an error object in the stream ends with the error event', errorOnly.events, [ERRORED]);
check('an error object in the stream gives no error text', errorOnly.text.indexOf('ZZMARK'), -1);
for (const field of ['"error":{"message":"ZZMARK"}', '"errors":[{"message":"ZZMARK"}]']) {
	const late = await answerOf([piece, 'data: {' + field + '}', 'data: {"response":"Later."}', 'data: {' + field + '}']);
	check('an error object after some text ends the answer once, ' + field.split(':')[0], late.events, ['data: {"text":"One."}', ERRORED]);
}
check('a stream with only the end mark ends with the error event', (await answerOf(['data: [DONE]'])).events, [ERRORED]);
check('a stream with no line ends with the error event', (await answerOf([])).events, [ERRORED]);
for (const last of ['{"usage":{"total_tokens":3}}', '{"response":""}', '{"response":"","error":null,"errors":[]}']) {
	const normal = await answerOf([piece, 'data: ' + last, 'data: [DONE]']);
	check('a normal answer has no error event, last line ' + last, normal.events, ['data: {"text":"One."}']);
}

// The last line of a stream can end with no newline.
const second = 'data: {"response":"Two."}';
check('one piece with no newline is sent with no error event', (await answerOf([piece], '')).events, ['data: {"text":"One."}']);
check('a last piece with no newline is sent', (await answerOf([piece, second], '')).events, ['data: {"text":"One."}', 'data: {"text":"Two."}']);
check('a last error line with no newline ends with the one error event', (await answerOf([piece, 'data: {"error":"ZZMARK"}'], '')).events, ['data: {"text":"One."}', ERRORED]);

// A visitor who leaves cancels the model stream.
let pulls = 0;
let cancelled = false;
const slow = new ReadableStream({
	pull(controller) {
		pulls++;
		if (pulls === 1) {
			controller.enqueue(new TextEncoder().encode(piece + '\n\n'));
			return undefined;
		}
		return new Promise(() => {});
	},
	cancel() {
		cancelled = true;
	},
}, { highWaterMark: 0 });
const left = await worker.fetch(request(ask), fakeEnv({}, { answerStream: slow }).env);
const visitor = left.body.getReader();
await visitor.read();
await visitor.read();
await visitor.cancel();
await new Promise((resolve) => setTimeout(resolve, 10));
check('a cancel by the visitor cancels the model stream and reads no more', [cancelled, pulls], [true, 2]);

process.exit(failures > 0 ? 1 : 0);
