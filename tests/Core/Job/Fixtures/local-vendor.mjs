// Stands in for the vendor's API in the login gateway's tests: it records every request it gets as one line of JSON and prints its port once it listens.
import { appendFileSync, existsSync, readFileSync } from 'node:fs';
import { createServer } from 'node:http';

const [file, limitsFile] = process.argv.slice(2);

createServer((request, response) => {
    // Never ended here, so a test sees the first part arrive alone and what becomes of a request its sender gave up.
    if (request.url.endsWith('?held')) {
        response.on('close', () => record({ gone: request.url }));
        response.write('first part');
        return;
    }
    if (request.url.endsWith('?broken')) {
        response.write('first part', () => response.destroy());
        return;
    }
    const parts = [];
    request.on('data', (part) => parts.push(part));
    request.on('end', () => {
        record({ method: request.method, path: request.url, headers: request.headers, body: Buffer.concat(parts).toString() });
        const limit = limits()[request.headers.authorization];
        response.writeHead(limit === undefined ? 200 : 429, { 'content-type': 'application/json', ...limit });
        response.end(limit === undefined ? '{"answered":true}' : '{"type":"error","error":{"type":"rate_limit_error","message":"dummy limit"}}');
    });
}).listen(0, '127.0.0.1', function () {
    process.stdout.write(`${this.address().port}\n`);
});

// The headers of the 429 each limited authorization gets, read at every request, so a test limits an account and frees it again while the vendor runs.
function limits() {
    return existsSync(limitsFile) ? JSON.parse(readFileSync(limitsFile, 'utf8')) : {};
}

function record(line) {
    appendFileSync(file, `${JSON.stringify(line)}\n`);
}
