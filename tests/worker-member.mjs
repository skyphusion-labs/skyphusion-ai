// Sends the member search request that PHP built to the real Worker gate, with
// the bindings that the PHP deploy wrote. Issue #286, threat model N7.
//
// Run: node tests/worker-member.mjs '<json>'   (the PHP suite runs it)
// Input: { bindings: [...], url, headers, body }. Output: { status, body }.
import worker from '../worker/index.js';

const given = JSON.parse(process.argv[2]);
const env = {
	AI: { run: async () => ({ data: [[1, 2]] }) },
	VECTORIZE: {
		query: async () => ({ matches: [{ metadata: { post_id: 1, title: 'Linen shirt', url: 'https://shop.example/linen' } }] }),
	},
};
for (const binding of given.bindings) {
	if (binding.type === 'plain_text' || binding.type === 'secret_text') {
		env[binding.name] = binding.text;
	}
}
// The WordPress HTTP transport sends Content-Length and no Origin.
const response = await worker.fetch(new Request(given.url, {
	method: 'POST',
	headers: { ...given.headers, 'Content-Length': String(new TextEncoder().encode(given.body).length) },
	body: given.body,
}), env);
console.log(JSON.stringify({ status: response.status, body: await response.text() }));
