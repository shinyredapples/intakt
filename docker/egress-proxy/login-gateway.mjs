// Signs the requests of one job's CLI in to the vendor, so the account's login never enters the container the model's commands run in.
// Usage: login-gateway.mjs <port> <vendor origin>, with the job's pass on the first line of standard input and the login on the second.
import { createHash, timingSafeEqual } from 'node:crypto';
import { createServer } from 'node:http';
import * as http from 'node:http';
import * as https from 'node:https';

// Between the CLI and this gateway only (RFC 9110, 7.6.1), so each side of it gets its own.
const PER_CONNECTION = ['connection', 'keep-alive', 'proxy-authenticate', 'proxy-authorization', 'proxy-connection', 'te', 'trailer', 'transfer-encoding', 'upgrade'];
// The gateway sets the login and the host itself, a key of the job's would compete with the login, and Node has already answered an expect.
const NEVER_FROM_THE_JOB = [...PER_CONNECTION, 'authorization', 'x-api-key', 'host', 'expect'];
// Each writes at most two lines, so a job cannot push Squid's refusals out of the lines the orchestrator reads; a limit past them only costs the job its hand-off.
const MOST_LIMITS = 20;
let limits = 0;
let limited = false;

const [port, origin] = process.argv.slice(2);
const vendor = new URL(origin);
const client = vendor.protocol === 'https:' ? https : http;
const [pass, login] = await linesOfInput();
if (!isHeaderText(pass) || !isHeaderText(login)) {
    process.stderr.write('login gateway: no usable pass and login were given\n');
    process.exit(1);
}
const expected = digest(`Bearer ${pass}`);

const server = createServer(answer);
// Besides this line only the bounded limit lines below: the job decides how many requests come and what they hold, and Squid's refusals are read from the same log.
server.listen(Number(port), () => process.stderr.write(`login gateway: listens on port ${server.address().port}\n`));

// Read to the end, so whatever held the login to write it here is gone before the gateway serves its first request.
async function linesOfInput() {
    const parts = [];
    for await (const part of process.stdin) {
        parts.push(part);
    }

    return Buffer.concat(parts).toString('latin1').split('\n');
}

// Checked at the start, because Node refuses any other text in a header with an error at every request.
function isHeaderText(value) {
    return typeof value === 'string' && /^[\x21-\x7e](?:[\x20-\x7e]*[\x21-\x7e])?$/.test(value);
}

function digest(value) {
    return createHash('sha256').update(value).digest();
}

function answer(request, response) {
    // Compared as digests, which have one length, so the time taken tells nothing about the pass.
    if (!timingSafeEqual(digest(request.headers.authorization ?? ''), expected)) {
        refuse(response, 401, 'the request does not carry the pass of this job');
        return;
    }
    // TRACE would echo the login back to the job, and a target that is no path would name another host.
    if (request.method === 'TRACE' || !request.url.startsWith('/')) {
        refuse(response, 400, 'the gateway does not forward this request');
        return;
    }
    forward(request, response);
}

function forward(request, response) {
    let call;
    try {
        // Host and path apart, never one address resolved from both, because a path such as //other.example would then choose the host.
        call = client.request({ protocol: vendor.protocol, hostname: vendor.hostname, port: vendor.port, method: request.method, path: request.url, headers: headersFor(request) });
    } catch {
        refuse(response, 400, 'the gateway does not forward this request');
        return;
    }
    call.on('response', (answered) => {
        noteLimit(request, answered);
        response.writeHead(answered.statusCode, answered.statusMessage, without(answered.headers, PER_CONNECTION));
        // At once, because the CLI shows an answer as it grows and counts a silent connection as a stalled one.
        response.flushHeaders();
        answered.on('error', () => response.destroy());
        answered.pipe(response);
    });
    call.on('error', () => (response.headersSent ? response.destroy() : refuse(response, 502, 'the vendor cannot be reached')));
    // A request the CLI gave up ends at the vendor too, so it spends nothing more of the account.
    response.on('close', () => call.destroy());
    request.pipe(call);
}

// Tells the orchestrator that the vendor limits the account (Job\Infrastructure\EgressLog reads it), because only this process sees the vendor's real answer: what the CLI prints is the job's to forge.
// On standard output, the one stream the orchestrator reads, and only when the state changes, so a CLI that retries writes one line.
function noteLimit(request, answered) {
    // Messages alone, because only they spend the account, and any other answer would hide a limit that still stands.
    if (request.method !== 'POST' || request.url.split('?', 1)[0] !== '/v1/messages') {
        return;
    }
    if (answered.statusCode === 429 && !limited && limits < MOST_LIMITS) {
        limited = true;
        limits++;
        const end = endOfLimit(answered.headers);
        process.stdout.write(`login gateway: the vendor limits the account ${end === null ? 'with no end named' : `until ${end}`}\n`);
    } else if (limited && answered.statusCode < 300) {
        limited = false;
        process.stdout.write('login gateway: the vendor answers the account again\n');
    }
}

// In seconds since 1970, because the orchestrator reads the line only once the job has ended; numbers alone, so no other text of the vendor reaches the log.
function endOfLimit(headers) {
    if (/^\d{1,9}$/.test(headers['retry-after'] ?? '')) {
        return Math.ceil(Date.now() / 1000) + Number(headers['retry-after']);
    }
    const reset = headers['anthropic-ratelimit-unified-reset'] ?? '';

    return /^\d{1,10}$/.test(reset) ? Number(reset) : null;
}

function headersFor(request) {
    const headers = { ...without(request.headers, NEVER_FROM_THE_JOB), host: vendor.host, authorization: `Bearer ${login}` };

    // Named again for a body without a length, because Node would send the body of a GET unframed otherwise.
    return 'transfer-encoding' in request.headers ? { ...headers, 'transfer-encoding': 'chunked' } : headers;
}

function without(headers, names) {
    return Object.fromEntries(Object.entries(headers).filter(([name]) => !names.includes(name)));
}

// Closes the connection, because the rest of a refused request's body is not read.
function refuse(response, status, message) {
    response.writeHead(status, { 'content-type': 'application/json', connection: 'close' });
    response.end(JSON.stringify({ type: 'error', error: { type: 'intakt_login_gateway', message } }));
}
