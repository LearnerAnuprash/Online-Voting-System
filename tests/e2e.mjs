import fs from 'node:fs';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';

const BASE = `http://localhost:${process.env.WEB_PORT}`, MAIL = `http://localhost:${process.env.MAIL_PORT}`, FX = process.env.FIXTURES;
const img = (n) => fs.readFileSync(`${FX}/${n}.jpg`);
const wpEval = (code) => execFileSync('docker', ['compose', '-p', process.env.E2E_PROJECT, 'exec', '-T', '-u', 'www-data', 'web', 'wp', 'eval', code], { encoding: 'utf8' }).trim();
let passed = 0;
const check = (name, ok, extra = '') => { assert.ok(ok, `${name} ${extra}`); passed++; console.log('ok  ', name); };

class Browser {
  jar = new Map(); nonce = '';
  async fetch(path, o = {}) {
    const r = await fetch(BASE + path, { redirect: 'manual', ...o, headers: { cookie: [...this.jar].map(([k, v]) => `${k}=${v}`).join('; '), ...o.headers } });
    for (const c of r.headers.getSetCookie()) {
      const [kv] = c.split(';'); const i = kv.indexOf('=');
      if (/expires=Thu, 01.Jan.1970/i.test(c) || /max-age=0/i.test(c)) this.jar.delete(kv.slice(0, i)); else this.jar.set(kv.slice(0, i), kv.slice(i + 1));
    }
    return r;
  }
  async api(path, body = {}, type = 'application/json') {
    const headers = { origin: BASE, 'x-matdan': '1' };
    if (this.nonce) headers['x-wp-nonce'] = this.nonce;
    if (type) headers['content-type'] = type;
    const r = await this.fetch('/wp-json/matdan/v1/' + path, { method: 'POST', headers, body: type === 'application/json' ? JSON.stringify(body) : body });
    return { status: r.status, ...(await r.json()) };
  }
  async page(path) { const r = await this.fetch(path); const t = await r.text(); this.nonce = t.match(/"nonce":"(\w*)"/)?.[1] ?? this.nonce; return t; }
}

async function code(email) {
  for (let i = 0; i < 20; i++) {
    const l = await (await fetch(`${MAIL}/api/v1/search?query=${encodeURIComponent(`to:${email} subject:"verification code"`)}`)).json();
    if (l.messages?.length) {
      const m = await (await fetch(`${MAIL}/api/v1/message/${l.messages[0].ID}`)).json();
      await fetch(`${MAIL}/api/v1/messages`, { method: 'DELETE', headers: { 'content-type': 'application/json' }, body: JSON.stringify({ IDs: l.messages.map((x) => x.ID) }) });
      return m.Text.match(/\d{6}/)[0];
    }
    await new Promise((r) => setTimeout(r, 150));
  }
  throw new Error('no mail for ' + email);
}

async function face(b, who, purpose) {
  let s = await b.api('face/start', { purpose });
  assert.equal(s.ok, true, JSON.stringify(s));
  for (let i = 0; i < 12 && !s.done; i++) {
    s = await b.api('face/frame', img(`f_${who}_${s.step}`), 'image/jpeg');
    if (!s.ok) return s;
  }
  return s;
}

const docs = (who) => { const f = new FormData(); f.set('doc_type', 'nid'); for (const s of ['front', 'back']) f.set(s, new Blob([img(`card_${who}`)], { type: 'image/jpeg' }), s + '.jpg'); return f; };
const person = (n, dob) => ({ nid: '100-000-000-' + n, dob, email: `v${n}@example.test`, mobile: '9812345678', password: 'correct horse ' + n, consent: 1 });

async function register(p, who) {
  const b = new Browser();
  let r = await b.api('register/start', p); assert.equal(r.next, 'code', JSON.stringify(r));
  r = await b.api('register/email', { code: await code(p.email) }); assert.equal(r.next, 'documents', JSON.stringify(r));
  r = await b.api('register/documents', docs(who), null); assert.equal(r.next, 'face', JSON.stringify(r));
  r = await face(b, who); assert.equal(r.done, true, JSON.stringify(r));
  r = await b.api('register/submit'); assert.equal(r.next, 'done', JSON.stringify(r));
}

async function login(p, who) {
  const b = new Browser();
  let r = await b.api('login/start', { nid: p.nid, password: p.password }); assert.equal(r.next, 'code', JSON.stringify(r));
  r = await b.api('login/code', { code: await code(p.email) });
  if (r.next === 'face') {
    const f = await face(b, who); assert.equal(f.done, true, JSON.stringify(f));
    r = await b.api('login/face');
    if (!r.ok) return { b, r };
  }
  await b.page('/dashboard/');
  return { b, r };
}

class Admin extends Browser {
  async signin(user, pass) {
    await this.page('/wp-login.php');
    await this.fetch('/wp-login.php', { method: 'POST', body: new URLSearchParams({ log: user, pwd: pass, testcookie: '1' }) });
    return this;
  }
  async act(page, action, fields) {
    const html = await this.page(page);
    const form = html.match(new RegExp(`<form(?:(?!</form>)[\\s\\S])*?name="do" value="${action}"[\\s\\S]*?</form>`))?.[0];
    assert.ok(form, `form ${action} on ${page}`);
    const f = new URLSearchParams();
    for (const m of form.matchAll(/type="hidden"[^>]*name="([^"]+)" value="([^"]*)"/g)) f.set(m[1], m[2]);
    for (const [k, v] of Object.entries(fields)) f.set(k, v);
    const r = await this.fetch('/wp-admin/admin-post.php', { method: 'POST', body: f });
    const next = await this.page(new URL(r.headers.get('location'), BASE).href.replace(BASE, ''));
    return next.match(/<div class="notice notice-(success|error)"><p>([^<]*)/)?.slice(1) ?? [];
  }
}

const one = person(1, '1990-01-15'), two = person(2, '1985-06-20'), three = person(3, '1998-11-02');
let r, b = new Browser();

// Registration rules
r = await b.api('register/start', { ...one, dob: '1990-01-16' }); check('wrong birth date is refused by the voter roll', r.code === 'roll');
r = await b.api('register/start', { ...one, nid: '9999999999' }); check('unknown NID is refused', r.code === 'roll');
r = await b.api('register/start', { ...one, consent: 0 }); check('consent is required', r.code === 'consent');
r = await b.api('register/start', { ...one, dob: '2015-01-01' }); check('minors are refused', r.code === 'dob');
const cross = await b.fetch('/wp-json/matdan/v1/register/start', { method: 'POST', headers: { origin: 'https://evil.example', 'x-matdan': '1' } }); check('cross-origin calls are refused', cross.status === 401);
await b.api('register/start', { ...one, nid: '१०००००००४', dob: '1972-03-09' }).then((x) => check('malformed 9-digit NID is refused', x.code === 'nid'));
r = await b.api('register/start', { ...one, email: 'skip@example.test' }); check('details accepted', r.next === 'code');
r = await b.api('register/documents', docs('A'), null); check('documents cannot be sent before the e-mail code', r.code === 'order');
r = await b.api('register/submit'); check('submit cannot skip steps', r.code === 'order');
r = await b.api('register/email', { code: '000000x' }); check('wrong code is refused', r.code === 'otp_wrong');
await b.api('register/email', { code: await code('skip@example.test') });
const bad = docs('A'); bad.set('front', new Blob(['<?php echo 1;'], { type: 'image/jpeg' }), 'x.jpg');
r = await b.api('register/documents', bad, null); check('a script disguised as an image is refused', r.code === 'image');
await b.api('register/documents', docs('A'), null);
await b.api('face/start');
await b.api('face/frame', img('f_A_center'), 'image/jpeg');
let s = await b.api('face/frame', img('f_A_center'), 'image/jpeg'); check('a still photo cannot pass liveness', s.ok && !s.done && s.index === 1);
s = await b.api('face/frame', img(`f_B_${s.step}`), 'image/jpeg'); check('swapping people mid-check is refused', s.code === 'face_restart');

await Promise.all([register(one, 'A'), register(two, 'B')]); check('two voters register', true);
// Parallel sign-ups finish in any order, so look the ids up.
const idOf = (name) => wpEval(`global $wpdb; echo $wpdb->get_var("SELECT id FROM {$wpdb->prefix}matdan_voters WHERE full_name='${name}'");`);
const id1 = idOf('Demo Voter One'), id2 = idOf('Demo Voter Two');
r = await new Browser().api('register/start', { ...one, email: 'other@example.test' }); check('an NID can register once', r.code === 'nid_taken');

// Before approval
let v1 = (await login(one, 'A')).b;
check('pending voter sees the waiting status', (await v1.page('/dashboard/')).includes('Waiting for review'));
r = await v1.api('vote/1', { choices: { 1: 1, 2: 4 } }); check('pending voter cannot vote', r.code === 'blocked');
check('voter cannot open wp-admin', (await v1.fetch('/wp-admin/')).headers.get('location')?.includes('/dashboard/'));

// Officers
wpEval("wp_insert_user(['user_login'=>'rev','user_pass'=>'rev-pass-123','user_email'=>'rev@example.test','role'=>'matdan_reviewer']);");
const boss = await new Admin().signin('boss', 'boss-pass-123'), rev = await new Admin().signin('rev', 'rev-pass-123');
const detail = await rev.page(`/wp-admin/admin.php?page=matdan-voters&id=${id1}`);
check('reviewer sees document, live photo and match', detail.includes('Likely same person') && (detail.match(/<figure>/g) || []).length === 3);
const src = detail.match(/<img src="([^"]*matdan_doc[^"]*)"/)[1].replaceAll('&#038;', '&').replaceAll('&amp;', '&').replace(BASE, '');
const pic = Buffer.from(await (await rev.fetch(src)).arrayBuffer()); check('documents decrypt for the reviewer', pic[0] === 0xff && pic[1] === 0xd8);
check('documents are closed to visitors and voters', !(await (await new Browser().fetch(src)).text()).includes('JFIF') && (await v1.fetch(src)).status !== 200);
check('documents on disk are encrypted', wpEval("foreach(glob('/var/matdan-private/*') as $f){if(str_contains(file_get_contents($f),'JFIF')){echo 'plain';}} echo count(glob('/var/matdan-private/*'));").match(/^\d+$/));
check('reviewer cannot manage elections', (await rev.fetch('/wp-admin/admin.php?page=matdan-elections')).status === 403);
r = await rev.act(`/wp-admin/admin.php?page=matdan-voters&id=${id1}`, 'review', { decision: 'rejected', note: '' }); check('rejecting needs a reason', r[0] === 'error');
r = await rev.act(`/wp-admin/admin.php?page=matdan-voters&id=${id1}`, 'review', { decision: 'rejected', note: 'Photo is blurred' }); check('reviewer rejects', r[0] === 'success');
check('voter reads the reason', (await v1.page('/dashboard/')).includes('Photo is blurred'));
await v1.api('resubmit/start'); await v1.api('register/documents', docs('A'), null); await face(v1, 'A');
r = await v1.api('register/submit'); check('rejected voter resubmits', r.next === 'done', JSON.stringify(r));
for (const id of [id1, id2]) { r = await rev.act(`/wp-admin/admin.php?page=matdan-voters&id=${id}`, 'review', { decision: 'approved', note: '', constituency: 'Kathmandu-1' }); check(`voter ${id === id1 ? 'one' : 'two'} approved`, r[0] === 'success', r[1]); }

// Sign-in
r = await v1.api('vote/1', { choices: { 1: 1, 2: 4 } }); check('a session without a face match cannot vote', r.code === 'face_needed');
r = (await login(one, 'B')).r; check("someone else's face cannot sign in", r.code === 'face_mismatch');
const wl = await new Browser().fetch('/wp-login.php', { method: 'POST', body: new URLSearchParams({ log: one.email, pwd: one.password }) }); check('wp-login is closed to voters', wl.status === 200);
v1 = (await login(one, 'A')).b; check('voter signs in with NID, code and face', (await v1.page('/dashboard/')).includes('Vote now'));

// Voting
const ballot = await v1.page('/vote/?election=1'); check('ballot shows only own constituency', ballot.includes('Kathmandu-1') && !ballot.includes('Lalitpur-2'));
r = await v1.api('vote/1', { choices: { 1: 1 } }); check('incomplete ballot is refused', r.code === 'choices');
r = await v1.api('vote/1', { choices: { 1: 1, 2: 1 } }); check('candidate from another contest is refused', r.code === 'choices');
r = await v1.api('vote/1', { choices: { 1: 1, 3: 7 } }); check('other constituency is refused', r.code === 'choices');
const many = await Promise.all(Array.from({ length: 8 }, () => v1.api('vote/1', { choices: { 1: 1, 2: 4 } })));
check('8 simultaneous votes: exactly one counts', many.filter((x) => x.ok).length === 1, JSON.stringify(many.map((x) => x.code)));
const receipt = many.find((x) => x.ok).receipt;
r = await v1.api('vote/1', { choices: { 1: 2, 2: 5 } }); check('voting again is refused', !r.ok);
r = await new Browser().api('receipt', { receipt: receipt.toLowerCase() }); check('receipt is found without revealing the choice', r.ok && Object.keys(r).sort().join() === 'counted,election,message,ok,status');
const v2 = (await login(two, 'B')).b; r = await v2.api('vote/1', { choices: { 1: 1, 2: null } }); check('second voter votes, one blank', r.ok, JSON.stringify(r));
check('ballots table has no link to a voter', wpEval("global $wpdb; echo implode(',', $wpdb->get_col('DESC '.$wpdb->prefix.'matdan_ballots'));") === 'id,election_id,sealed,receipt_hash,mac');
check('sealed ballots have equal length', wpEval("global $wpdb; echo $wpdb->get_var('SELECT COUNT(DISTINCT LENGTH(sealed)) FROM '.$wpdb->prefix.'matdan_ballots');") === '1');

// Demo accounts
const demo = { nid: '2000000001', email: 'demo1@matdan.example', password: 'demo-voter-2026' };
const d = (await login(demo, 'B')).b; check('demo voter signs in with any first face and gets a ballot', (await d.page('/vote/?election=1')).includes('data-ballot'));
r = (await login(demo, 'A')).r; check('demo voter then needs that same face', r.code === 'face_mismatch');
const named = (await login({ nid: '900-0000-0001', email: 'named@matdan.example', password: 'Short@12' }, 'B')).b; check('voter added by command signs in with an 11-digit NID', (await named.page('/vote/?election=1')).includes('data-ballot'));
wpEval("update_option('matdan_settings', ['demo' => 0]);");
r = await new Browser().api('login/start', { nid: '2000000002', password: demo.password }); check('demo accounts stop working when demo mode is off', r.code === 'credentials');
wpEval("delete_option('matdan_settings');");

// Counting
check('no counting while open', !(await boss.page('/wp-admin/admin.php?page=matdan-elections&id=1')).includes('value="count"'));
wpEval("global $wpdb; $wpdb->query('UPDATE '.$wpdb->prefix.'matdan_elections SET ends_at=UTC_TIMESTAMP() - INTERVAL 1 MINUTE');");
r = await v2.api('vote/1', { choices: { 1: 1, 2: 4 } }); check('no voting after closing', r.code === 'blocked');
const E = '/wp-admin/admin.php?page=matdan-elections&id=1';
r = await boss.act(E, 'count', { passphrase: 'wrong-passphrase' }); check('wrong passphrase cannot count', r[0] === 'error');
wpEval("global $wpdb; $t=$wpdb->prefix.'matdan_ballots'; $b=$wpdb->get_row(\"SELECT * FROM $t LIMIT 1\", ARRAY_A); update_option('t_ballot',$b); $wpdb->update($t,['sealed'=>strrev($b['sealed'])],['id'=>$b['id']]);");
r = await boss.act(E, 'count', { passphrase: 'demo-passphrase-2026' }); check('an altered ballot stops the count', r[1]?.includes('altered'), r[1]);
wpEval("global $wpdb; $b=get_option('t_ballot'); $wpdb->update($wpdb->prefix.'matdan_ballots',['sealed'=>$b['sealed']],['id'=>$b['id']]); $wpdb->insert($wpdb->prefix.'matdan_participation',['election_id'=>1,'voter_id'=>99,'voted_at'=>'2026-01-01']);");
r = await boss.act(E, 'count', { passphrase: 'demo-passphrase-2026' }); check('a missing ballot stops the count', r[1]?.includes('but 2 ballots'), r[1]);
wpEval("global $wpdb; $wpdb->delete($wpdb->prefix.'matdan_participation',['voter_id'=>99]);");
r = await boss.act(E, 'count', { passphrase: 'demo-passphrase-2026' }); check('ballots are counted', r[1]?.startsWith('2 ballots'), r[1]);
check('results stay private until release', !(await b.page('/results/?election=1')).includes('ballots counted'));
await boss.act(E, 'release', {});
check('totals are right', wpEval("global $wpdb; echo implode(',', $wpdb->get_col('SELECT votes FROM '.$wpdb->prefix.'matdan_candidates ORDER BY id')).'|'.implode(',', $wpdb->get_col('SELECT blank_votes FROM '.$wpdb->prefix.'matdan_contests ORDER BY id'));") === '2,0,0,1,0,0,0,0|0,1,0');
check('results are public', (await b.page('/results/?election=1')).includes('2 ballots counted'));

// Audit and lockout
check('audit log is intact', wpEval('var_export(Matdan\\Audit::firstBroken());') === 'NULL');
wpEval("global $wpdb; $wpdb->update($wpdb->prefix.'matdan_audit',['details'=>'{}'],['id'=>5]);");
check('audit tampering is detected', wpEval('echo Matdan\\Audit::firstBroken();') === '5');
let last; for (let i = 0; i < 9; i++) last = await new Browser().api('login/start', { nid: three.nid, password: 'nope nope nope' });
check('password guessing is locked out', last.code === 'rate_limited');
console.log(`\n${passed} checks passed`);
