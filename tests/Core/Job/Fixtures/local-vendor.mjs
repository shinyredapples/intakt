// Stands in for the vendor's API in the login gateway's tests: it records every request it gets as one line of JSON and prints its port once it listens.
import { appendFileSync } from 'node:fs';
import { createServer } from 'node:http';

const file = process.argv[2];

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
        response.writeHead(200, { 'content-type': 'application/json' });
        response.end('{"answered":true}');
    });
}).listen(0, '127.0.0.1', function () {
    process.stdout.write(`${this.address().port}\n`);
});

function record(line) {
    appendFileSync(file, `${JSON.stringify(line)}\n`);
}
