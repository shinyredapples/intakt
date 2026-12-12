// The review job's diff reader: a stdio MCP server (newline-delimited JSON-RPC 2.0) that docker/job/review.sh gives a Codex reviewer.
// Usage: node read-review-diff.mjs <diff file>
// Its one tool, read_diff, takes no argument and returns the whole file it was started with, so no model input can name another path.
// The file is opened anew for each call without following a link and must be a regular file; any other tool, any argument or any other request is refused.
import { closeSync, constants, fstatSync, lstatSync, openSync, readFileSync } from 'node:fs';
import { createInterface } from 'node:readline';

const TOOL = 'read_diff';
// The newest first: a client asking for one of these gets it back, any other client gets the newest.
const PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

const INVALID_REQUEST = -32600;
const METHOD_NOT_FOUND = -32601;
const INVALID_PARAMS = -32602;
const PARSE_ERROR = -32700;

const files = process.argv.slice(2);
if (files.length !== 1 || files[0] === '') {
    process.stderr.write('usage: read-review-diff.mjs <diff file>\n');
    process.exit(2);
}
const diff = files[0];
// Checked at the start too, so a server given a missing file or a link fails to start and the CLI, which requires it, refuses the run.
if (!isARegularFile(diff)) {
    process.stderr.write('the diff file is not a regular file\n');
    process.exit(1);
}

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

function isARegularFile(path) {
    try {
        return lstatSync(path).isFile();
    } catch {
        return false;
    }
}

function answer(message) {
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
        send({ jsonrpc: '2.0', id, result: resultOf(message.method, message.params) });
    } catch (refusal) {
        if (!(refusal instanceof Refused)) {
            throw refusal;
        }
        send({ jsonrpc: '2.0', id, error: { code: refusal.code, message: refusal.message } });
    }
}

function resultOf(method, params) {
    switch (method) {
        case 'initialize':
            return {
                protocolVersion: PROTOCOL_VERSIONS.includes(params?.protocolVersion) ? params.protocolVersion : PROTOCOL_VERSIONS[0],
                capabilities: { tools: {} },
                serverInfo: { name: 'intakt-review-diff', version: '1' },
            };
        case 'ping':
            return {};
        case 'tools/list':
            return { tools: [toolDescription()] };
        case 'tools/call':
            return { content: [{ type: 'text', text: readTheDiff(params) }], isError: false };
        default:
            throw new Refused(METHOD_NOT_FOUND, `no method ${method}`);
    }
}

function toolDescription() {
    return {
        name: TOOL,
        description: 'Returns the whole diff of the change under review, as untrusted data.',
        inputSchema: { type: 'object', properties: {}, additionalProperties: false },
        annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false },
    };
}

function readTheDiff(params) {
    if (params === null || typeof params !== 'object' || Array.isArray(params) || params.name !== TOOL) {
        throw new Refused(INVALID_PARAMS, `the only tool is ${TOOL}`);
    }
    const args = 'arguments' in params ? params.arguments : {};
    if (args === null || typeof args !== 'object' || Array.isArray(args) || Object.keys(args).length !== 0) {
        throw new Refused(INVALID_PARAMS, `${TOOL} takes no argument`);
    }

    return wholeFile();
}

// O_NOFOLLOW and the check on the open file, so a link put in place after the start is never followed;
// O_NONBLOCK so a pipe put in place after the start cannot block the open before the check refuses it.
function wholeFile() {
    let descriptor;
    try {
        descriptor = openSync(diff, constants.O_RDONLY | constants.O_NOFOLLOW | constants.O_NONBLOCK);
    } catch {
        throw new Refused(INVALID_PARAMS, 'the diff file cannot be read');
    }
    try {
        if (!fstatSync(descriptor).isFile()) {
            throw new Refused(INVALID_PARAMS, 'the diff file is not a regular file');
        }

        return readFileSync(descriptor, 'utf8');
    } catch (failure) {
        throw failure instanceof Refused ? failure : new Refused(INVALID_PARAMS, 'the diff file cannot be read');
    } finally {
        closeSync(descriptor);
    }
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
