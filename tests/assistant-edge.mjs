// Runs assets/js/assistant-edge.js against a stand-in page, and sends what it
// posts to the real Worker gate. Issue #286, threat model N1 and N2: the
// browser trims a long chat so that the Worker does not refuse it.
//
// Run: node tests/assistant-edge.mjs   (the PHP suite runs it)
// Prints "ok <label>" or "FAIL <label>"; exits 1 on any FAIL.
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import worker from '../worker/index.js';

let failures = 0;
function check(label, actual, expected) {
	if (JSON.stringify(actual) === JSON.stringify(expected)) {
		console.log('ok assistant edge: ' + label);
		return;
	}
	console.log('FAIL assistant edge: ' + label + '\n  actual: ' + JSON.stringify(actual) + '\n  expected: ' + JSON.stringify(expected));
	failures++;
}

function element() {
	return {
		children: [],
		textContent: '',
		appendChild(child) {
			this.children.push(child);
		},
	};
}

const input = element();
const out = element();
const transcript = element();
let submit = null;
const form = {
	addEventListener: (name, handler) => { submit = handler; },
	querySelector: (selector) => {
		if (selector === 'input') {
			return input;
		}
		return selector.indexOf('transcript') !== -1 ? transcript : out;
	},
	getAttribute: (name) => ({ 'data-worker': 'https://skyphusion-ai.example.workers.dev', 'data-keep': '10', 'data-model': 'x', 'data-site': 'shop.example' })[name] || null,
};

const sent = [];
const statuses = [];
let reply = '';
let refuse = false;
// A page with no title and no address. The Worker answers, and sends no citation list.
const page = { matches: [{ metadata: { post_id: 1, site: 'shop.example' } }] };
let found = () => page;
// 'model' fails the model stream. 'line' fails the reply on its way to the browser.
let breaks = '';
function cutStream(line) {
	const lines = [line];
	return new ReadableStream({
		pull(controller) {
			if (lines.length === 0) {
				controller.error(new Error('the stream failed'));
				return;
			}
			controller.enqueue(new TextEncoder().encode(lines.shift()));
		},
	});
}
const limiter = { limit: async () => ({ success: !refuse }) };
const env = {
	ALLOWED_ORIGIN: 'https://shop.example',
	SITE_KEY: 'shop.example',
	MODEL: '@cf/meta/llama-3.3-70b-instruct-fp8-fast',
	RL_CLIENT: limiter,
	RL_GLOBAL: limiter,
	VECTORIZE: { query: async () => found() },
	AI: {
		run: async (model, data) => {
			if (data.text) {
				return { data: [[1, 2]] };
			}
			if (data.stream) {
				if (breaks === 'empty') {
					return new Response('data: [DONE]\n\n').body;
				}
				if (breaks === 'model') {
					return cutStream('data: {"response":"Half an"}\n\n');
				}
				return new Response('data: ' + JSON.stringify({ response: reply }) + '\n\n').body;
			}
			return { response: 'Summary.' };
		},
	},
};

const sandbox = {
	document: {
		querySelectorAll: () => [form],
		createElement: element,
		createTextNode: element,
	},
	TextDecoder: TextDecoder,
	fetch: async (url, init) => {
		sent.push(JSON.parse(init.body));
		if (breaks === 'line') {
			return new Response(cutStream('data: {"text":"Half an"}\n\n'));
		}
		const response = await worker.fetch(new Request(url, {
			method: 'POST',
			headers: {
				...init.headers,
				Origin: 'https://shop.example',
				'CF-Connecting-IP': '203.0.113.7',
				'Content-Length': String(new TextEncoder().encode(init.body).length),
			},
			body: init.body,
		}), env);
		statuses.push(response.status);
		return response;
	},
};
vm.runInNewContext(readFileSync(new URL('../assets/js/assistant-edge.js', import.meta.url), 'utf8'), sandbox);

async function ask(question) {
	const before = transcript.children.length;
	input.value = question;
	submit({ preventDefault() {} });
	// The question line, then the answer or the refusal.
	for (let wait = 0; wait < 500 && transcript.children.length < before + 2; wait++) {
		await new Promise((resolve) => setTimeout(resolve, 2));
	}
}

reply = 'a'.repeat(1501);
await ask('q'.repeat(500));
reply = 'short';
for (let turn = 2; turn <= 22; turn++) {
	await ask('question ' + turn);
}

check('the request names no model', Object.keys(sent[0]).sort(), ['keep', 'question', 'site', 'turns']);
check('the request names the site of the page', sent[0].site, 'shop.example');
check('a 1501 character answer is sent as 1500', sent[1].turns[0].answer.length, 1500);
check('the page shows the whole answer', transcript.children[1].textContent.length, 1501);
check('20 turns are all sent', [sent[20].turns.length, sent[20].turns[0].question.length], [20, 500]);
check('turn 21 drops turn 1', [sent[21].turns.length, sent[21].turns[0].question, sent[21].turns[19].question], [20, 'question 2', 'question 21']);
check('the Worker accepts the whole long chat', [...new Set(statuses)], [200]);

refuse = true;
await ask('one more');
check('a refusal is shown', transcript.children[transcript.children.length - 1].textContent, 'Too many questions. Wait one minute.');
refuse = false;
env.SITE_KEY = 'shop.example/b';
await ask('after the other site took the Worker');
check('a page of another site shows the refusal, not an answer', transcript.children[transcript.children.length - 1].textContent, 'This chat does not belong to this site.');
env.SITE_KEY = 'shop.example';
await ask('again');
check('a refusal is not kept as a turn', sent[sent.length - 1].turns[19].question, 'question 22');

// Issues #354 and #376. The edge form shows both new replies.
const last = () => transcript.children[transcript.children.length - 1].textContent;
found = () => ({ matches: [] });
await ask('nothing here');
check('the fixed answer for no page is shown', last(), 'No page on this site matches that question.');
found = () => { throw new Error('index does not exist'); };
await ask('no index');
check('a short message is shown for a missing index', last(), 'The assistant cannot search this site now. Try again later.');

// Issue #390, threat model N25. A cut answer is shown, but is not an earlier turn.
found = () => page;
const CUT = 'The assistant did not finish the answer. Try again later.';
for (const kind of ['model', 'line']) {
	breaks = kind;
	await ask('cut at the ' + kind);
	const tail = transcript.children.slice(-2).map((child) => child.textContent);
	check('a cut answer is shown with a fixed text, cut at the ' + kind, tail, ['Half an', CUT]);
	breaks = '';
	await ask('after the cut at the ' + kind);
	const kept = sent[sent.length - 1].turns.map((turn) => turn.question);
	check('a cut answer is not sent as an earlier turn, cut at the ' + kind, kept.indexOf('cut at the ' + kind), -1);
}

breaks = 'empty';
await ask('an empty answer');
check('an empty answer is shown with a fixed text', transcript.children.slice(-1)[0].textContent, CUT);
breaks = '';
await ask('after the empty answer');
check('an empty answer is not sent as an earlier turn', sent[sent.length - 1].turns.map((turn) => turn.question).indexOf('an empty answer'), -1);

process.exit(failures > 0 ? 1 : 0);
