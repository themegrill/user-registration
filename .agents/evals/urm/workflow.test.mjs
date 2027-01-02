import test from 'node:test';
import assert from 'node:assert/strict';
import {existsSync, readFileSync, readdirSync} from 'node:fs';
import {spawnSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';
import {dirname, join, resolve} from 'node:path';
import {transition} from '../../skills/urm-github-workflow/transition.mjs';

const root = fileURLToPath(new URL('../../../', import.meta.url));
const read = path => readFileSync(join(root, path), 'utf8');
const skills = '.agents/skills/';
const canonical = readdirSync(join(root, skills)).filter(n => n.startsWith('urm-'));

test('canonical names, Claude pointers and compatibility commands agree', () => {
  for (const name of [...canonical, 'ur-code-review', 'ur-codebase', 'ur-security',
    'ur-qa', 'pr-verify', 'security-hunt', 'security-test']) {
    const target = canonical.includes(name) ? name : 'urm-' + name.replace(/^ur-/, '');
    assert.ok(canonical.includes(target), target);
    for (const dir of ['.agents', '.claude']) {
      const doc = read(dir + '/skills/' + name + '/SKILL.md');
      assert.equal(doc.split(/\r?\n/)[1], 'name: ' + name);
      if (dir === '.claude' || name !== target) assert.ok(doc.includes(skills + target + '/SKILL.md'), name);
      if (name !== target) {
        assert.match(doc, /disable-model-invocation: true/);
        assert.match(read(skills + name + '/agents/openai.yaml'), /allow_implicit_invocation: false/);
      }
      assert.equal(doc.split(/\r?\n/)[2], read(skills + name + '/SKILL.md').split(/\r?\n/)[2]);
    }
  }
  for (const role of ['developer','code-reviewer','qa-engineer','ecosystem-tracer','devil-advocate']) {
    assert.equal(read('.claude/agents/urm-' + role + '.md').split(/\r?\n/)[1], 'name: urm-' + role);
  }
});

test('skill links and repository pointers resolve', () => {
  const paths = ['AGENTS.md', 'CLAUDE.md', 'SECURITY.md', '.cursor/rules/trust-boundaries.mdc'];
  for (const dir of ['.agents', '.claude']) {
    for (const file of readdirSync(join(root, dir), {recursive:true})) {
      if (file.endsWith('.md')) paths.push(join(dir, file));
    }
  }
  for (const path of paths) {
    const doc = read(path);
    for (const [link] of doc.matchAll(/\.agents\/skills\/[\w-]+\/[\w./-]*/g)) {
      assert.ok(link.startsWith(skills + 'urm-') && existsSync(join(root, link.replace(/\.$/, ''))), path + ' -> ' + link);
    }
    for (const [,link] of doc.matchAll(/\]\((\.\.?\/[^)#]+)/g)) {
      assert.ok(existsSync(resolve(root, dirname(path), link)), path + ' -> ' + link);
    }
  }
});

const revision = {url:'https://github.com/themegrill/user-registration/pull/1739',base:'a'.repeat(40), head:'b'.repeat(40)};
const delivery = {authorized:true, hold:false, targetVerified:true, currentRevision:true,
  evidenceComplete:true, checked:revision, live:{url:revision.url,baseRefOid:revision.base,headRefOid:revision.head,title:'Fix',labels:[],isDraft:false}, companions:[], ci:'passed'};
const verified = {...delivery, published:true, doNotPublish:false, approvedInChat:true};
test('a passed card moves only after a yes in chat', () => {
  const pass = {...verified, status:'QA review', event:'qa:PASS'};
  assert.equal(transition(pass),'Ready To Merge');
  for (const approvedInChat of [undefined,false,'yes',1]) assert.equal(transition({...pass,approvedInChat}),null);
  // Sending a failed card back needs no extra question.
  assert.equal(transition({...pass,event:'qa:FAIL',approvedInChat:undefined}),'In progress');
});
test('issue through release readiness, review rejection and QA return', () => {
  const run = (status, event) => transition({...verified, status, event});
  const dev = run('intake', 'developer:start');
  const review = run(dev, 'developer:verified');
  const qa = run(review, 'review:APPROVE FOR QA');
  assert.deepEqual([dev,review,qa,run(qa,'qa:PASS')], ['In progress','Code Review','QA review','Ready To Merge']);
  assert.equal(run(review,'review:CHANGES REQUESTED'),dev);
  assert.equal(run(qa,'qa:FAIL'),dev);
  assert.equal(run(review,'review:BLOCKED'),null);
  assert.equal(run(qa,'qa:INCOMPLETE'),null);
  assert.equal(run(review,'qa:PASS'),null);
  assert.equal(run('Ready To Merge','developer:start'),null);
});

test('no transition on missing proof, holds, read-only requests, stale or ambiguous inputs', () => {
  const input = {...delivery, status:'In progress', event:'developer:verified'};
  for (const key of Object.keys(delivery)) {
    assert.equal(transition({...input,[key]:undefined}),null);
    assert.equal(transition({...input,[key]:!verified[key]}),null);
  }
  const cli = input => spawnSync(process.execPath,[join(root,skills,'urm-github-workflow/transition.mjs')],{input,encoding:'utf8'});
  const good = cli(JSON.stringify(input));
  assert.equal(good.status,0);
  assert.equal(good.stdout.trim(),'Code Review');
  assert.equal(cli('{}').status,1);
  assert.equal(cli('{').status,2);
});

test('forward transitions require the exact tested base and head, ready PR and applicable CI', () => {
  for (const [status,event] of [['In progress','developer:verified'],['Code Review','review:APPROVE FOR QA'],['QA review','qa:PASS']]) {
    const input = {...verified,status,event};
    for (const key of ['base','head']) {
      assert.equal(transition({...input,live:{...input.live,[key+'RefOid']:'c'.repeat(40)}}),null);
      const invalid = {...revision,[key]:'abc'};
      assert.equal(transition({...input,checked:invalid,live:{...input.live,[key+'RefOid']:'abc'}}),null);
    }
    for (const ci of ['pending','failed','skipped',null]) assert.equal(transition({...input,ci}),null);
    assert.equal(transition({...input,live:{...input.live,isDraft:true}}),null);
    assert.ok(transition({...input,ci:'not-required'}));
  }
});

test('publication is required for reviews and QA, even on rejection', () => {
  for (const [status,event] of [['Code Review','review:APPROVE FOR QA'],['Code Review','review:CHANGES REQUESTED'],['QA review','qa:PASS'],['QA review','qa:FAIL']]) {
    assert.equal(transition({...delivery,status,event,doNotPublish:false}),null);
  }
  assert.equal(transition({...verified,status:'QA review',event:'qa:FAIL',ci:'failed'}),'In progress');
  assert.equal(transition({authorized:true,hold:false,targetVerified:true,currentRevision:true,
    status:'intake',event:'developer:start'}),'In progress');
});

test('live holds, identity, companion drift, empty ranges and private QA block handoff', () => {
  const input={...verified,status:'  QA REVIEW ',event:'qa:PASS'};
  assert.equal(transition(input),'Ready To Merge');
  for (const changes of [{title:'[WIP] Feature'}, {labels:[{name:'on-hold'}]}, {title:'DNM'},
    {labels:null}, {url:revision.url+'0'}]) {
    assert.equal(transition({...input,live:{...input.live,...changes}}),null);
  }
  assert.equal(transition({...input,checked:{...revision,base:revision.head},live:{...input.live,baseRefOid:revision.head}}),null);
  const url=revision.url+'1';
  const companion={checked:{...revision,url},live:{...input.live,url},ci:'passed'};
  assert.equal(transition({...input,companions:[companion]}),'Ready To Merge');
  for (const bad of [null, input, {...companion,ci:'pending'}, {...companion,live:{...companion.live,headRefOid:'f'.repeat(40)}}])
    assert.equal(transition({...input,companions:[bad]}),null);
  for (const doNotPublish of [true,undefined])
    assert.equal(transition({...input,event:'qa:FAIL',doNotPublish}),null);
});

test('round marker supplements the stable QA assignment marker', () => {
  const qa = skills + 'urm-qa/';
  assert.match(read(qa+'templates/qa-report.md'),/<!-- ur-qa-report: [^\n]+ -->\r?\n<!-- urm-qa-round: [^\n]+ -->/);
  assert.match(read(qa+'references/modes-and-github.md'),/Post a new report on the parent for every QA round/);
});

test('trust-boundary path lists agree across clients', () => {
  const globs = path => read(path).match(/^globs: "(.+)"\r?$/m)[1].split(/,\s*/).map(g=>g.replace(/^\*\*\//,'')).sort();
  const paths = [...read('.claude/rules/trust-boundaries.md').matchAll(/^  - "(.+)"\r?$/gm)].map(m=>m[1]).sort();
  assert.ok(paths.length);
  for (const path of ['.agents/rules/trust-boundaries.md','.cursor/rules/trust-boundaries.mdc'])
    assert.deepEqual(globs(path),paths);
});

test('payment vocabulary is distinct from merge holds',()=>{
  const apply=(title,labels=[])=>transition({...delivery,status:'In progress',event:'developer:verified',
    live:{...delivery.live,title,labels}});
  for (const title of ['Fix - Hold membership expiry while Stripe retries failed renewal',
    'Fix WooCommerce on-hold order membership activation','Hold expiry while collecting'])
    assert.equal(apply(title),'Code Review',title);
  for (const title of ['[HOLD] Fix checkout','HOLD: Fix checkout','ON HOLD - Checkout',
    'Fix checkout [on-hold]','(HOLD) Fix checkout','Fix checkout (ON HOLD)','Fix checkout - HOLD','WIP Checkout','DNM','Checkout (do not merge)',"Don't merge yet"])
    assert.equal(apply(title),null,title);
  assert.equal(apply('Fix checkout',[{name:'On hold'}]),null);
});
