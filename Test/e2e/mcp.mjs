// Started by mcp.sh with the tokens and the name of a throwaway container.
import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {readFileSync} from 'node:fs';

const seed = JSON.parse(readFileSync(process.argv[2], 'utf8'));
const origin = 'http://127.0.0.1:' + Number(process.env.MCP_TEST_PORT);

async function rpc(as, method, params = {}, path = '/admin') {
    const res = await fetch(origin + '/mcp' + path, {
        method: 'POST', redirect: 'error', signal: AbortSignal.timeout(20000),
        headers: {'Content-Type': 'application/json', Authorization: 'Bearer ' + seed[as]},
        body: JSON.stringify({jsonrpc: '2.0', id: 1, method, params})
    });
    return res.status === 200 ? res.json() : {status: res.status};
}
async function list(as, path) {
    const {result} = await rpc(as, 'tools/list', {}, path);
    return Object.fromEntries(result.tools.filter(tool => tool.name.startsWith('foreman_')).map(tool => [tool.name, tool]));
}
async function call(as, name, args, path) {
    const {result, error, status} = await rpc(as, 'tools/call', {name, arguments: args}, path);
    if (status) return {status};
    if (error) return {error: error.message, code: error.code};
    const text = result.content[0].text;
    assert.doesNotMatch(text, /private exception message|\/var\/www/);
    return result.isError ? {error: text, code: result.structuredContent?.code} : {value: JSON.parse(text)};
}
// A failed job makes the command exit 1, which is expected here.
function cli(...args) {
    try {
        return execFileSync('docker', ['exec', '-i', '-u', 'nginx', process.argv[3], 'php', ...args], {encoding: 'utf8', stdio: ['pipe', 'pipe', 'inherit']});
    } catch (error) {
        assert.equal(error.status, 1);
        return error.stdout;
    }
}
const tick = () => cli('/var/www/app/cli', 'foreman:run');
const kanboard = code => cli('-r', `require '/var/www/app/app/common.php'; ${code}`);
const rows = table => Number(kanboard(`echo $container['db']->getConnection()->query('SELECT COUNT(*) FROM ${table}')->fetchColumn();`));
const save = values => kanboard(`$container['configModel']->save(json_decode('${JSON.stringify(values)}', true));`);

const jobs = async (args = {}) => (await call('reader', 'foreman_jobs', {action: 'list', ...args})).value;
const runs = async (args = {}) => (await call('reader', 'foreman_jobs', {action: 'runs', ...args})).value;
const runNow = (job_id, as = 'admin', path) => call(as, 'foreman_run', {action: 'run_now', job_id}, path);

// Who sees what.
const admin = await list('admin');
assert.deepEqual(Object.keys(admin).sort(), ['foreman_jobs', 'foreman_run']);
assert.deepEqual(Object.keys(await list('reader')), ['foreman_jobs']);
for (const as of ['admin', 'reader', 'user']) assert.deepEqual(await list(as, ''), {});
const sizes = Object.values(admin).map(tool => {
    const size = Buffer.byteLength(JSON.stringify(tool.inputSchema));
    assert.ok(size < 5000, tool.name + ' schema is ' + size + ' bytes');
    return tool.name + ' ' + size + ' B';
});
assert.equal(admin.foreman_jobs.title ?? admin.foreman_jobs.annotations.title, 'Foreman scheduled jobs');
console.log('PASS tools/list: admin 2, read-only 1, /mcp 0; schemas', sizes.join(', '));

// Denied calls.
assert.deepEqual(await call('user', 'foreman_jobs', {action: 'list'}), {status: 403});
assert.deepEqual(await runNow('probe.ok', 'user'), {status: 403});
assert.equal((await runNow('probe.ok', 'user', '')).error, 'unknown tool');
assert.equal((await runNow('probe.ok', 'reader')).error, 'unknown tool');
assert.equal((await call('admin', 'foreman_jobs', {action: 'runs', limit: 101})).code, -32602);
assert.equal((await call('admin', 'foreman_jobs', {action: 'runs', status: 'running'})).code, -32602);
console.log('PASS denied: a normal user, a read-only run_now, and arguments outside the schema');

// Before any tick.
const fresh = await jobs();
assert.deepEqual(fresh.jobs.map(job => [job.id, job.enabled, job.next_due_at]),
    [['core.cronjob', false, null], ['foreman.prune', true, null], ['probe.ok', true, null], ['probe.fail', true, null]]);
assert.deepEqual([fresh.runner, fresh.cron_last_seen_at, (await runs()).runs], ['page_visit', null, []]);
save({foreman_visit_mode: 'never'});
assert.equal((await jobs()).runner, 'none');
assert.equal(rows('foreman_state'), 0);
const refused = await runNow('probe.ok');
assert.equal(refused.code, -32602);
assert.match(refused.error, /php cli foreman:run/);
for (const [id, message] of [['nope', /Unknown job/], ['core.cronjob', /switched off/]]) assert.match((await runNow(id)).error, message);
console.log('PASS before cron: list and runs store nothing, and run_now says', JSON.stringify(refused.error));

// Cron.
tick();
const before = await jobs();
assert.deepEqual([before.runner, before.failing], ['cron', 1]);
const failed = (await runs({status: 'failed'})).runs;
assert.deepEqual(failed.map(run => [run.job_id, run.trigger, run.error_class]), [['probe.fail', 'cli', 'RuntimeException']]);
const asked = (await runNow('probe.ok')).value;
const first = (await runs({job_id: 'probe.ok'})).runs[0].id;
assert.deepEqual(asked, {state: 'queued', runner: 'cron', last_run_id: first});
assert.deepEqual((await runNow('probe.ok')).value, asked);
assert.equal((await runs({job_id: 'probe.ok'})).runs[0].id, first);
assert.match(tick(), /^probe\.ok: done — got cli\n$/);
assert.equal(tick(), '');
const done = (await runs({job_id: 'probe.ok'})).runs;
assert.equal(done.length, 2);
assert.ok(done[0].id > asked.last_run_id && done[0].status === 'done');
console.log('PASS cron: two requests, one run', JSON.stringify(done[0]));

const page = await runs({limit: 1});
assert.equal((await runs({limit: 1, before_id: page.next_before_id})).runs.length, 1);
assert.equal((await jobs({limit: 3})).next_offset, 3);

// A person's browser: the Jobs pages still work, the button sends the trigger manual, and a visit runs a queued job.
let cookie = '';
async function web(path, form) {
    const res = await fetch(origin + path, {
        redirect: 'manual', signal: AbortSignal.timeout(20000), headers: {Cookie: cookie},
        ...(form && {method: 'POST', body: new URLSearchParams(form)})
    });
    for (const set of res.headers.getSetCookie()) cookie = set.split(';')[0];
    return {status: res.status, html: await res.text()};
}
const csrf = ({html}) => html.match(/name="csrf_token" value="([^"]+)"/)[1];
const login = await web('/?controller=AuthController&action=login');
await web('/?controller=AuthController&action=check', {csrf_token: csrf(login), username: 'admin', password: 'admin'});
const index = await web('/?controller=JobsController&action=index&plugin=Foreman');
assert.match(index.html, /Failing probe/);
const sent = await web('/?controller=JobsController&action=run&plugin=Foreman', {csrf_token: csrf(index), job_id: 'probe.ok'});
assert.equal(sent.status, 303);
assert.deepEqual((({trigger, summary}) => [trigger, summary])((await runs({job_id: 'probe.ok'})).runs[0]), ['manual', 'got manual']);
assert.match((await web('/?controller=JobsController&action=runs&plugin=Foreman&job_id=probe.ok')).html, /got manual/);

save({foreman_visit_mode: 'always', foreman_cli_last_seen: '1'});
const visit = (await runNow('probe.ok')).value;
assert.deepEqual([visit.state, visit.runner], ['queued', 'page_visit']);
assert.equal((await web('/?controller=DashboardController&action=show')).status, 200);
let latest;
for (const end = Date.now() + 10000; Date.now() < end; await new Promise(resolve => setTimeout(resolve, 100))) {
    latest = (await runs({job_id: 'probe.ok'})).runs[0];
    if (latest.id > visit.last_run_id && latest.finished_at) break;
}
assert.ok(latest.id > visit.last_run_id);
assert.equal(latest.summary, 'got web');
console.log('PASS browser: the Run now button sends manual, and a page visit ran the queued job as web');
