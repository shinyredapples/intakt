// read_diff takes no argument, so no model input can name another path than the one file the job started the reader with.
import { closeSync, constants, fstatSync, openSync, readSync } from 'node:fs';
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
// Opened once, so a rename or link put at the path after the start cannot change what is read; a server given a
// missing file or a link fails to start and the CLI, which requires it, refuses the run.
const descriptor = openTheDiff();
if (descriptor === null) {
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

// O_NOFOLLOW refuses a link; O_NONBLOCK so a pipe cannot block the open before the check refuses it.
function openTheDiff() {
    let opened;
    try {
        opened = openSync(diff, constants.O_RDONLY | constants.O_NOFOLLOW | constants.O_NONBLOCK);
        if (fstatSync(opened).isFile()) {
            return opened;
        }
        closeSync(opened);
    } catch {
        return null;
    }

    return null;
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

// Read from position 0 of the file opened at the start, never from the path.
function wholeFile() {
    try {
        const size = fstatSync(descriptor).size;
        const buffer = Buffer.alloc(size);
        let done = 0;
        while (done < size) {
            const count = readSync(descriptor, buffer, done, size - done, done);
            if (count === 0) {
                break;
            }
            done += count;
        }

        return buffer.subarray(0, done).toString('utf8');
    } catch {
        throw new Refused(INVALID_PARAMS, 'the diff file cannot be read');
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
