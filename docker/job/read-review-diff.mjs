// The one file tool of a review job's Codex whose prompt cut the diff: a stdio MCP server that serves the file named on its command line, and nothing else.
// Usage: node read-review-diff.mjs <file>
// The path comes from docker/job/review.sh, never from the model, whose only argument is the number of a part; the file is read once, at start.
// Parts, because Codex hands the model at most the tool's output budget and logs the whole answer, so only a part below that budget reaches the model uncut (CodexDiffParts checks the parts the log shows).
import { readFileSync } from 'node:fs';
import { createInterface } from 'node:readline';

const TOOL = 'read_diff_part';

// Half of the 4,000-token output budget docker/job/review.sh gives the tool, which Codex counts as 16,000 bytes; CodexDiffParts refuses a larger part.
const PART_BYTES = 8000;

const parts = partsOf(readFileSync(process.argv[2]));

// Ended after a line end where the part has one, so a diff line is rarely split, and never inside a UTF-8 character, so each part is text of its own.
function partsOf(bytes) {
    const found = [];
    let start = 0;
    while (start < bytes.length) {
        let end = Math.min(start + PART_BYTES, bytes.length);
        if (end < bytes.length) {
            const lineEnd = bytes.lastIndexOf(0x0a, end - 1);
            if (lineEnd >= start) {
                end = lineEnd + 1;
            }
            while (end > start + 1 && (bytes[end] & 0xc0) === 0x80) {
                end--;
            }
        }
        found.push(bytes.subarray(start, end).toString('utf8'));
        start = end;
    }

    return found;
}

const tool = {
    name: TOOL,
    description: `Returns one part of the file that holds the whole diff under review. The file has ${parts.length} parts: read each, from 1 to ${parts.length}.`,
    inputSchema: {
        type: 'object',
        properties: { part: { type: 'integer', minimum: 1, maximum: parts.length } },
        required: ['part'],
        additionalProperties: false,
    },
    annotations: { readOnlyHint: true },
};

// Any other argument is refused, as the schema says, so a call can never read as if it chose a file. The label is a text block of its own
// and there is no structured content, because Codex shows the model structured content in place of the text.
function called(params) {
    const given = params?.arguments;
    const named = given !== null && typeof given === 'object' ? Object.keys(given) : [];
    const part = named.length === 1 && named[0] === 'part' ? given.part : undefined;
    if (params?.name !== TOOL || !Number.isInteger(part) || part < 1 || part > parts.length) {
        return { content: [{ type: 'text', text: `There is no such part: ask for a part from 1 to ${parts.length}.` }], isError: true };
    }

    return { content: [{ type: 'text', text: `Part ${part} of ${parts.length}.` }, { type: 'text', text: parts[part - 1] }] };
}

function resultOf(request) {
    switch (request.method) {
        case 'initialize':
            return { protocolVersion: request.params?.protocolVersion ?? '2025-06-18', capabilities: { tools: {} }, serverInfo: { name: 'intakt-review-diff', version: '1' } };
        case 'ping':
            return {};
        case 'tools/list':
            return { tools: [tool] };
        case 'tools/call':
            return called(request.params);
        default:
            return undefined;
    }
}

// A line that is no request, and a notification, gets no answer, because only a request with an id waits for one.
function answerTo(line) {
    let request;
    try {
        request = JSON.parse(line);
    } catch {
        return;
    }
    if (request === null || typeof request !== 'object' || !('id' in request)) {
        return;
    }
    const result = resultOf(request);
    const answer = result === undefined
        ? { jsonrpc: '2.0', id: request.id, error: { code: -32601, message: 'Method not found' } }
        : { jsonrpc: '2.0', id: request.id, result };
    process.stdout.write(`${JSON.stringify(answer)}\n`);
}

createInterface({ input: process.stdin }).on('line', answerTo);
