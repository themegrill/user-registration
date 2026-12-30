import test from 'node:test';
import assert from 'node:assert/strict';
import {execFileSync,spawnSync} from 'node:child_process';
import {existsSync,mkdirSync,mkdtempSync,readFileSync,rmSync,writeFileSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {fileURLToPath} from 'node:url';
import {acquire,withSite} from '../../skills/urm-workspace-isolation/workspace.mjs';
import {claim,free,takeRunning} from '../../skills/urm-qa/tools/site.mjs';

const cli=fileURLToPath(new URL('../../skills/urm-workspace-isolation/workspace.mjs',import.meta.url));
const qa=fileURLToPath(new URL('../../skills/urm-qa/',import.meta.url));
function fixture(t) {
  const dir=mkdtempSync(join(tmpdir(),'urm-test-'));
  t.after(()=>rmSync(dir,{recursive:true,force:true}));
  return dir;
}

test('two branches and a detached candidate leave the original checkout untouched',t=>{
  const cwd=fixture(t);
  const git=(...args)=>execFileSync('git',args,{cwd,encoding:'utf8',windowsHide:true}).trim();
  git('init','-q');
  git('-c','user.name=Test','-c','user.email=test@example.org','-c','commit.gpgsign=false','commit','--allow-empty','-qm','base');
  const sha=git('rev-parse','HEAD');
  const start=(...args)=>spawnSync(process.execPath,[cli,'start',...args],
    {cwd,encoding:'utf8',env:{...process.env,TMP:cwd,TEMP:cwd,TMPDIR:cwd}});
  const paths=new Set();
  for (const branch of ['dev-a','dev-b',null]) {
    const result=start(sha,...(branch?[branch]:[]));
    assert.equal(result.status,0,result.stderr);
    const {path}=JSON.parse(result.stdout);
    paths.add(path);
    assert.equal(git('-C',path,'rev-parse','HEAD'),sha);
    writeFileSync(join(path,'local.txt'),branch||'qa');
  }
  assert.equal(paths.size,3);
  assert.equal(existsSync(join(cwd,'local.txt')),false);
  assert.notEqual(start(sha,'--existing','dev-a').status,0);
  assert.notEqual(start('HEAD','dev-c').status,0);
  assert.notEqual(start(sha,'-f').status,0);
});

test('concurrent workers reserve distinct sites, respect pool limits and wait for a released slot',async t=>{
  const dir=fixture(t);
  const sites=['a','b','c'].map(id=>{
    const site=join(dir,id);
    mkdirSync(join(site,'wp-content/plugins'),{recursive:true});
    writeFileSync(join(site,'wp-load.php'),'');
    claim(site);
    return {id,name:id,site,qa:true,kind:'normal'};
  });
  const options={list:()=>sites,limit:2,wait:0,take:(run,kind,pool)=>takeRunning(run,kind,pool,{a:'running',b:'running',c:'running'})};
  const [a,b]=await Promise.all([acquire(options),acquire(options)]);
  assert.notEqual(a.site,b.site);
  assert.notEqual(a.use.split('@')[1],b.use.split('@')[1]);
  await assert.rejects(acquire(options),/busy/);
  const marker=join(a.site,'wp-content/ur-qa-busy.json');
  const token=JSON.parse(readFileSync(marker)).token;
  assert.equal(free(a.site,'wrong-token').free,false);
  const pending=acquire({...options,wait:0.1});
  free(a.site,token);
  assert.equal((await pending).site,a.site);
});

test('foreground cleanup runs for success, test failure and unavailable program',async()=>{
  const released=[];
  const reserve=async()=>({use:'qa@demo',site:'demo'});
  const run=(exe,args)=>withSite(exe,args,reserve,handle=>released.push(handle));
  assert.equal(await run(process.execPath,['-e',"process.exit(process.env.URM_QA_HANDLE==='qa@demo'?0:1)"]),0);
  assert.equal(await run(process.execPath,['-e','process.exit(9)']),9);
  await assert.rejects(run('urm-nonexistent-program',[]),/ENOENT/);
  assert.deepEqual(released,Array(3).fill('qa@demo'));
});

test('formal QA report markers survive retry, rotate on retest and stay off private reports',t=>{
  const file=join(fixture(t),'ledger.json');
  const ledger=JSON.parse(readFileSync(join(qa,'templates/ledger.json'),'utf8'));
  const report=(roundId,security=false,assignmentId='URM-123')=>{
    writeFileSync(file,JSON.stringify({...ledger,mode:'formal',summary:'Saving works.',tested:'PR 1',assignmentId,roundId,security}));
    const p=spawnSync(process.execPath,[join(qa,'tools/qa.mjs'),'report',file,'build'],{encoding:'utf8'});
    if (!assignmentId || !roundId || roundId==='invalid-->') {
      assert.equal(p.status,2);
      assert.match(p.stderr,/Do not publish/);
      assert.equal(p.stdout,'');
      return [];
    }
    assert.equal(p.status,0,p.stderr);
    return p.stdout.split(/\r?\n/).slice(0,2);
  };
  const first=report('run-a');
  assert.deepEqual(first,['<!-- ur-qa-report: URM-123 -->','<!-- urm-qa-round: run-a -->']);
  assert.deepEqual(report('run-a'),first);
  assert.notDeepEqual(report('run-b'),first);
  for (const lines of [report('run-a',true),report('invalid-->'),report(''),report('run-a',false,'')]) assert.doesNotMatch(lines.join(''),/<!--/);
});

test('a broken site is reported without retrying it as contention',async()=>{
  let calls=0;
  const take=async()=>{calls++;throw Error('Every QA site is busy or unusable');};
  await assert.rejects(acquire({list:()=>[],take,wait:0.05}),/unusable/);
  assert.equal(calls,1);
});

test('foreground cancellation stops the child, releases once and removes listeners',async()=>{
  for (const [signal,status] of [['SIGINT',130],['SIGTERM',143]]) {
    const before=process.listenerCount(signal);
    const released=[];
    const done=withSite(process.execPath,['-e','setTimeout(()=>{},1000)'],
      async()=>({use:'qa@cancel',site:'test'}),handle=>released.push(handle));
    await new Promise(resolve=>setImmediate(resolve));
    process.emit(signal);
    process.emit(signal);
    assert.deepEqual(released,[]);
    assert.equal(await done,status);
    assert.deepEqual(released,['qa@cancel']);
    assert.equal(process.listenerCount(signal),before);
  }
});

test('cancellation during reservation never starts a command',async()=>{
  const released=[];
  const code=await withSite('must-not-run',[],async()=>{
    process.emit('SIGINT');
    return {use:'qa@startup',site:'test'};
  },handle=>released.push(handle));
  assert.equal(code,130);
  assert.deepEqual(released,['qa@startup']);
});
