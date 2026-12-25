import test from 'node:test';
import assert from 'node:assert/strict';
import {gate, score, actions} from './policy.mjs';
import {audit} from './knowledge.mjs';
import {project, parseManifest} from './project-pro.mjs';
test('Free-only PR projects eligible changes and preserves Pro and excluded assets',()=>{
  const rules=parseManifest('themegrill/user-registration-pro@develop:\n    - source: assets\n      exclude: |\n        js/private.js\n    - includes\n');
  const base=new Map([['includes/form.php','old']]);
  const head=new Map([['includes/form.php','new'],['includes/extra.php','added'],['assets/js/private.js','free'],['user-registration.php','free']]);
  const pro=new Map([...base,['includes/premium.php','paid'],['assets/js/private.js','custom'],['user-registration.php','pro']]);
  const result=project(base,head,pro,rules);
  assert.deepEqual(result.applied,['includes/form.php','includes/extra.php']);
  assert.equal(result.tree.get('includes/premium.php'),'paid');
  assert.equal(result.tree.get('assets/js/private.js'),'custom');
  assert.equal(result.tree.get('user-registration.php'),'pro');
  assert.equal(pro.get('includes/form.php'),'old');
  assert.throws(()=>project(base,head,new Map([['includes/form.php','diverged']]),rules),/conflict/i);
  assert.throws(()=>project(base,new Map(),pro,rules),/deletion/i);
  assert.throws(()=>parseManifest('themegrill/user-registration-pro@develop:\n    - ../unsafe'));
});
test('knowledge stays compact without erasing long entries',()=>{
  const item={id:'form.copy',status:'verified',checked:'2026-12-25',paths:['includes/'],
    evidence:['issue #42'],testIntent:'Save and reopen the duplicate.'};
  const file=items=>JSON.stringify(items,null,2);
  const original=file([item]);
  assert.deepEqual(audit({'knowledge/regressions.json':original}),{errors:[],warnings:[]});
  const result=audit({'knowledge/regressions.json':original,'knowledge/lessons.json':file([item]),
    'knowledge/README.md':'line\n'.repeat(101),'SKILL.md':'line\n'.repeat(201)});
  assert.ok(result.errors.some(e=>e.includes('form.copy')));
  assert.equal(result.warnings.length,2);
  assert.ok(audit({'knowledge/rules.json':file([{...item,evidence:[]}])}).errors.length);
  assert.ok(audit({'knowledge/rules.json':file([{...item,log:'raw run'}])}).errors.length);
  assert.ok(audit({'knowledge/rules.json':file([{...item,paths:Array(20).fill('a')}])}).warnings.length);
});
const run = () => ({
  mode:'formal', codeReview:true, environment:'isolated WP', before:'a', after:'a',
  reviewed:true, scope:['form'], products:['Free'], sync:'unaffected', syncReason:'Free-only bootstrap',
  cases:[{id:'A',scope:['form'],product:'Free',steps:'submit',expected:'saved',required:true,
    result:'PASS',actual:'saved after reload',evidence:'shot-1',build:'a',method:'browser'}]
});
test('complete, incomplete, stale, fabricated and simulated coverage',()=>{
  assert.equal(gate(run(),'a').verdict,'PASS');
  for (const change of [{cases:[]},{reviewed:false},{after:'b'},{codeReview:false},{products:['Free','Pro']},{scope:['form','profile']},{sync:'unknown'}])
    assert.equal(gate({...run(),...change},'a').verdict,'INCOMPLETE');
  for(const change of [{evidence:''},{result:'BLOCKED'},{method:'mock',real:true},{build:'b'},{result:'N/A'},{required:false}])
    assert.equal(gate({...run(),cases:[{...run().cases[0],...change}]},'a').verdict,'INCOMPLETE');
  assert.equal(gate(run(),'b').verdict,'INCOMPLETE');
});
test('confirmed current failure beats gaps, old failure is historical',()=>{
  const r=run(); r.cases[0].result='FAIL'; r.cases[0].confirmed=true; r.products.push('Pro');
  assert.equal(gate(r,'a').verdict,'FAIL');
  assert.equal(gate(r,'b').verdict,'INCOMPLETE');
});
test('major release needs approval, fresh, upgrade and actual sync',()=>{
  const r={...run(),mode:'release',major:true,sync:'projected'};
  assert.equal(gate(r,'a').verdict,'HOLD');
  r.approvedBuild='a'; r.approval='issue-1'; r.sync='actual'; r.syncEvidence='comparison';
  r.cases[0].kind='fresh'; r.cases.push({...r.cases[0],id:'B',kind:'upgrade',from:'5.0'});
  r.previous={Free:'5.0'};
  assert.equal(gate(r,'a').verdict,'GO');
  r.sync='projected'; assert.equal(gate(r,'a').verdict,'HOLD');
});
test('private mode never publishes, duplicate findings collapse',()=>{
  const r=run(); r.findings=['regression','regression','incomplete','existing','suggestion'].map((type,i)=>({type,key:String(i),confirmed:true,build:'a'}));
  r.findings.push(r.findings[0]);
  assert.deepEqual(actions({...r,mode:'pre'},'a'),[]);
  assert.equal(actions(r,'a').filter(x=>x.action==='child').length,2);
  assert.equal(actions(r,'a').at(-1).status,'In progress');
});
test('blind benchmark counts misses and extra confirmed findings',()=>{
  const s=score(['a','b'],['a','c','a']);
  assert.deepEqual([s.hits,s.missed,s.extra],[1,1,1]);
});
const old={id:'OLD-1',required:false,result:'FAIL',confirmed:true,reason:'fails on base too',finding:'OLD'};
const row=over=>({...run().cases[0],...over});
test('an unrelated existing bug or suggestion does not fail the assignment',()=>{
  for(const type of ['existing','suggestion']){
    const r=run(); r.cases.push(row(old)); r.findings=[{type,key:'OLD',confirmed:true,build:'a'}];
    assert.equal(gate(r,'a').verdict,'PASS');
    assert.deepEqual(actions(r,'a').map(x=>x.action),['independent','parent-report','project']);
  }
});
test('a non-blocking label never hides a blocking failure',()=>{
  for(const [over,findings] of [[{required:true},[{type:'existing',key:'OLD',confirmed:true,build:'a'}]],[{},[]],[{},[{type:'regression',key:'OLD',confirmed:true,build:'a'}]],[{},[{type:'existing',key:'OLD',confirmed:false,build:'a'}]]]){
    const r=run(); r.cases.push(row({...old,...over})); r.findings=findings;
    assert.notEqual(gate(r,'a').verdict,'PASS');
  }
});
test('a retest keeps the old failed row as history',()=>{
  const r=run(); r.cases.push(row({id:'A-old',result:'FAIL',confirmed:true,build:'old',supersededBy:'A'}));
  assert.equal(gate(r,'a').verdict,'PASS');
  for(const over of [{supersededBy:'missing'},{supersededBy:undefined},{supersededBy:'A-old'},{build:'a'},{scope:['other']},{product:'Pro'}]){
    const s=run(); s.cases.push(row({id:'A-old',result:'FAIL',confirmed:true,build:'old',supersededBy:'A',...over}));
    assert.notEqual(gate(s,'a').verdict,'PASS',JSON.stringify(over));
  }
});
test('a mock never satisfies a required case, even with the scope covered elsewhere',()=>{
  const r=run(); r.cases.push(row({id:'S',method:'mock',steps:'Stripe checkout'}));
  assert.equal(gate(r,'a').verdict,'INCOMPLETE');
});
