// run_probe only hands a probe to Intakt and waits for its answer: the probe runs outside the job, in Intakt's no-network sandbox, so this server needs no network and runs nothing itself.
import { existsSync, readFileSync, renameSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { createInterface } from 'node:readline';

const TOOL = 'run_probe';
// The newest first: a client asking for one of these gets it back, any other client gets the newest.
const PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];
// The same limits Intakt checks again, so a request it would refuse is refused here without a round trip.
const NAME = /^[A-Za-z0-9_][A-Za-z0-9_.-]*\.php$/;
const LONGEST_CONTENT_BYTES = 65536;
// Intakt looks at the job's output at an interval, so one look a second here costs nothing that matters.
const POLL_MILLISECONDS = 1000;

const INVALID_REQUEST = -32600;
const METHOD_NOT_FOUND = -32601;
const INVALID_PARAMS = -32602;
const PARSE_ERROR = -32700;

const folders = process.argv.slice(2);
if (folders.length !== 2 || folders.some((folder) => folder === '')) {
    process.stderr.write('usage: run-review-probe.mjs <answer folder> <output folder>\n');
    process.exit(2);
}
const [answers, output] = folders;
let calls = 0;

const lines = createInterface({ input: process.stdin, crlfDelay: Infinity });
lines.on('line', (line) => {
    if (line.trim() === '') {
        return;
    }
    let message;
    try {
        message = JSON.parse(line);
    } catch {
        send({ jsonrpc: '2.0', id: null, error: { code: PARSE_ERROR, message: 'the line is no JSON' } });
        return;
    }
    answer(message);
});
// The CLI that started the server is gone, so a call still waiting for its answer has no one to give it to.
lines.on('close', () => process.exit(0));

async function answer(message) {
    if (message === null || typeof message !== 'object' || Array.isArray(message) || message.jsonrpc !== '2.0' || typeof message.method !== 'string') {
        send({ jsonrpc: '2.0', id: null, error: { code: INVALID_REQUEST, message: 'the message is no JSON-RPC 2.0 request' } });
        return;
    }
    // A notification gets no answer, whatever it says.
    if (!('id' in message)) {
        return;
    }
    const id = message.id;
    try {
        send({ jsonrpc: '2.0', id, result: await resultOf(message.method, message.params) });
    } catch (refusal) {
        if (!(refusal instanceof Refused)) {
            throw refusal;
        }
        send({ jsonrpc: '2.0', id, error: { code: refusal.code, message: refusal.message } });
    }
}

async function resultOf(method, params) {
    switch (method) {
        case 'initialize':
            return {
                protocolVersion: PROTOCOL_VERSIONS.includes(params?.protocolVersion) ? params.protocolVersion : PROTOCOL_VERSIONS[0],
                capabilities: { tools: {} },
                serverInfo: { name: 'intakt-review-probe', version: '1' },
            };
        case 'ping':
            return {};
        case 'tools/list':
            return { tools: [toolDescription()] };
        case 'tools/call':
            return { content: [{ type: 'text', text: await runTheProbe(params) }], isError: false };
        default:
            throw new Refused(METHOD_NOT_FOUND, `no method ${method}`);
    }
}

function toolDescription() {
    return {
        name: TOOL,
        description: 'Runs one PHP probe you wrote against the exact head in Intakt\'s no-network sandbox, through the project\'s bin/probe, within the review\'s probe budget, and returns its output as untrusted data, or why no probe ran. Nothing the probe writes reaches the branch or your checkout.',
        inputSchema: {
            type: 'object',
            properties: {
                name: { type: 'string', description: 'The probe\'s file name under tests/Probe, such as CartTotalProbe.php.' },
                content: { type: 'string', description: 'The whole PHP file.' },
            },
            required: ['name', 'content'],
            additionalProperties: false,
        },
        annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: false, openWorldHint: false },
    };
}

async function runTheProbe(params) {
    if (params === null || typeof params !== 'object' || Array.isArray(params) || params.name !== TOOL) {
        throw new Refused(INVALID_PARAMS, `the only tool is ${TOOL}`);
    }
    const probe = params.arguments;
    if (probe === null || typeof probe !== 'object' || Array.isArray(probe) || Object.keys(probe).sort().join(',') !== 'content,name') {
        throw new Refused(INVALID_PARAMS, `${TOOL} takes a name and a content, nothing else`);
    }
    if (typeof probe.name !== 'string' || !NAME.test(probe.name)) {
        throw new Refused(INVALID_PARAMS, 'the name must be a PHP file name of letters, digits, dots, dashes and underscores');
    }
    if (typeof probe.content !== 'string' || Buffer.byteLength(probe.content, 'utf8') > LONGEST_CONTENT_BYTES) {
        throw new Refused(INVALID_PARAMS, `the content must be text of at most ${LONGEST_CONTENT_BYTES} bytes`);
    }
    calls += 1;
    const number = calls;
    handOver(number, probe);

    return awaitTheAnswer(number);
}

// Renamed into place, so Intakt never reads a request that is half written.
function handOver(number, probe) {
    const part = join(output, `probe-${number}.part`);
    writeFileSync(part, JSON.stringify({ name: probe.name, content: probe.content }), { mode: 0o600 });
    renameSync(part, join(output, `probe-${number}.json`));
}

// Without a limit of its own, because the job's time limit ends the wait, and the CLI's own limit for a tool is set above it.
async function awaitTheAnswer(number) {
    const file = join(answers, `answer-${number}.json`);
    while (!existsSync(file)) {
        await new Promise((resolve) => setTimeout(resolve, POLL_MILLISECONDS));
    }
    let text;
    try {
        text = JSON.parse(readFileSync(file, 'utf8')).text;
    } catch {
        throw new Refused(INVALID_PARAMS, 'Intakt\'s answer cannot be read');
    }
    if (typeof text !== 'string') {
        throw new Refused(INVALID_PARAMS, 'Intakt\'s answer cannot be read');
    }

    return text;
}

function send(message) {
    process.stdout.write(`${JSON.stringify(message)}\n`);
}

class Refused extends Error {
    constructor(code, message) {
        super(message);
        this.code = code;
    }
}
