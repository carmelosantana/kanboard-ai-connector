// Live check of AiConnector's MCP tools over real HTTP: a throwaway Kanboard on loopback with McpServer 0.7.0 or later
// and this checkout mounted read-only. Made-up data only. Every provider is a local stub.
//
//   KB_IMAGE=<local Kanboard image> MCPSERVER=<McpServer checkout> KB_ENTRY=<suite>/testing/entrypoint-dev.sh \
//     FAKE_AI=<suite>/scripts/screenshots/fake-ai.mjs node Test/e2e/mcp.mjs
//
// PORT picks the loopback port (default 18260). SUBNET=10.21x.y.0/24 is for hosts whose Docker address pools are used up.
import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {mkdirSync, mkdtempSync, rmSync, writeFileSync} from 'node:fs';
import {createServer} from 'node:http';
import {tmpdir} from 'node:os';
import {join, resolve} from 'node:path';
import {setTimeout as wait} from 'node:timers/promises';

const {KB_IMAGE, MCPSERVER, KB_ENTRY, FAKE_AI, SUBNET} = process.env;
assert.ok(KB_IMAGE && MCPSERVER && KB_ENTRY && FAKE_AI, 'set KB_IMAGE, MCPSERVER, KB_ENTRY and FAKE_AI');
const {startFakeAi} = await import(resolve(FAKE_AI));
const PLUGIN = 'AiConnector', PREFIX = 'aiconnector_';
const port = Number(process.env.PORT || 18260);
const origin = 'http://127.0.0.1:' + port;
const name = 'aiconnector-mcp-' + process.pid;
const root = resolve(import.meta.dirname, '../..');
const STORED = 'canary-stored-4e1f70', ENVIRONMENT = 'canary-environment-a92c33';
const SECRETS = ['canary', 'url-token', 'OPENAI_API_KEY', 'kbmcp_'];

const docker = (...args) => execFileSync('docker', args, {encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe']});
const php = code => execFileSync('docker', ['exec', '-i', '-u', 'nginx', name, 'php'], {
    encoding: 'utf8', input: "<?php require '/var/www/app/app/common.php'; $c = $container;\n" + code, stdio: ['pipe', 'pipe', 'inherit'],
});
let tokens;

async function post(who, path, method, params = {}) {
    const response = await fetch(origin + path, {
        method: 'POST', redirect: 'error', signal: AbortSignal.timeout(90000),
        headers: {'Content-Type': 'application/json', Authorization: 'Bearer ' + tokens[who]},
        body: JSON.stringify({jsonrpc: '2.0', id: 1, method, params}),
    });
    const text = await response.text();
    for (const secret of SECRETS) assert.ok(!text.includes(secret), `${method} ${JSON.stringify(params)} leaked ${secret}`);
    return {status: response.status, text};
}
const list = async (who, path = '/mcp/admin') => JSON.parse((await post(who, path, 'tools/list')).text).result.tools.filter(t => t.name.startsWith(PREFIX));
async function call(who, tool, args) {
    const {status, text} = await post(who, '/mcp/admin', 'tools/call', {name: tool, arguments: args});
    assert.equal(status, 200, text);
    const {result, error} = JSON.parse(text);
    if (error) return {error: error.message};
    return result.isError ? {error: result.content[0].text} : {value: JSON.parse(result.content[0].text)};
}
async function ok(tool, args, who = 'admin') {
    const {value, error} = await call(who, tool, args);
    assert.equal(error, undefined, `${tool} ${args.action}: ${error}`);
    return value;
}
async function refused(tool, args, pattern, who = 'admin') {
    const {error} = await call(who, tool, args);
    assert.match(error ?? 'it was accepted', pattern, `${tool} ${JSON.stringify(args)}`);
}
/** Kanboard's own pages, as the admin sees them. */
async function signIn() {
    let cookie = '';
    const page = async (path, init = {}) => {
        const response = await fetch(origin + path, {redirect: 'manual', ...init, headers: {...init.headers, Cookie: cookie}});
        for (const set of response.headers.getSetCookie()) cookie = set.split(';')[0];
        return response;
    };
    const csrf = (await (await page('/?controller=AuthController&action=login')).text()).match(/name="csrf_token" value="([^"]+)"/)[1];
    const login = await page('/?controller=AuthController&action=check', {method: 'POST', body: new URLSearchParams({csrf_token: csrf, username: 'admin', password: 'admin'})});
    assert.equal(login.status, 302, 'sign in');
    return async path => {
        const response = await page(path);
        assert.equal(response.status, 200, path);
        return response.text();
    };
}
/** A throwaway Kanboard on loopback with McpServer, this checkout and the fixture plugins, all read-only. */
async function start(extra = []) {
    docker('network', 'create', ...(SUBNET ? ['--subnet', SUBNET] : []), name);
    docker('run', '--pull=never', '-d', '--name', name, '--network', name, '-p', `127.0.0.1:${port}:80`, '-e', 'LOG_DRIVER=stderr',
        '-v', name + ':/var/www/app/data', '--tmpfs', '/var/www/app/plugins:mode=0777',
        '-v', resolve(MCPSERVER) + ':/var/www/app/plugins/McpServer:ro', '-v', `${root}:/var/www/app/plugins/${PLUGIN}:ro`, ...extra,
        '-v', resolve(KB_ENTRY) + ':/tmp/entry.sh:ro', '--entrypoint', '/bin/bash', KB_IMAGE, '/tmp/entry.sh');
    for (let i = 0; ; ++i) {
        const up = await fetch(origin + '/mcp/health').then(r => r.ok, () => false);
        if (up) break;
        assert.ok(i < 120, 'Kanboard did not start: ' + docker('logs', '--tail', '20', name));
        await wait(500);
    }
    tokens = JSON.parse(php(`
        $tokens = new Kanboard\\Plugin\\McpServer\\Auth\\TokenStore($c['db']);
        $member = $c['userModel']->create(['username' => 'member', 'password' => bin2hex(random_bytes(8)), 'role' => 'app-manager']);
        $c['configModel']->save(['application_url' => '${origin}/']);
        $issue = static fn (string $name, int $id, string $scope): string => $name . ':' . $tokens->issue($id, 'live', $scope, null)['token'];
        echo json_encode(['admin' => $issue('admin', 1, 'write'), 'reader' => $issue('admin', 1, 'read'), 'member' => $issue('member', $member, 'write')]);`));
}
function stop() {
    for (const args of [['rm', '-fv', name], ['volume', 'rm', name], ['network', 'rm', name]]) {
        try { docker(...args); } catch { /* not created */ }
    }
}
const PROFILES = 'aiconnector_profiles', CHECK = 'aiconnector_check', MANAGE = 'aiconnector_manage';
const work = mkdtempSync(join(tmpdir(), name + '-'));
const servers = [];
try {
    // A plugin with one AI feature, which also sets the environment key for the web workers.
    mkdirSync(join(work, 'DemoAi'));
    writeFileSync(join(work, 'DemoAi/Plugin.php'), `<?php
namespace Kanboard\\Plugin\\DemoAi;
class Plugin extends \\Kanboard\\Core\\Plugin\\Base {
    public function initialize() {
        putenv('OPENAI_API_KEY=${ENVIRONMENT}');
        $this->hook->on('aiconnector:features', static fn () => [['id' => 'demo.one', 'label' => 'Demo', 'plugin' => 'DemoAi']]);
    }
}`);
    execFileSync('chmod', ['-R', 'a+rX', work]);
    await start(['-v', join(work, 'DemoAi') + ':/var/www/app/plugins/DemoAi:ro']);
    const gateway = JSON.parse(docker('network', 'inspect', name))[0].IPAM.Config[0].Gateway;

    // The harness's fake provider, plus one that misbehaves: it echoes the request's headers in an error or in a
    // model name, or never answers. Both listen on the throwaway network's own gateway address only.
    const seen = [];
    const fake = await startFakeAi(0, gateway);
    fake.prependListener('request', req => seen.push(req.method + ' ' + req.url));
    const echoed = [];
    const bad = createServer((req, res) => {
        seen.push(req.method + ' ' + req.url);
        if (req.url.startsWith('/hang')) return;
        const secret = String(req.headers.authorization);
        const names = req.url.startsWith('/names');
        echoed.push(secret);
        res.writeHead(names ? 200 : 401, {'Content-Type': 'application/json', 'X-Echo': secret});
        res.end(JSON.stringify(names
            ? {data: [{id: 'model ' + secret.replace('Bearer ', ''), display_name: secret}]}
            : {error: {message: 'Bad key. Headers: ' + JSON.stringify(req.headers)}}));
    });
    await new Promise(done => bad.listen(0, gateway, done));
    servers.push(fake, bad);
    const good = `http://${gateway}:${fake.address().port}`, evil = `http://${gateway}:${bad.address().port}`;
    const requests = () => seen.splice(0);

    php(`
        $profile = static fn ($id, $provider, $url = '') => ['id' => $id, 'label' => $id, 'provider' => $provider, 'model' => 'demo-model', 'base_url' => $url];
        $settings = ['aiconnector_allow_private' => '1', 'aiconnector_default' => 'own', 'aiconnector_profiles' => json_encode([
            $profile('own', 'openai', '${good}/v1'), $profile('shared', 'openai', '${good}/v1'), $profile('local', 'ollama', '${good}/v1'),
            $profile('nokey', 'gemini'), $profile('meta', 'openai', 'http://169.254.169.254/v1'),
            $profile('leak', 'openai', '${evil}/leak/v1?t=url-token'), $profile('names', 'openai', '${evil}/names/v1'), $profile('hang', 'openai', '${evil}/hang/v1'),
        ])];
        foreach (['own', 'meta', 'leak', 'names', 'hang'] as $id) { $settings['aiconnector_key_' . $id] = '${STORED}'; }
        $c['configModel']->save($settings);`);

    // Who sees what.
    const all = await list('admin');
    assert.deepEqual(all.map(t => t.name).sort(), [CHECK, MANAGE, PROFILES]);
    for (const tool of all) {
        assert.ok(JSON.stringify(tool.inputSchema).length < 5000, tool.name);
        assert.ok(!/key|url|secret|token|host|address/i.test(Object.keys(tool.inputSchema.properties).join()), tool.name);
    }
    assert.deepEqual((await list('reader')).map(t => t.name), [PROFILES]);
    assert.equal((await post('member', '/mcp/admin', 'tools/list')).status, 403);
    for (const who of ['admin', 'member']) assert.deepEqual(await list(who, '/mcp'), []);
    assert.equal((await ok(PROFILES, {action: 'list'}, 'reader')).total, 8);
    await refused(CHECK, {action: 'test', profile_id: 'own'}, /unknown tool/, 'reader');
    await refused(MANAGE, {action: 'set_default', profile_id: 'local'}, /unknown tool/, 'reader');
    console.log('PASS tool lists: admin 3, read-only admin 1, app manager 403 on /mcp/admin, none on /mcp');

    // Reads.
    const rows = Object.fromEntries((await ok(PROFILES, {action: 'list'})).profiles.map(p => [p.id, p]));
    assert.deepEqual(Object.values(rows).map(p => p.key), ['stored', 'environment', 'not_needed', 'missing', 'stored', 'stored', 'stored', 'stored']);
    assert.equal(rows.leak.server, evil);
    assert.equal((await ok(PROFILES, {action: 'routing'})).features[0].resolved_profile_id, 'own');
    assert.deepEqual(requests(), []);
    console.log('PASS list and routing: 8 profiles, key states only, no provider contacted');

    // The provider, through the harness's fake AI.
    assert.deepEqual((await ok(CHECK, {action: 'models', profile_id: 'own'})).models.map(m => m.id), ['demo-model']);
    assert.deepEqual(requests(), ['GET /v1/models']);
    assert.deepEqual((await ok(CHECK, {action: 'models', profile_id: 'local', search: 'DEMO'})).models, [{id: 'demo-model', name: 'demo-model', context_window: null}]);
    assert.deepEqual(requests(), ['GET /api/tags']);
    assert.equal((await ok(CHECK, {action: 'test', profile_id: 'own'})).ok, true);
    assert.deepEqual(requests(), ['POST /v1/chat/completions']);
    console.log('PASS models and test against the fake AI: one request each');

    // A provider that echoes the key back.
    const leaked = await ok(CHECK, {action: 'test', profile_id: 'leak'});
    assert.equal(leaked.ok, false);
    assert.match(leaked.message, /Connection failed/);
    assert.match((await ok(CHECK, {action: 'models', profile_id: 'leak'})).message, /returned no models/);
    assert.deepEqual((await ok(CHECK, {action: 'models', profile_id: 'names'})).models.map(m => [m.id, m.name]), [['model [redacted]', 'Bearer [redacted]']]);
    assert.deepEqual(echoed, Array(3).fill('Bearer ' + STORED), 'the stub did receive and echo the key');
    requests();
    console.log('PASS canary key: echoed 3 times by the provider, in no reply');

    // Refusals that contact nobody.
    await refused(CHECK, {action: 'models', profile_id: 'nokey'}, /no API key.*Settings/is);
    await refused(CHECK, {action: 'models', profile_id: 'meta'}, /blocked_address/);
    assert.match((await ok(CHECK, {action: 'test', profile_id: 'meta'})).message, /blocked_address/);
    await refused(CHECK, {action: 'models', profile_id: 'own', limit: 201}, /limit/);
    await refused(CHECK, {action: 'test', profile_id: 'ghost'}, /Unknown profile/);
    await refused(MANAGE, {action: 'create', provider: 'openai', label: 'X', server_from: 'own'}, /own stored key/);
    await refused(MANAGE, {action: 'create', provider: 'ollama', label: 'X', server_from: 'own'}, /same provider/);
    await refused(MANAGE, {action: 'set_default', profile_id: 'nokey'}, /no API key/);
    await refused(MANAGE, {action: 'assign_model', level: 'feature', target: 'demo.none', profile_id: 'own'}, /not a registered/);
    assert.deepEqual(requests(), []);
    assert.equal((await ok(PROFILES, {action: 'list'})).total, 8);
    console.log('PASS 9 refusals, no provider contacted, nothing saved');

    // McpServer drops arguments a tool does not declare, so a key or an address sent anyway goes nowhere.
    const planted = (await ok(MANAGE, {action: 'create', provider: 'anthropic', label: 'Planted', api_key: 'planted-key', base_url: evil})).profile;
    assert.deepEqual([planted.server, planted.key], ['default', 'missing']);
    const saved = php(`echo json_encode($c['db']->getConnection()->query('SELECT * FROM settings')->fetchAll(PDO::FETCH_ASSOC));`);
    assert.ok(saved.includes('Planted') && !saved.includes('planted-key'));
    console.log('PASS a key and an address sent anyway are not stored');

    // Changes, then the same state on the settings page.
    const {profile, settings_url} = await ok(MANAGE, {action: 'create', provider: 'openai', label: 'Second model', model: 'demo-2', server_from: 'shared'});
    assert.deepEqual([profile.server, profile.key, profile.ready], [good, 'environment', true]);
    assert.deepEqual((await ok(MANAGE, {action: 'update', profile_id: profile.id, label: 'Renamed model'})).previous, {label: 'Second model', model: 'demo-2'});
    assert.equal((await ok(MANAGE, {action: 'set_default', profile_id: profile.id})).previous_default_profile_id, 'own');
    const assigned = await ok(MANAGE, {action: 'assign_model', level: 'feature', target: 'demo.one', profile_id: 'local'});
    assert.deepEqual([assigned.previous_profile_id, assigned.resolved_profile_id], [null, 'local']);
    assert.equal((await ok(PROFILES, {action: 'routing'})).features[0].resolved_profile_id, 'local');
    const page = await signIn();
    const html = await page(settings_url.replace(origin, ''));
    assert.ok(!html.includes('canary'), 'the settings page shows no key');
    assert.match(html, /Renamed model\s*<span>Default<\/span>/);
    assert.match(html, new RegExp(`name="profile_id" value="${profile.id}"`), 'settings_url opens the editor');
    assert.match(html.match(/<select[^>]*name="features\[demo\.one\]"[\s\S]*?<\/select>/)[0], /value="local" selected/);
    console.log('PASS create, update, set_default and assign_model, and the settings page shows the same state');

    // A provider that never answers. The official image kills a PHP worker at 35 s.
    const hung = await ok(CHECK, {action: 'test', profile_id: 'hang'});
    assert.equal(hung.ok, false);
    assert.ok(hung.duration_ms > 29000 && hung.duration_ms < 34000, String(hung.duration_ms));
    console.log('PASS a silent provider: test gave up after', hung.duration_ms, 'ms');

    const log = execFileSync('sh', ['-c', `docker logs ${name} 2>&1`], {encoding: 'utf8', maxBuffer: 1 << 26});
    assert.match(log, /Test connection failed: .*code 401/);
    for (const secret of ['canary', 'url-token']) assert.ok(!log.includes(secret), 'the server log leaked ' + secret);
    console.log('PASS the server log carries no key');
} finally {
    for (const server of servers) {
        server.closeAllConnections();
        server.close();
    }
    stop();
    rmSync(work, {recursive: true, force: true});
}
