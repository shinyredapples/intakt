// A scripted Codex CLI for ReviewScriptTest: it starts each stdio MCP server its --config settings name, as the real CLI does,
// with a bare environment, speaks MCP with it, makes the scripted tool calls, writes every answer to <record>/mcp.json
// and prints the calls as the CLI's own mcp_tool_call events, followed by a scripted agent message and turn.completed.
// Usage: node scripted-codex.mjs <record folder> <calls as JSON: [[tool, arguments], ...]> <the CLI's arguments...>
import { spawn } from 'node:child_process';
import { writeFileSync } from 'node:fs';
import { createInterface } from 'node:readline';

const [record, scriptedCalls, ...cliArguments] = process.argv.slice(2);
const calls = JSON.parse(scriptedCalls);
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
        print({ type: 'item.completed', item: { id: `item_${index}`, type: 'mcp_tool_call', server: name, tool, arguments: args, result: failed ? null : answer.result, error: failed ? answer.error : null, status: failed ? 'failed' : 'completed' } });
    });
}
print({ type: 'item.completed', item: { id: 'item_answer', type: 'agent_message', text: 'answered' } });
print({ type: 'turn.completed', usage: { input_tokens: 1, cached_input_tokens: 0, output_tokens: 1 } });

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
