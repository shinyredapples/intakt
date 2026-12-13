// Stands in for the Codex CLI because no test may reach a model, yet the diff reader must run for real behind the CLI's own --config settings.
// Optional files in the record folder script the rest: agent-message.txt is the answer, and cut-results holds a length every logged result text is cut to after the reader returned it.
import { spawn } from 'node:child_process';
import { existsSync, readFileSync, writeFileSync } from 'node:fs';
import { createInterface } from 'node:readline';

const [record, scriptedCalls, ...cliArguments] = process.argv.slice(2);
const calls = JSON.parse(scriptedCalls);
const message = scripted('agent-message.txt') ?? 'answered';
const cut = scripted('cut-results');
const servers = serversIn(cliArguments);
const recorded = { servers, sessions: {} };

for (const [name, server] of Object.entries(servers)) {
    recorded.sessions[name] = await sessionWith(name, server);
}
writeFileSync(`${record}/mcp.json`, JSON.stringify(recorded));
print({ type: 'thread.started', thread_id: '00000000-0000-4000-8000-000000000000' });
print({ type: 'turn.started' });
for (const [name, session] of Object.entries(recorded.sessions)) {
    session.calls.forEach((answer, index) => {
        const [tool, args] = calls[index];
        const failed = 'error' in answer;
        print({ type: 'item.completed', item: { id: `item_${index}`, type: 'mcp_tool_call', server: name, tool, arguments: args, result: failed ? null : logged(answer.result), error: failed ? answer.error : null, status: failed ? 'failed' : 'completed' } });
    });
}
print({ type: 'item.completed', item: { id: 'item_answer', type: 'agent_message', text: message } });
print({ type: 'turn.completed', usage: { input_tokens: 1, cached_input_tokens: 0, output_tokens: 1 } });

function scripted(file) {
    return existsSync(`${record}/${file}`) ? readFileSync(`${record}/${file}`, 'utf8') : null;
}

function logged(result) {
    if (cut === null) {
        return result;
    }

    return { ...result, content: result.content.map((block) => ({ ...block, text: block.text.slice(0, Number(cut)) })) };
}

function serversIn(args) {
    const found = {};
    args.forEach((argument, index) => {
        const setting = (argument === '--config' || argument === '-c') ? args[index + 1] : null;
        const match = setting?.match(/^mcp_servers\.([A-Za-z0-9_-]+)\.([a-z_]+)=(.*)$/s);
        if (match) {
            found[match[1]] = { ...found[match[1]], [match[2]]: JSON.parse(match[3]) };
        }
    });

    return found;
}

async function sessionWith(name, server) {
    const child = spawn(server.command, server.args ?? [], { env: { PATH: process.env.PATH }, stdio: ['pipe', 'pipe', 'pipe'] });
    const answers = new Map();
    const waiting = new Map();
    let errors = '';
    child.stderr.on('data', (chunk) => { errors += chunk; });
    createInterface({ input: child.stdout }).on('line', (line) => {
        const message = JSON.parse(line);
        answers.set(message.id, message);
        waiting.get(message.id)?.(message);
    });
    const ended = new Promise((resolve) => child.on('close', (code) => resolve(code)));
    const request = (id, method, params) => {
        child.stdin.write(`${JSON.stringify({ jsonrpc: '2.0', id, method, params })}\n`);

        return Promise.race([new Promise((resolve) => waiting.set(id, resolve)), ended.then(() => answers.get(id) ?? null)]);
    };

    const initialized = await request(1, 'initialize', { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'scripted-codex', version: '0' } });
    child.stdin.write(`${JSON.stringify({ jsonrpc: '2.0', method: 'notifications/initialized' })}\n`);
    const listed = await request(2, 'tools/list', {});
    const answered = [];
    for (const [index, [tool, args]] of calls.entries()) {
        answered.push(await request(10 + index, 'tools/call', { name: tool, arguments: args }));
    }
    child.stdin.end();

    return { initialized, listed, calls: answered, exit: await ended, errors };
}

function print(event) {
    process.stdout.write(`${JSON.stringify(event)}\n`);
}
