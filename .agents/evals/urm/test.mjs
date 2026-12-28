import test from 'node:test';
import assert from 'node:assert/strict';
import {spawnSync} from 'node:child_process';
import {mkdtempSync,writeFileSync,rmSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {fileURLToPath} from 'node:url';

const cli=(...args)=>spawnSync(process.execPath,[fileURLToPath(new URL('./bench.mjs',import.meta.url)),...args],{encoding:'utf8'});
function run(...args){
  const p=cli(...args);
  assert.equal(p.status,0,p.stderr);
  return p.stdout;
}

test('same seed reproduces blinded prompts, opposite panels cover both revisions',()=>{
  const a=JSON.parse(run('key','trial','A')), b=JSON.parse(run('key','trial','B'));
  const prompt=run('prompt','trial','A');
  assert.equal(prompt,run('prompt','trial','A'));
  for(const panel of ['A','B']){
    const text=run('prompt','trial',panel);
    assert.ok((text.match(/ur_get_valid_payment_invoices/g)||[]).length<=1);
  }
  assert.equal(new Set(a.map(x=>x.fix)).size,10);
  for(const x of a){
    assert.equal(b.find(y=>y.fix===x.fix).broken,!x.broken);
    assert.ok(!prompt.includes(x.fix)&&!prompt.includes(x.target));
  }
});

test('credit requires correct cause, abstention is not a clean review',()=>{
  const dir=mkdtempSync(join(tmpdir(),'urm-eval-'));
  try {
    const path=join(dir,'answers.json'), save=data=>writeFileSync(path,JSON.stringify(data));
    const args=['score','trial','A',path];
    const key=JSON.parse(run('key','trial','A'));
    const packet=run('prompt','trial','A').match(/packet: (\w+)/)[1];
    const answers=key.map(({id,broken})=>({id,reason:'fixture',call:broken?'defect':'clear',matches:broken,judgment:'fixture'}));
    const data={packet,answers,seconds:2};
    save(data);
    assert.equal(JSON.parse(run(...args)).accuracy,1);
    const [first,second]=answers.filter(a=>a.matches);
    first.matches=false;
    second.call='clear';
    const [third,fourth]=answers.filter(a=>!a.matches&&a.call==='clear');
    third.call='unsure';
    fourth.call='defect';
    save(data);
    const result=JSON.parse(run(...args));
    assert.equal(result.accuracy,0.6);
    assert.equal(result.recall,0.6);
    assert.equal(result.precision,0.6);
    assert.equal(result.falseClearRate,0.2);
    assert.equal(result.metrics.inputTokens,null);
    for(const change of [{packet:'other'},{answers:answers.slice(1)},{answers:answers.map(a=>({...a,id:1}))},{seconds:-1}]){
      save({...data,...change});
      assert.notEqual(cli(...args).status,0);
    }
    delete first.matches;
    save(data);
    assert.match(cli(...args).stderr,/Adjudicate/);
  } finally {rmSync(dir,{recursive:true});}
});
