/**
 * Site assistant stream. Runs on the merchant account.
 * The AI binding is named AI. This file has no API token.
 * It does not call Skyphusion.
 * A chat of more than ten turns sends one short summary of the older turns.
 * The summary is one text call. The page still shows every turn.
 * This file does not store the chat.
 * On each chat request it reads the visitor IP address (CF-Connecting-IP).
 * For IPv6 it keeps the first 64 bits only. It gives that value to Workers
 * rate limiting on this account, as a counter key for 60 seconds. It does not
 * write the address to storage or to a log. It does not send the address to
 * the site, to the model, to the gateway tag or to Skyphusion.
 * The rate limit is not a spend cap.
 * A saved gateway id is passed on each model call.
 * A blank gateway id leaves the call on the AI binding.
 * Vectorize stays on the Vectorize binding.
 */
const EMBED_MODEL = '@cf/baai/bge-large-en-v1.5';

// Ceilings. No request field, saved setting or binding text changes them.
// One request makes at most one embedding call and two text calls.
const MAX_BODY_BYTES = 131072;
const MAX_QUESTION = 500;
const MAX_TURNS = 20;
const MAX_TURN_QUESTION = 500;
const MAX_TURN_ANSWER = 1500;
const MAX_KEEP = 10;
const ANSWER_MAX_TOKENS = 600;
const SUMMARY_MAX_TOKENS = 120;
const SUMMARY_MAX_CHARS = 400;
const RATE_KEY = 'skyphusion-ai';

// The whole answer when the lookup finds no page. No text model call is made.
const NO_PAGE_ANSWER = 'No page on this site matches that question.';

// Every refusal is one of these. None holds a byte from the request.
const REFUSALS = Object.freeze({
	method: [405, 'Send a POST request.'],
	length: [411, 'The request has no valid length.'],
	size: [413, 'The request is too large.'],
	body: [400, 'The request body is not a JSON object.'],
	action: [400, 'The action is not known.'],
	question: [400, 'The question is empty or too long.'],
	turns: [400, 'The earlier turns are not valid.'],
	keep: [400, 'The turn window is not valid.'],
	secret: [403, 'This call is for the site only.'],
	origin: [403, 'This site is not allowed.'],
	site: [403, 'This chat does not belong to this site.'],
	client: [403, 'The request has no client address.'],
	rate: [429, 'Too many questions. Wait one minute.'],
	model: [503, 'The assistant has no model.'],
	limiter: [503, 'The assistant is not available.'],
	lookup: [503, 'The assistant cannot search this site now. Try again later.'],
	answer: [503, 'The assistant cannot answer now. Try again later.'],
});

function skyphusionAiRefuse(name, headers) {
	const refusal = REFUSALS[name];
	return new Response(refusal[1], { status: refusal[0], headers: headers });
}

// The declared length is checked first. It is caller text, so the read also
// stops at the cap.
async function skyphusionAiBody(request) {
	const length = request.headers.get('Content-Length') || '';
	if (!/^[0-9]+$/.test(length)) {
		return { refusal: 'length' };
	}
	if (Number(length) > MAX_BODY_BYTES) {
		return { refusal: 'size' };
	}
	const chunks = [];
	let total = 0;
	if (request.body) {
		const reader = request.body.getReader();
		while (true) {
			const chunk = await reader.read();
			if (chunk.done) {
				break;
			}
			total += chunk.value.byteLength;
			if (total > MAX_BODY_BYTES) {
				await reader.cancel();
				return { refusal: 'size' };
			}
			chunks.push(chunk.value);
		}
	}
	const bytes = new Uint8Array(total);
	let at = 0;
	for (const chunk of chunks) {
		bytes.set(chunk, at);
		at += chunk.byteLength;
	}
	let payload = null;
	try {
		payload = JSON.parse(new TextDecoder().decode(bytes));
	} catch (error) {
		payload = null;
	}
	if (!payload || typeof payload !== 'object' || Array.isArray(payload)) {
		return { refusal: 'body' };
	}
	return { payload: payload };
}

function skyphusionAiText(value, max) {
	return typeof value === 'string' && value.length <= max;
}

// Name of the first broken rule, or an empty string. Nothing is cut or repaired.
function skyphusionAiInvalid(payload) {
	if (typeof payload.question !== 'string') {
		return 'question';
	}
	const asked = payload.question.trim();
	if (!asked || asked.length > MAX_QUESTION) {
		return 'question';
	}
	const turns = payload.turns;
	if (turns !== undefined) {
		if (!Array.isArray(turns) || turns.length > MAX_TURNS) {
			return 'turns';
		}
		for (const row of turns) {
			if (!row || typeof row !== 'object' || !skyphusionAiText(row.question, MAX_TURN_QUESTION) || !skyphusionAiText(row.answer, MAX_TURN_ANSWER)) {
				return 'turns';
			}
		}
	}
	const keep = payload.keep;
	if (keep !== undefined && !(Number.isInteger(keep) && keep >= 0 && keep <= MAX_KEEP)) {
		return 'keep';
	}
	return '';
}

// Constant time over two digests of equal length.
async function skyphusionAiSecretMatches(env, given) {
	const secret = String(env.BACKFILL_SECRET || '');
	const value = String(given || '');
	if (!secret || !value) {
		return false;
	}
	const encoder = new TextEncoder();
	const left = new Uint8Array(await crypto.subtle.digest('SHA-256', encoder.encode(secret)));
	const right = new Uint8Array(await crypto.subtle.digest('SHA-256', encoder.encode(value)));
	let difference = 0;
	for (let index = 0; index < left.length; index++) {
		difference |= left[index] ^ right[index];
	}
	return difference === 0;
}

// An IPv4 address is the key as it is. One caller commonly holds a whole IPv6
// /64, so an IPv6 key is the first four groups. An empty string means no key.
function skyphusionAiClientKey(address) {
	const value = String(address || '').toLowerCase();
	const prefix = RATE_KEY + ':client:';
	const ipv4 = /^(?:(?:25[0-5]|2[0-4][0-9]|1[0-9]{2}|[1-9]?[0-9])\.){3}(?:25[0-5]|2[0-4][0-9]|1[0-9]{2}|[1-9]?[0-9])$/;
	if (ipv4.test(value)) {
		return prefix + value;
	}
	if (value.length > 45 || value.indexOf(':') === -1 || !/^[0-9a-f:.]+$/.test(value)) {
		return '';
	}
	const halves = value.split('::');
	if (halves.length > 2) {
		return '';
	}
	const head = halves[0] ? halves[0].split(':') : [];
	const tail = halves.length === 2 && halves[1] ? halves[1].split(':') : [];
	// A dotted group is only the last 32 bits of the address.
	const end = halves.length === 2 ? tail : head;
	if (end.length && ipv4.test(end[end.length - 1])) {
		const bytes = end.pop().split('.').map(Number);
		end.push((bytes[0] * 256 + bytes[1]).toString(16), (bytes[2] * 256 + bytes[3]).toString(16));
	}
	const missing = 8 - head.length - tail.length;
	if (halves.length === 1 ? missing !== 0 : missing < 1) {
		return '';
	}
	const groups = head.concat(new Array(missing).fill('0'), tail);
	if (!groups.every(function (group) { return /^[0-9a-f]{1,4}$/.test(group); })) {
		return '';
	}
	const numbers = groups.map(function (group) { return parseInt(group, 16); });
	// ::ffff:0:0/96 is an IPv4 address in every spelling.
	if (numbers.slice(0, 5).every(function (number) { return number === 0; }) && numbers[5] === 0xffff) {
		return prefix + [numbers[6] >> 8, numbers[6] & 255, numbers[7] >> 8, numbers[7] & 255].join('.');
	}
	return prefix + numbers.slice(0, 4).map(function (number) { return number.toString(16); }).join(':') + '/64';
}

// No limiter, no answer. The client limit is first, so one caller who is over
// it does not use up the limit for all callers.
async function skyphusionAiLimit(env, clientKey) {
	const client = env.RL_CLIENT;
	const all = env.RL_GLOBAL;
	if (!client || typeof client.limit !== 'function' || !all || typeof all.limit !== 'function') {
		return 'limiter';
	}
	try {
		const one = await client.limit({ key: clientKey });
		if (!one || one.success !== true) {
			return 'rate';
		}
		const every = await all.limit({ key: RATE_KEY + ':global' });
		if (!every || every.success !== true) {
			return 'rate';
		}
	} catch (error) {
		return 'limiter';
	}
	return '';
}

function skyphusionAiTextModel(env, model) {
	const id = String(env.GATEWAY_ID || '').trim();
	const route = String(env.GATEWAY_ROUTE || '').trim();
	if (id && route) {
		return 'dynamic/' + route;
	}
	return String(model || '');
}

function skyphusionAiGateway(env, feature, model, tool) {
	const id = String(env.GATEWAY_ID || '').trim();
	if (!id) {
		return null;
	}
	const gateway = {
		id: id,
		metadata: {
			site: String(env.SITE_URL || ''),
			feature: feature,
			model: String(model || ''),
			user: '',
			tool: tool,
		},
	};
	const cache = String(env.GATEWAY_CACHE || '');
	if (cache === 'skip') {
		gateway.skipCache = true;
	} else if (/^[1-9][0-9]*$/.test(cache)) {
		gateway.cacheTtl = Number(cache);
	}
	if (feature === 'embeddings') {
		gateway.collectLog = false;
	} else {
		gateway.collectLog = String(env.GATEWAY_COLLECT || '') === 'true';
	}
	return gateway;
}

async function skyphusionAiRun(env, model, input, feature, tool, logModel) {
	const tagged = logModel == null ? model : logModel;
	const gateway = skyphusionAiGateway(env, feature, tagged, tool);
	if (!gateway) {
		return env.AI.run(model, input);
	}
	return env.AI.run(model, input, { gateway: gateway });
}

export default {
	async fetch(request, env) {
		const headers = skyphusionAiCors(env);
		if (request.method === 'OPTIONS') {
			return new Response(null, { status: 204, headers: headers });
		}
		if (request.method !== 'POST') {
			return skyphusionAiRefuse('method', headers);
		}
		const read = await skyphusionAiBody(request);
		if (read.refusal) {
			return skyphusionAiRefuse(read.refusal, headers);
		}
		const payload = read.payload;
		if (payload.action !== undefined && payload.action !== 'retrieve') {
			return skyphusionAiRefuse('action', headers);
		}
		const retrieve = payload.action === 'retrieve';
		if (retrieve) {
			// The site calls this from PHP, with no Origin header. The secret is the proof.
			if (!(await skyphusionAiSecretMatches(env, request.headers.get('x-skyphusion-worker')))) {
				return skyphusionAiRefuse('secret', headers);
			}
		} else if (!env.ALLOWED_ORIGIN || (request.headers.get('Origin') || '') !== env.ALLOWED_ORIGIN) {
			// This stops other web pages in a browser. It does not stop a caller
			// outside a browser, which can send any Origin header.
			return skyphusionAiRefuse('origin', headers);
		} else if (!env.SITE_KEY || payload.site !== env.SITE_KEY) {
			// Sites in two paths of one host have the same origin. The key that
			// the page names keeps one site's chat off another site's Worker.
			// The key is public, and a caller outside a browser can send it.
			return skyphusionAiRefuse('site', headers);
		}
		const invalid = skyphusionAiInvalid(payload);
		if (invalid) {
			return skyphusionAiRefuse(invalid, headers);
		}
		const question = payload.question.trim();
		if (retrieve) {
			const listed = await skyphusionAiPages(env, question);
			if (listed === null) {
				return skyphusionAiRefuse('lookup', headers);
			}
			headers.set('content-type', 'application/json; charset=utf-8');
			return new Response(JSON.stringify({ pages: listed }), { headers: headers });
		}
		// The caller does not choose the model. A model field is ignored.
		const model = String(env.MODEL || '').trim();
		if (!model) {
			return skyphusionAiRefuse('model', headers);
		}
		const clientKey = skyphusionAiClientKey(request.headers.get('CF-Connecting-IP'));
		if (!clientKey) {
			return skyphusionAiRefuse('client', headers);
		}
		const limited = await skyphusionAiLimit(env, clientKey);
		if (limited) {
			return skyphusionAiRefuse(limited, headers);
		}
		const pages = await skyphusionAiPages(env, question);
		if (pages === null) {
			return skyphusionAiRefuse('lookup', headers);
		}
		if (!pages.length) {
			headers.set('content-type', 'text/event-stream; charset=utf-8');
			headers.set('cache-control', 'no-cache');
			return new Response('data: ' + JSON.stringify({ text: NO_PAGE_ANSWER }) + '\n\n', { headers: headers });
		}
		const earlier = await skyphusionAiEarlier(env, model, payload.turns, payload.keep);
		let prompt = skyphusionAiPrompt(question, pages);
		if (earlier) {
			prompt += '\n' + earlier;
		}
		const runModel = skyphusionAiTextModel(env, model);
		// The catch is here, after each check above. A failed call is not made
		// again, and its error text does not leave the Worker.
		let aiStream;
		try {
			aiStream = await skyphusionAiRun(env, runModel, {
				messages: [{ role: 'user', content: prompt }],
				stream: true,
				max_tokens: ANSWER_MAX_TOKENS,
			}, 'text', 'assistant', model);
		} catch (error) {
			return skyphusionAiRefuse('answer', headers);
		}

		headers.set('content-type', 'text/event-stream; charset=utf-8');
		headers.set('cache-control', 'no-cache');
		return new Response(skyphusionAiEvents(aiStream, pages), { headers: headers });
	},
	async scheduled(event, env) {
		await skyphusionAiBackfill(env);
	},
};

// Null means that the lookup failed. An empty list means that it ran and found
// no page of this site. The error text of a failed lookup is not kept.
async function skyphusionAiPages(env, question) {
	if (!env.AI || !env.VECTORIZE) {
		return null;
	}
	let found = null;
	try {
		const embedded = await skyphusionAiRun(env, EMBED_MODEL, { text: [question] }, 'embeddings', 'embeddings');
		let vector = null;
		if (embedded && Array.isArray(embedded.data)) {
			if (Array.isArray(embedded.data[0])) {
				vector = embedded.data[0];
			} else if (typeof embedded.data[0] === 'number') {
				vector = embedded.data;
			}
		}
		if (!vector) {
			return null;
		}
		found = await env.VECTORIZE.query(vector, { topK: 20, returnMetadata: 'all' });
	} catch (error) {
		return null;
	}
	if (!found || !Array.isArray(found.matches)) {
		return null;
	}
	const rows = found.matches;
	const pages = [];
	const seen = {};
	for (const row of rows) {
		const meta = row.metadata || {};
		// Before the duplicate check and the limit, so it takes no place.
		if (!skyphusionAiOurs(env, meta)) {
			continue;
		}
		const key = String(meta.post_id || meta.url || '');
		if (key && seen[key]) {
			continue;
		}
		if (key) {
			seen[key] = true;
		}
		pages.push(skyphusionAiCite(meta));
		if (pages.length >= 5) {
			break;
		}
	}
	return pages;
}

// True when one index entry belongs to this site. The key in the entry decides.
// An entry with no key is judged by its address.
function skyphusionAiOurs(env, meta) {
	if (typeof meta.site === 'string' && meta.site !== '') {
		return meta.site === String(env.SITE_KEY || '');
	}
	try {
		const base = new URL(String(env.SITE_URL || ''));
		const url = new URL(String(meta.url || ''));
		const web = (value) => value.protocol === 'https:' || value.protocol === 'http:';
		if (!web(base) || !web(url) || url.username || url.password || url.host !== base.host) {
			return false;
		}
		const path = base.pathname.replace(/\/+$/, '');
		return url.pathname === path || url.pathname.indexOf(path + '/') === 0;
	} catch (error) {
		return false;
	}
}

function skyphusionAiHttp(url) {
	const value = String(url || '').trim();
	if (!value || /\s/.test(value) || value.length > 500) {
		return '';
	}
	if (value.indexOf('https://') !== 0 && value.indexOf('http://') !== 0) {
		return '';
	}
	if (value.indexOf('@') !== -1) {
		return '';
	}
	return value;
}

function skyphusionAiWhole(value) {
	if (typeof value === 'number' && Number.isInteger(value)) {
		return value;
	}
	if (typeof value === 'string' && /^-?\d+$/.test(value)) {
		return Number(value);
	}
	return null;
}

function skyphusionAiCount(meta) {
	if (Object.prototype.hasOwnProperty.call(meta, 'count')) {
		const count = skyphusionAiWhole(meta.count);
		if (count === null || count < 0) {
			return null;
		}
		return count;
	}
	if (!Object.prototype.hasOwnProperty.call(meta, 'quantity')) {
		return null;
	}
	if (Object.prototype.hasOwnProperty.call(meta, 'managing_stock')) {
		const managing = meta.managing_stock === true || meta.managing_stock === 1 || meta.managing_stock === '1';
		if (!managing) {
			return null;
		}
	}
	const quantity = skyphusionAiWhole(meta.quantity);
	if (quantity === null || quantity < 0) {
		return null;
	}
	return quantity;
}

function skyphusionAiProduct(meta) {
	if (String(meta.post_type || '') === 'product') {
		return true;
	}
	if (String(meta.sku || '').trim() !== '') {
		return true;
	}
	const status = String(meta.stock_status || '');
	if (status === 'instock' || status === 'outofstock' || status === 'onbackorder') {
		return true;
	}
	if (Object.prototype.hasOwnProperty.call(meta, 'count') || Object.prototype.hasOwnProperty.call(meta, 'quantity')) {
		return true;
	}
	return false;
}

function skyphusionAiCite(meta) {
	const source = meta && typeof meta === 'object' ? meta : {};
	const page = {
		title: String(source.title || ''),
		url: String(source.url || ''),
	};
	if (!skyphusionAiProduct(source)) {
		return page;
	}
	const image = skyphusionAiHttp(source.image);
	if (image) {
		page.image = image;
	}
	const sku = String(source.sku || '').replace(/[\r\n]/g, '').trim();
	const status = String(source.stock_status || '');
	const count = skyphusionAiCount(source);
	const lines = [];
	if (sku) {
		lines.push('SKU ' + sku + '.');
	}
	if (status === 'instock') {
		lines.push('In stock.');
	} else if (status === 'outofstock') {
		lines.push('Out of stock.');
	} else if (status === 'onbackorder') {
		lines.push('On backorder.');
	}
	if (count !== null) {
		lines.push(String(count) + ' available.');
	}
	if (lines.length) {
		page.lines = lines;
	}
	return page;
}

function skyphusionAiPairs(turns) {
	const pairs = [];
	const rows = Array.isArray(turns) ? turns : [];
	for (const row of rows) {
		if (!row || typeof row !== 'object') {
			continue;
		}
		const asked = String(row.question || '').trim();
		const reply = String(row.answer || '').trim();
		if (!asked && !reply) {
			continue;
		}
		pairs.push('Visitor: ' + asked + '\nAssistant: ' + reply);
	}
	return pairs;
}

function skyphusionAiReplyText(result) {
	if (!result) {
		return '';
	}
	if (typeof result.response === 'string') {
		return result.response.trim();
	}
	if (result.choices && result.choices[0] && result.choices[0].message && typeof result.choices[0].message.content === 'string') {
		return result.choices[0].message.content.trim();
	}
	return '';
}

async function skyphusionAiEarlier(env, model, turns, keepValue) {
	const keep = keepValue === undefined ? MAX_KEEP : keepValue;
	if (keep < 1) {
		return '';
	}
	const pairs = skyphusionAiPairs(turns);
	if (pairs.length <= 10) {
		return pairs.slice(-keep).join('\n');
	}
	const older = pairs.slice(0, pairs.length - keep);
	const latest = pairs.slice(-keep);
	let block = '';
	if (env.AI && older.length) {
		// A failed summary call leaves the block out. The answer continues.
		try {
			const summary = await skyphusionAiRun(env, skyphusionAiTextModel(env, model), {
				messages: [{
					role: 'user',
					content: 'Summarize these earlier turns in one short block.\n' + older.join('\n'),
				}],
				max_tokens: SUMMARY_MAX_TOKENS,
			}, 'text', 'assistant', model);
			block = skyphusionAiReplyText(summary).slice(0, SUMMARY_MAX_CHARS);
		} catch (error) {
			block = '';
		}
	}
	const tail = latest.join('\n');
	if (!block) {
		return tail;
	}
	return 'Earlier talk:\n' + block + '\n' + tail;
}

function skyphusionAiPrompt(question, pages) {
	const lines = [];
	for (const page of pages) {
		if (page.title) {
			lines.push(page.title);
		}
	}
	return 'Answer from these pages only.\n' + lines.join('\n') + '\nQuestion: ' + question;
}

async function skyphusionAiBackfill(env) {
	if (!env.SITE_URL || !env.BACKFILL_SECRET || !env.AI) {
		return;
	}
	const site = String(env.SITE_URL).replace(/\/$/, '');
	const headers = { 'x-skyphusion-worker': env.BACKFILL_SECRET };
	const next = await fetch(site + '/wp-json/skyphusion-ai/v1/backfill-next', {
		method: 'POST',
		headers: headers,
	});
	if (!next.ok) {
		return;
	}
	const job = await next.json();
	if (!job || job.state !== 'ready' || !job.prompt) {
		return;
	}
	const backfillModel = String(job.model || env.MODEL || '');
	const result = await skyphusionAiRun(env, skyphusionAiTextModel(env, backfillModel), {
		messages: [{ role: 'user', content: job.prompt }],
	}, 'text', 'backfill', backfillModel);
	const text = skyphusionAiReplyText(result);
	if (!text) {
		return;
	}
	await fetch(site + '/wp-json/skyphusion-ai/v1/backfill-save', {
		method: 'POST',
		headers: {
			'content-type': 'application/json',
			'x-skyphusion-worker': env.BACKFILL_SECRET,
		},
		body: JSON.stringify({
			post_id: job.post_id,
			kind: job.kind,
			text: text,
		}),
	});
}

function skyphusionAiCors(env) {
	const headers = new Headers();
	headers.set('access-control-allow-origin', env.ALLOWED_ORIGIN || '');
	headers.set('access-control-allow-methods', 'POST, OPTIONS');
	headers.set('access-control-allow-headers', 'content-type');
	return headers;
}

function skyphusionAiEvents(aiStream, pages) {
	const encoder = new TextEncoder();
	const decoder = new TextDecoder();
	let reader = null;
	// Set when the visitor leaves. Nothing is sent or closed after that.
	let cancelled = false;
	return new ReadableStream({
		async start(controller) {
			const citations = Array.isArray(pages) ? pages.filter(function (page) {
				return page && (page.title || page.url);
			}) : [];
			if (citations.length) {
				controller.enqueue(encoder.encode('data: ' + JSON.stringify({ citations: citations }) + '\n\n'));
			}
			// An answer can fail after the reply started: a read fails, a line
			// holds an error, or no text comes at all. One event with a fixed code
			// ends the answer. The error text does not leave the Worker.
			let failed = false;
			let pieces = 0;
			try {
				reader = aiStream.getReader();
				let buffer = '';
				while (!cancelled && !failed) {
					const chunk = await reader.read();
					// A cancel also ends the read. Nothing more is sent then.
					if (cancelled) {
						break;
					}
					// At the end, what is left in the buffer is the last line.
					buffer += chunk.done ? decoder.decode() + '\n' : decoder.decode(chunk.value, { stream: true });
					let split = buffer.indexOf('\n');
					while (split !== -1 && !failed) {
						const line = buffer.slice(0, split).trim();
						buffer = buffer.slice(split + 1);
						split = buffer.indexOf('\n');
						if (!line.startsWith('data:')) {
							continue;
						}
						const data = line.slice(5).trim();
						if (data === '[DONE]') {
							continue;
						}
						let text = '';
						let errored = false;
						try {
							const parsed = JSON.parse(data);
							if (typeof parsed.response === 'string') {
								text = parsed.response;
							} else if (parsed.choices && parsed.choices[0] && parsed.choices[0].delta && typeof parsed.choices[0].delta.content === 'string') {
								text = parsed.choices[0].delta.content;
							}
							errored = skyphusionAiHasError(parsed);
						} catch (error) {
							text = '';
						}
						if (text) {
							pieces++;
							controller.enqueue(encoder.encode('data: ' + JSON.stringify({ text: text }) + '\n\n'));
						} else if (errored) {
							failed = true;
							reader.cancel().catch(function () {});
						}
					}
					if (chunk.done) {
						break;
					}
				}
			} catch (error) {
				failed = true;
			}
			if (cancelled) {
				return;
			}
			if (failed || pieces === 0) {
				controller.enqueue(encoder.encode('data: ' + JSON.stringify({ error: 'answer' }) + '\n\n'));
			}
			controller.close();
		},
		cancel(reason) {
			cancelled = true;
			return reader ? reader.cancel(reason).catch(function () {}) : undefined;
		},
	});
}

// An empty list or a null field is not an error.
function skyphusionAiHasError(row) {
	return [row.error, row.errors].some(function (value) {
		return Array.isArray(value) ? value.length > 0 : Boolean(value);
	});
}
