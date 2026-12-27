// Stands in for the vendor's API in the login gateway's tests: it records every request it gets as one line of JSON and prints its port once it listens.
import { appendFileSync, existsSync, readFileSync } from 'node:fs';
import { createServer } from 'node:http';

const [file, refusalsFile] = process.argv.slice(2);
let answerOlder;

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
        // Read before the request is recorded, because a test changes the refusals once it sees the record.
        const refusal = refusals()[request.headers.authorization];
        record({ method: request.method, path: request.url, headers: request.headers, body: Buffer.concat(parts).toString() });
        const { ':status': status = '429', ...headers } = refusal ?? { ':status': '200' };
        const answer = () => {
            response.writeHead(Number(status), { 'content-type': 'application/json', ...headers });
            response.end(refusal === undefined ? '{"answered":true}' : `{"type":"error","error":{"type":"dummy_error","message":"dummy ${status}"}}`);
        };
        // Decided now but sent only at a request that ends with `?release`, so a test forces the order in which answers arrive.
        if (request.url.endsWith('?older')) {
            answerOlder = answer;
            return;
        }
        if (request.url.endsWith('?release')) {
            answerOlder();
        }
        answer();
    });
}).listen(0, '127.0.0.1', function () {
    process.stdout.write(`${this.address().port}\n`);
});

// The headers of the 429 each refused authorization gets, or of the status its `:status` names, read at every request, so a test refuses an account and frees it again while the vendor runs.
function refusals() {
    return existsSync(refusalsFile) ? JSON.parse(readFileSync(refusalsFile, 'utf8')) : {};
}

function record(line) {
    appendFileSync(file, `${JSON.stringify(line)}\n`);
}
