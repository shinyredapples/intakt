// Signs the requests of one job's CLI in to the vendor, so the account's login never enters the container the model's commands run in.
// Usage: login-gateway.mjs <port> <vendor origin>, with the job's pass on the first line of standard input, the login on the second and, for a ChatGPT login of Codex, its account id on the third.
import { createHash, timingSafeEqual } from 'node:crypto';
import { createServer } from 'node:http';
import * as http from 'node:http';
import * as https from 'node:https';

// Between the CLI and this gateway only (RFC 9110, 7.6.1), so each side of it gets its own.
const PER_CONNECTION = ['connection', 'keep-alive', 'proxy-authenticate', 'proxy-authorization', 'proxy-connection', 'te', 'trailer', 'transfer-encoding', 'upgrade'];
// Limits and rejections together. Each writes at most two lines, so a job cannot push Squid's refusals out of the lines the orchestrator reads; a limit past them only costs the job its hand-off, and a rejection its report.
// The other way round it can: enough refused requests after such a line push it out, which hides the job's own limit or rejection and never makes one up.
const MOST_NOTICES = 20;
// Because a delay counts from each answer, so the same limit names an end a little later at every retry.
const LATER_END_SECONDS = 60;
let notices = 0;
// Kept between answers, because a CLI that retries gets the same refusal over and over and only a change is worth one of the notices.
let standing = null;
let limitedUntil = null;
// Counted also where no line is written, because a repeated refusal is as much a reason to doubt an older request's answer as the first.
let refusals = 0;

const [port, origin] = process.argv.slice(2);
const vendor = new URL(origin);
const client = vendor.protocol === 'https:' ? https : http;
const [pass, login, account = ''] = await linesOfInput();
if (!isHeaderText(pass) || !isHeaderText(login) || (account !== '' && !isHeaderText(account))) {
    process.stderr.write('login gateway: no usable pass and login were given\n');
    process.exit(1);
}
const expected = digest(`Bearer ${pass}`);
// An account id marks a ChatGPT login, whose vendor takes other requests than Anthropic's.
const codex = account !== '';
// All a session of the CLI asks for, the request that spends the account first, because the commands the model runs can send requests here too, and the login would open the rest of the account to them.
const OPERATIONS = codex ? ['POST /backend-api/codex/responses'] : ['POST /v1/messages', 'POST /v1/messages/count_tokens'];
// Who a request is for is the gateway's to say, so for Codex the job names no account, organization or project of its own and sends no cookie.
const IDENTITY_OF_THE_JOB = codex ? ['chatgpt-account-id', 'cookie', 'openai-organization', 'openai-project'] : [];
// The gateway sets the login and the host itself, a key of the job's would compete with the login, and Node has already answered an expect.
const NEVER_FROM_THE_JOB = [...PER_CONNECTION, 'authorization', 'x-api-key', 'host', 'expect', ...IDENTITY_OF_THE_JOB];

const server = createServer(answer);
// Besides this line only the bounded lines about the account below: the job decides how many requests come and what they hold, and Squid's refusals are read from the same log.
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
    if (!OPERATIONS.includes(operationOf(request))) {
        refuse(response, 403, 'the gateway does not forward this operation');
        return;
    }
    forward(request, response);
}

// The path as it was sent, never decoded or resolved, because the vendor could read another spelling differently than the gateway does.
function operationOf(request) {
    return `${request.method} ${request.url.split('?', 1)[0]}`;
}

function forward(request, response) {
    const refusalsWhenSent = refusals;
    let call;
    try {
        // Host and path apart, never one address resolved from both, because the target the job wrote could then choose the host.
        call = client.request({ protocol: vendor.protocol, hostname: vendor.hostname, port: vendor.port, method: request.method, path: request.url, headers: headersFor(request) });
    } catch {
        refuse(response, 400, 'the gateway does not forward this request');
        return;
    }
    call.on('response', (answered) => {
        noteStanding(request, answered, refusalsWhenSent);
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

// Tells the orchestrator that the vendor limits the account or rejects its login (Job\Infrastructure\EgressLog reads it), because only this process sees the vendor's real answer: what the CLI prints is the job's to forge.
// On standard output, the one stream the orchestrator reads, and only when the state changes or the vendor names a clearly later end, so a CLI that retries writes one line.
function noteStanding(request, answered, refusalsWhenSent) {
    // The spending request alone, because an answered token count would hide a limit that still stands.
    if (operationOf(request) !== OPERATIONS[0]) {
        return;
    }
    // Answers can overtake each other, so one to a request sent before the last refusal arrived says nothing about the account after it.
    if (refusalsWhenSent !== refusals) {
        return;
    }
    if (answered.statusCode === 429 || answered.statusCode === 401) {
        refusals++;
    }
    const end = endOfLimit(answered.headers);
    if (answered.statusCode === 429 && notices < MOST_NOTICES && (standing !== 'limited' || isLaterEnd(end))) {
        standing = 'limited';
        limitedUntil = end;
        notices++;
        process.stdout.write(`login gateway: the vendor limits the account ${end === null ? 'with no end named' : `until ${end}`}\n`);
    } else if (answered.statusCode === 401 && notices < MOST_NOTICES && standing !== 'rejected') {
        standing = 'rejected';
        notices++;
        process.stdout.write('login gateway: the vendor rejects the login of the account\n');
    } else if (standing !== null && (answered.statusCode < 300 || answered.statusCode === (standing === 'limited' ? 401 : 429))) {
        // The other refusal comes here only once no notice is left. It still ends the old state, because the orchestrator would else act on one the vendor has since replaced.
        standing = null;
        process.stdout.write('login gateway: the vendor answers the account again\n');
    }
}

// An end after none counts too, because without one the account would only pause for the default time.
function isLaterEnd(end) {
    return end !== null && (limitedUntil === null || end > limitedUntil + LATER_END_SECONDS);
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
    const headers = { ...without(request.headers, NEVER_FROM_THE_JOB), host: vendor.host, authorization: `Bearer ${login}`, ...(codex ? { 'chatgpt-account-id': account } : {}) };

    // Named again for a body without a length, because Node frames such a body by itself only for some methods.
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
