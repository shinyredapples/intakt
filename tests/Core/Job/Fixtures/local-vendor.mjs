// Stands in for the vendor's API in the login gateway's tests: it records every request it gets as one line of JSON and prints its port once it listens.
import { appendFileSync } from 'node:fs';
import { createServer } from 'node:http';

const record = process.argv[2];

createServer((request, response) => {
    const parts = [];
    request.on('data', (part) => parts.push(part));
    request.on('end', () => {
        appendFileSync(record, `${JSON.stringify({ method: request.method, path: request.url, headers: request.headers, body: Buffer.concat(parts).toString() })}\n`);
        response.writeHead(200, { 'content-type': 'application/json' });
        response.end('{"answered":true}');
    });
}).listen(0, '127.0.0.1', function () {
    process.stdout.write(`${this.address().port}\n`);
});
