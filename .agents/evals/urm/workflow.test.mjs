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
      if (name !== target) assert.match(doc, /disable-model-invocation: true/);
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

const verified = {authorized:true, hold:false, targetVerified:true, currentRevision:true, evidenceComplete:true};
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
  const input = {...verified, status:'In progress', event:'developer:verified'};
  for (const key of Object.keys(verified)) {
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

test('round marker supplements the stable QA assignment marker', () => {
  const qa = skills + 'urm-qa/';
  assert.match(read(qa+'templates/qa-report.md'),/<!-- ur-qa-report: [^\n]+ -->\r?\n<!-- urm-qa-round: [^\n]+ -->/);
  assert.match(read(qa+'references/modes-and-github.md'),/Post a new report on the parent for every QA round/);
});
