import test from 'node:test';
import {createHash} from 'node:crypto';
import assert from 'node:assert/strict';
import {spawnSync} from 'node:child_process';
import fs,{existsSync,mkdirSync,mkdtempSync,readdirSync,readFileSync,rmSync,statSync,writeFileSync} from 'node:fs';
import {syncBuiltinESMExports} from 'node:module';
import {tmpdir} from 'node:os';
import {dirname,join} from 'node:path';
import {fileURLToPath} from 'node:url';
import {gate, actions, defect, privateRun, report} from './policy.mjs';
import {project, parseManifest, synced} from './project-pro.mjs';
import {change, claim, create, free, install, listSites, overview, parseEnvrc, release, reservation, reset, runningFirst, spare, states, take, takeRunning, wp} from './site.mjs';
test('sync excludes directories on path boundaries',()=>{
  const header='themegrill/user-registration-pro@develop:\n    - ';
  const rules=parseManifest(header+'source: assets\n      exclude: |\n        js');
  assert.ok(!synced('assets/js/a',rules)&&synced('assets/json/a',rules));
  assert.throws(()=>parseManifest(header+'assets\n        js'),/Unsupported/);
});
test('Free projection preserves Pro and excluded assets',()=>{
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
const temp=()=>mkdtempSync(join(tmpdir(),'ur-qa-'));
const tool=name=>fileURLToPath(new URL(name,import.meta.url));
const wpFolder=site=>{mkdirSync(join(site,'wp-content/plugins'),{recursive:true});writeFileSync(join(site,'wp-load.php'),'');};
const verdictOf=(r,proof)=>gate(r,'a',proof).verdict;
const allProof={found:()=>true,verifyBase:()=>true};
const run = () => ({
  mode:'formal', codeReview:true, environment:'isolated WP', before:'a', after:'a',
  reviewed:true, scope:['form'], products:['Free'], sync:'unaffected', syncReason:'Free-only bootstrap',
  impact:'medium', risks:[{risk:'the form does not save',source:'issue',cases:['A']}],
  cases:[{id:'A',scope:['form'],product:'Free',steps:'submit',expected:'saved',required:true,
    result:'PASS',actual:'saved after reload',evidence:'shot-1',build:'a',method:'browser'}]
});
test('complete, incomplete, stale, fabricated and simulated coverage',()=>{
  assert.equal(verdictOf(run()),'PASS');
  for (const change of [{cases:[]},{reviewed:false},{after:'b'},{codeReview:false},{products:['Free','Pro']},{scope:['form','profile']},{sync:'unknown'}])
    assert.equal(verdictOf({...run(),...change}),'INCOMPLETE');
  for(const change of [{evidence:''},{result:'BLOCKED'},{method:'mock',real:true},{build:'b'},{result:'N/A'},{required:false}])
    assert.equal(verdictOf({...run(),cases:[{...run().cases[0],...change}]}),'INCOMPLETE');
  assert.equal(gate(run(),'b').verdict,'INCOMPLETE');
});
test('every behavior needs a pass in every affected edition',()=>{
  const base=run().cases[0], r=run();
  r.products=['Free','Pro']; r.scope=['form','emails'];
  r.cases=[{...base,scope:['form','emails']},{...base,id:'B',product:'Pro',scope:['emails']}];
  assert.equal(verdictOf(r),'INCOMPLETE');
  assert.match(gate(r,'a').gaps.join(),/form in Pro/);
  const excluded={...base,id:'C',product:'Pro',scope:['form'],result:'N/A',required:false,reason:'Pro has no such form'};
  assert.equal(verdictOf({...r,cases:[...r.cases,excluded]}),'PASS');
  assert.equal(verdictOf({...r,cases:[...r.cases,{...excluded,evidence:''}]}),'INCOMPLETE');
  assert.equal(verdictOf({...r,cases:[...r.cases,{...base,id:'C',product:'Pro'}]}),'PASS');
});
test('stale exclusions and broken replacements cannot erase coverage',()=>{
  const r=run();
  r.cases.push(row({id:'B',required:false,result:'N/A',reason:'unused',build:'old'}));
  assert.equal(verdictOf(r),'INCOMPLETE');
  r.cases[1]=row({id:'B',result:'FAIL',confirmed:true,supersededBy:'missing'});
  assert.match(report(r,'a'),/1 failed/);
});
test('unverified retests leave the original failure visible',()=>{
  const r=run();
  r.cases.push(row({id:'old',build:'old',result:'FAIL',supersededBy:'A'}));
  const text=report(r,'a',{found:()=>true,verifyPass:()=> 'snapshot mismatch'});
  assert.match(text,/1 unverified, 1 failed/);
});
test('an optional pass needs evidence too',()=>{
  const optional={...run().cases[0],id:'B',required:false,reason:'extra check'}, verdict=c=>gate({...run(),cases:[run().cases[0],c]},'a',e=>e!=='gone').verdict;
  assert.equal(verdict(optional),'PASS');
  assert.equal(verdict({...optional,method:'mock'}),'PASS');
  for(const change of [{evidence:''},{evidence:'gone'},{actual:''},{build:'b'}]) assert.equal(verdict({...optional,...change}),'INCOMPLETE');
  assert.equal(verdict({...optional,result:'NOT TESTED',evidence:''}),'PASS');
});
test('only current failures override gaps',()=>{
  const r=run(); r.cases[0].result='FAIL'; r.cases[0].confirmed=true; r.products.push('Pro');
  assert.equal(verdictOf(r),'FAIL');
  assert.ok(!gate(r,'a').gaps.some(g=>g.startsWith('A:')));
  assert.equal(gate(r,'b').verdict,'INCOMPLETE');
});
test('major release needs approval, fresh, upgrade and actual sync',()=>{
  const r={...run(),mode:'release',major:true,sync:'projected',challenge:'challenge.md'};
  r.risks=[...r.risks,{risk:'an update loses settings',source:'challenger',cases:['A']}];
  assert.equal(verdictOf(r),'HOLD');
  r.approvedBuild='a'; r.approval='issue-1'; r.sync='actual'; r.syncEvidence='comparison';
  r.cases[0].kind='fresh'; r.cases.push({...r.cases[0],id:'B',kind:'upgrade',from:'5.0'});
  r.previous={Free:'5.0'};
  assert.equal(verdictOf(r),'GO');
  r.sync='projected'; assert.equal(verdictOf(r),'HOLD');
});
test('private mode never publishes, duplicate findings collapse',()=>{
  const r=run(); r.findings=['regression','regression','incomplete','existing','suggestion'].map((type,i)=>({type,key:String(i),confirmed:true,build:'a'}));
  r.findings.push(r.findings[0]);
  const proof={found:()=>true,verifyBase:(r,c,result)=>result==='PASS'};
  for(const key of ['0','1']) r.cases.push(row({id:'fail'+key,result:'FAIL',confirmed:true,finding:key}));
  assert.equal(actions(r,'a').filter(x=>x.action==='child').length,0);
  assert.deepEqual(actions({...r,mode:'pre'},'a'),[]);
  assert.equal(actions(r,'a',proof).filter(x=>x.action==='child').length,2);
  assert.equal(actions(r,'a').at(-1).status,'In progress');
});
const old={id:'OLD-1',required:false,result:'FAIL',confirmed:true,reason:'fails on base too',finding:'OLD'};
const row=over=>({...run().cases[0],...over});
test('an older bug behind a required test is filed on its own, with no false gap',()=>{
  const r=run();
  r.cases.push(row({id:'B',result:'FAIL',confirmed:true,finding:'OLD'}));
  r.findings=[{key:'OLD',type:'existing',confirmed:true,build:'a',baseEvidence:'shot-1'}];
  const out=gate(r,'a',allProof);
  assert.equal(out.verdict,'FAIL');
  assert.doesNotMatch(out.gaps.join(),/older bug/);
  assert.deepEqual(out.nonBlocking,[]);
  assert.ok(actions(r,'a',allProof).some(a=>a.action==='independent'&&a.key==='OLD'));
  assert.match(gate(r,'a',{found:()=>true,verifyBase:()=>false}).gaps.join(),/older bug also happens/);
});
test('a plan gap does not also ask for base proof',()=>{
  const r=run();
  r.cases.push(row({id:'B',result:'FAIL',confirmed:true,finding:'k'}));
  r.findings=[{key:'k',type:'regression',confirmed:true,build:'a'}];
  const out=gate(r,'a',{found:()=>true,verifyBase:()=>false,verifyPlan:()=>['plan gap']});
  assert.equal(out.verdict,'FAIL');
  assert.doesNotMatch(out.gaps.join(),/caused/);
});
test('an unrelated existing bug or suggestion does not fail the assignment',()=>{
  for(const type of ['existing','suggestion']){
    const r=run(); if(type==='existing') r.cases.push(row(old)); r.findings=[{type,key:'OLD',confirmed:true,build:'a',baseEvidence:'base/fail.png'}];
    assert.equal(verdictOf(r),'PASS');
    assert.deepEqual(actions(r,'a').map(x=>x.action),['independent','parent-report','project','ask-in-chat']);
  }
});
test('a non-blocking label never hides a blocking failure',()=>{
  for(const [over,findings] of [[{required:true},[{type:'existing',key:'OLD',confirmed:true,build:'a'}]],[{},[]],[{},[{type:'regression',key:'OLD',confirmed:true,build:'a'}]],[{},[{type:'existing',key:'OLD',confirmed:false,build:'a'}]]]){
    const r=run(); r.cases.push(row({...old,...over})); r.findings=findings;
    assert.notEqual(verdictOf(r),'PASS');
  }
});
test('a retest keeps the old failed row as history',()=>{
  const r=run(); r.cases.push(row({id:'A-old',result:'FAIL',confirmed:true,build:'old',supersededBy:'A'}));
  assert.equal(verdictOf(r),'PASS');
  for(const over of [{supersededBy:'missing'},{supersededBy:undefined},{supersededBy:'A-old'},{build:'a'},{scope:['other']},{product:'Pro'}]){
    const s=run(); s.cases.push(row({id:'A-old',result:'FAIL',confirmed:true,build:'old',supersededBy:'A',...over}));
    assert.notEqual(verdictOf(s),'PASS',JSON.stringify(over));
  }
});
test('a mock never satisfies a required case, even with the scope covered elsewhere',()=>{
  const r=run(); r.cases.push(row({id:'S',method:'mock',steps:'Stripe checkout'}));
  assert.equal(verdictOf(r),'INCOMPLETE');
});
test('projected sync needs observed Pro coverage',()=>{
  const r={...run(),sync:'projected',syncEvidence:'projection',followUp:'check merge'};
  assert.equal(verdictOf(r),'INCOMPLETE');
  r.products.push('Pro'); r.cases.push(row({id:'B',product:'Pro'}));
  assert.equal(verdictOf(r),'PASS');
});
test('an unrelated scenario cannot clear a failed case',()=>{
  for(const change of [{method:'cli'},{steps:'other'},{expected:'other'}]){
    const r=run(); r.cases.push(row({id:'old',build:'previous',result:'FAIL',supersededBy:'A',...change}));
    assert.notEqual(verdictOf(r),'PASS');
  }
});
test('private findings produce no public issue or report suggestions',()=>{
  const r=run(); r.findings=[{type:'regression',key:'private',security:true,build:'a',confirmed:true}];
  assert.equal(verdictOf(r),'FAIL');
  assert.deepEqual(actions(r,'a'),[]);
});

test('old finding needs every linked case to be retested successfully',()=>{
  const r=run();
  r.findings=[{key:'bug',build:'old',type:'regression',confirmed:true}];
  assert.equal(verdictOf(r),'INCOMPLETE');
  r.cases.push(row({id:'old',build:'old',result:'FAIL',confirmed:true,finding:'bug',supersededBy:'A'}));
  assert.equal(verdictOf(r),'PASS');
  r.cases[0].result='BLOCKED';
  assert.equal(verdictOf(r),'INCOMPLETE');
});
test('private or uncertain cases suppress remote suggestions',()=>{
  const r=run(); r.cases[0].security='uncertain';
  assert.equal(verdictOf(r),'INCOMPLETE');
  assert.deepEqual(actions(r,'a'),[]);
  r.cases[0].result='FAIL'; r.cases[0].confirmed=true;
  r.findings=[{key:'restricted',type:'existing',security:true,confirmed:true,build:'a'}];
  assert.equal(verdictOf(r),'FAIL');
});
test('existing bugs need base proof before filing',()=>{
  const bug={type:'existing',key:'OLD',confirmed:true,build:'a',baseEvidence:'base/fail.png'};
  const missing=actions({...run(),findings:[bug]},'a',e=>e!==bug.baseEvidence);
  assert.ok(!missing.some(a=>a.action==='independent'));
  const verdict=over=>{const r=run(); r.findings=[{...bug,...over}]; return verdictOf(r);};
  assert.equal(verdict({}),'PASS');
  assert.equal(verdict({security:true}),'PASS');
  assert.equal(verdict({build:'earlier'}),'PASS');
  assert.equal(verdict({baseEvidence:''}),'INCOMPLETE');
  assert.equal(verdict({type:'regression',security:true}),'FAIL');
});
test('optional cases that never ran are listed, not hidden',()=>{
  const r=run(); r.cases.push(row({id:'S',required:false,result:'BLOCKED',reason:'no Stripe key'}));
  assert.deepEqual(gate(r,'a').notRun,['S BLOCKED: no Stripe key']);
});
test('a pass still names its non-blocking findings',()=>{
  const r={...run(),findings:[{key:'tooltip',type:'suggestion',confirmed:true,build:'a'}]};
  assert.equal(verdictOf(r),'PASS');
  assert.deepEqual(gate(r,'a').nonBlocking,['Suggestion: tooltip']);
});
test('evidence that cannot be found does not count',()=>{
  assert.equal(verdictOf(run(),()=>false),'INCOMPLETE');
  assert.equal(verdictOf(run(),e=>e==='shot-1'),'PASS');
});
test('an add-on only change does not need a Pro sync',()=>{
  const r={...run(),products:['Brevo'],cases:[row({product:'Brevo'})]};
  assert.equal(verdictOf(r),'PASS');
  r.products.push('Klaviyo');
  assert.equal(verdictOf(r),'INCOMPLETE');
});
test('CLI checks privacy and evidence',()=>{
  const dir=temp(), file=join(dir,'ledger.json');
  const qa=(command,id)=>spawnSync(process.execPath,[tool('qa.mjs'),command,file,id],{encoding:'utf8'});
  const cli=(r,id="a")=>{writeFileSync(file,JSON.stringify(r)); const p=qa('gate',id); return {code:p.status,...JSON.parse(p.stdout)};};
  try {
    assert.equal(cli(run()).verdict,'INCOMPLETE');
    assert.equal(cli(run()).doNotPublish,false);
    writeFileSync(join(dir,'shot-1'),'x');
    const r=run();
    const plugin={file:'user-registration/main.php',code:'a'.repeat(64)};
    Object.assign(r,{target:'PR',requirements:'save',plugins:{Free:plugin},review:'review.txt'});
    const save=(name,data)=>writeFileSync(join(dir,name),JSON.stringify(data));
    const pin=plan=>{save('plan.json',plan);return createHash('sha256').update(JSON.stringify(plan)).digest('hex');};
    const originalPlan=structuredClone(r);
    const hash=pin(r);
    r.before=r.after=hash;
    Object.assign(r.cases[0],{build:hash,before:'before.json',after:'after.json',actual:'saved'});
    save('review.txt','checked');
    const snap={plugins:{[plugin.file]:{active:true,code:plugin.code}}};
    for(const name of ['before.json','after.json']) save(name,snap);
    const check=()=>cli(r,hash).verdict;
    assert.equal(check(),'PASS');
    // A risk written in the plan cannot quietly disappear or be reworded later.
    for(const risks of [[{...r.risks[0],cases:'A'}],[{...r.risks[0],risk:'something easier'}],[{...r.risks[0],source:'diff'}],[{...r.risks[0],cases:['other']}]])
      assert.match(cli({...r,risks},hash).gaps.join(),/planned risk is missing/i);
    assert.match(cli({...r,impact:'low'},hash).gaps.join(),/was lowered since/);
    // Impact can be raised while testing, with a real challenger answer in its own file.
    save('found.md','a double click charges twice');
    const raised=challenge=>cli({...r,impact:'critical',challenge,risks:[...r.risks,{risk:'a double click charges twice',source:'challenger',cases:['A']}]},hash).verdict;
    assert.equal(raised('found.md'),'PASS');
    for(const reused of ['plan.json','./review.txt','shot-1','absent.md']) assert.equal(raised(reused),'INCOMPLETE',reused);
    // Risks added only after the plan was saved do not count as planned.
    for(const change of [{risks:[]},{risks:undefined},{impact:undefined},{impact:'high'}]) {
      const late={...r,...change}, lateId=pin(late);
      const ledger={...r,impact:'high',challenge:'found.md',risks:[...r.risks,{risk:'found late',source:'challenger',cases:['A']}],before:lateId,after:lateId,cases:[{...r.cases[0],build:lateId}]};
      assert.match(cli(ledger,lateId).gaps.join(),/saved without its risks|missing from the test plan/,JSON.stringify(change));
    }
    pin(originalPlan);
    const discovered={risk:'found while testing',source:'exploration',cases:['A']};
    assert.equal(cli({...r,risks:[...r.risks,discovered]},hash).verdict,'PASS');
    // A build that will not activate is still a failure of this build, never of another one.
    const off=code=>{for(const name of ['off.json','off2.json']) save(name,{plugins:{[plugin.file]:{active:false,code}}});};
    const fatal=activationFailed=>cli({...r,cases:[{...r.cases[0],before:'off.json',after:'off2.json',result:'FAIL',actual:'fatal error',confirmed:true,activationFailed}]},hash).verdict;
    off(plugin.code);
    assert.equal(fatal(undefined),'INCOMPLETE');
    assert.equal(fatal(true),'FAIL');
    off('f'.repeat(64));
    assert.equal(fatal(true),'INCOMPLETE');
    const bug={...r,assignmentId:'URM-123',roundId:'round-1',round:1,summary:'The form saves.',tested:'PR 1',base:'b'.repeat(40),cases:[{...r.cases[0],reported:true,baseEvidence:'base.json'}]};
    const build=pin(bug);
    bug.before=bug.after=bug.cases[0].build=build;
    const checkBug=()=>cli(bug,build).code;
    const summary=()=>qa('report',build).stdout;
    assert.equal(checkBug(),2);
    assert.match(summary(),/bug was not reproduced without this change/);
    const baseline={...bug.cases[0],build:bug.base,actual:'lost',result:'FAIL',evidence:'base-shot'};
    save('base-shot','failed submission');
    for(const change of [{steps:'other'},{build:'other'},{product:'Pro'},{actual:'saved'},{evidence:'shot-1'},{evidence:'missing'}]){
      save('base.json',{...baseline,...change});
      assert.equal(checkBug(),2);
    }
    save('base.json',baseline);
    assert.equal(checkBug(),0);
    assert.match(summary(),/Reported bug fixed:\*\* Yes/);
    bug.cases[0].evidence='base.json';
    assert.equal(checkBug(),2);
    bug.cases[0].evidence='shot-1';
    bug.cases.push({...bug.cases[0],id:'second',reported:false,evidence:'base-shot'});
    assert.equal(checkBug(),2);
    bug.cases.pop();
    const failed={...bug.cases[0],actual:'lost',result:'FAIL',confirmed:true,finding:'lost'};
    const regression={...bug,cases:[failed],findings:[{key:'lost',type:'regression',confirmed:true,build}]};
    const checkRegression=()=>cli(regression,build).regressions;
    assert.deepEqual(checkRegression(),[]);
    const basePasses={...baseline,actual:'saved',result:'PASS'};
    save('base.json',basePasses);
    assert.deepEqual(checkRegression(),['lost']);
    failed.after='missing';
    assert.deepEqual(checkRegression(),[]);
    Object.assign(failed,{after:'after.json'});
    regression.findings[0].type='ui-blocker';
    // This case is the reported one, so read the blocker proof itself rather than the proposed child.
    const proposed=()=>{const out=cli(regression,build);return out.regressions.length+out.newBlockers.length>0;};
    save('base.json',basePasses);
    assert.equal(proposed(),true);
    // A blocker the base build also has is not new, whatever the case says.
    save('base.json',baseline);
    failed.noBaseline='new screen';
    assert.equal(proposed(),false);
    delete failed.baseEvidence;
    assert.equal(proposed(),true);
    failed.after='missing';
    assert.equal(proposed(),false);
    failed.after='after.json';
    delete failed.noBaseline;
    assert.equal(proposed(),false);
    failed.baseEvidence='base.json';
    // A failure counts only on a proven build, and then neither does a finding that rests on it.
    regression.findings[0].type='incomplete';
    const unbuilt=()=>{const out=cli(regression,build);return [out.verdict,out.proposedActionsOnly.filter(a=>a.action==='child').length];};
    assert.deepEqual(unbuilt(),['FAIL',1]);
    save('other.json',{plugins:{[plugin.file]:{active:true,code:'f'.repeat(64)}}});
    for(const after of ['missing','other.json','before.json']) {
      failed.after=after;
      assert.deepEqual(unbuilt(),['INCOMPLETE',0],after);
    }
    failed.after='after.json';
    const perEdition={...bug,base:{Free:'c'.repeat(40)}};
    const eid=pin(perEdition);
    Object.assign(perEdition,{before:eid,after:eid,cases:[{...perEdition.cases[0],build:eid}]});
    save('base.json',{...baseline,build:'c'.repeat(40)});
    assert.equal(cli(perEdition,eid).code,0);
    bug.base='different';
    assert.equal(checkBug(),2);
    const risk={...originalPlan,base:'b'.repeat(40),cases:[originalPlan.cases[0],{...originalPlan.cases[0],id:'risk',required:false}]};
    const rid=pin(risk);
    const optional={...r.cases[0],id:'risk',build:rid,required:false,reason:'possible loss'};
    Object.assign(risk,{before:rid,after:rid,cases:[{...r.cases[0],build:rid},optional]});
    const checkRisk=()=>cli(risk,rid).verdict;
    optional.required=true;
    assert.equal(checkRisk(),'INCOMPLETE');
    optional.material=true;
    assert.equal(checkRisk(),'PASS');
    optional.result='BLOCKED';
    assert.equal(checkRisk(),'INCOMPLETE');
    Object.assign(optional,{required:false,material:false,result:'FAIL',actual:'lost',confirmed:true,finding:'existing',baseEvidence:'base.json'});
    risk.findings=[{type:'existing',key:'existing',confirmed:true,build:rid,baseEvidence:'base.json'}];
    assert.equal(checkRisk(),'INCOMPLETE');
    save('base.json',{...basePasses,id:'risk'});
    assert.equal(checkRisk(),'FAIL');
    save('base.json',baseline);
    assert.equal(checkRisk(),'PASS');
    save('plan.json',originalPlan);
    const extra={...r.cases[0],id:'retry',scope:['retry'],steps:'submit twice'};
    const more={...r,scope:['retry','form']};
    assert.equal(cli(more,hash).verdict,'INCOMPLETE');
    more.cases=[...r.cases,extra];
    assert.equal(cli(more,hash).verdict,'PASS');
    assert.equal(cli({...more,scope:['retry']},hash).verdict,'INCOMPLETE');
    assert.equal(cli({...r,cases:[{...r.cases[0],id:'other'}]},hash).verdict,'INCOMPLETE');
    assert.equal(cli({...r,review:'absent.md'},hash).verdict,'INCOMPLETE');
    for(const change of [{actual:'lost'},{after:'before.json'},{expected:'lost',actual:'lost'},{evidence:'.'},{evidence:'https://example.invalid'},{evidence:'shot-1,missing'}]){
      const original=r.cases[0];
      r.cases[0]={...original,...change};
      assert.equal(check(),'INCOMPLETE');
      r.cases[0]=original;
    }
    // The same holds for a failure nobody reported.
    const passed=r.cases[0];
    r.cases[0]={...passed,result:'FAIL',actual:'lost',confirmed:true};
    assert.equal(check(),'FAIL');
    r.cases[0].after='before.json';
    assert.equal(check(),'INCOMPLETE');
    r.cases[0]=passed;
    assert.equal(cli({...r,mode:'release',major:false},hash).verdict,'HOLD');
    save('after.json',{plugins:{[plugin.file]:{active:true,code:'b'.repeat(64)}}});
    assert.equal(check(),'INCOMPLETE');
    save('after.json',snap);
    save('plan.json',{...r,target:'other'});
    assert.equal(check(),'INCOMPLETE');
    save('challenge.md','what could break');
    const plannedFail=()=>({...originalPlan,base:'b'.repeat(40),cases:[{...originalPlan.cases[0],before:'before.json',after:'after.json',baseEvidence:'base.json'}]});
    const failBase={...plannedFail().cases[0],build:'b'.repeat(40),actual:'saved',result:'PASS'};
    const release={...r,mode:'release',major:true,previous:{Free:'1'},approval:'approved',challenge:'challenge.md',
      risks:[...r.risks,{risk:'an update loses settings',source:'challenger',cases:['B']}],
      cases:[{...r.cases[0],kind:'fresh'},{...r.cases[0],id:'B',kind:'upgrade',from:'1'}]};
    const id=pin(release);
    release.before=release.after=release.approvedBuild=id;
    for(const c of release.cases) c.build=id;
    assert.equal(cli(release,id).verdict,'GO');
    assert.equal(cli({...release,scope:more.scope,cases:[...release.cases,{...extra,build:id}]},id).verdict,'HOLD');
    assert.equal(cli({...release,major:false,approval:''},id).verdict,'HOLD');
    // A formal report cannot be posted before it has its round, its summary and a sub-issue per bug.
    save('plan.json',plannedFail()); save('base.json',{...failBase,evidence:'base-shot'});
    const failId=createHash('sha256').update(JSON.stringify(plannedFail())).digest('hex');
    const failing=(over={},f={})=>{const x={...plannedFail(),assignmentId:'URM-9',roundId:'r9',round:1,summary:'Saving fails.',tested:'PR 1',before:failId,after:failId,
      cases:[{...plannedFail().cases[0],build:failId,result:'FAIL',actual:'lost',confirmed:true,finding:'lost'}],
      findings:[{key:'lost',type:'regression',confirmed:true,build:failId,title:'Saving fails',note:'The member loses the change.',issue:'#12',...f}],...over};writeFileSync(file,JSON.stringify(x));return qa('report',failId);};
    assert.equal(failing().status,0,failing().stderr);
    for(const [over,f,why] of [[{round:undefined},{},/Set round/],[{round:2},{},/previousReport/],[{summary:''},{},/summary/],[{tested:''},{},/Write tested/],[{},{issue:''},/Create the sub-issue for "lost"/],[{},{title:''},/title/],[{},{key:'other'},/as a finding of this build/]]) {
      const p=failing(over,f); assert.equal(p.status,2); assert.match(p.stderr,why); assert.equal(p.stdout,'');
    }
    failing();
    const filed=spawnSync(process.execPath,[tool('qa.mjs'),'defect',file,failId,'lost'],{encoding:'utf8'});
    assert.equal(JSON.parse(filed.stdout).status,'In progress',filed.stderr);
    assert.match(readFileSync(join(dir,'defect-lost.md'),'utf8'),/### Steps to reproduce/);
    assert.equal(spawnSync(process.execPath,[tool('qa.mjs'),'defect',file,failId,'../x'],{encoding:'utf8'}).status,1);
    const hidden=cli({...run(),security:'uncertain'});
    assert.equal(hidden.doNotPublish,true);
    assert.ok(hidden.gaps.includes('Decide whether this is a security matter before anything is shared'));
    assert.deepEqual(hidden.proposedActionsOnly,[]);
  } finally { rmSync(dir,{recursive:true}); }
});
test('the report shows a result for every case',()=>{
  const base=run().cases[0], old={...base,id:'old',build:'z',result:'FAIL',supersededBy:'A'};
  const r={...run(),products:['Free','Pro'],cases:[old,{...base,test:'Save | reload'},{...base,id:'B',product:'Pro',result:'FAIL',confirmed:true,actual:'lost\nafter reload'},{...base,id:'C',required:false,result:'NOT TESTED',actual:'',reason:'needs a key'},{...base,id:'D',result:undefined}]};
  const text=report(r,'a');
  assert.match(text,/QA result: ❌ FAIL/);
  assert.match(text,/\*\*4 tests:\*\* 1 passed, 1 failed, 2 not tested/);
  assert.match(text,/\| 1 \| Save \\\| reload \| ✅ Pass \| – \| saved after reload \|/);
  assert.match(text,/\| 2 \| submit \| ⚪ Not tested \| ❌ Fail \| Free: needs a key Pro: lost after reload \|/);
  // One test in two editions is one row.
  assert.equal(text.split('\n').filter(l=>/^\| \d/.test(l)).length,3);
  assert.match(report(run(),'a'),/QA result: ✅ PASS[^]*\| # \| Test \| Result \| What happened \|/);
});
test('the report answers fixed, regression and merge, marks old bugs and leaves out proven exclusions',()=>{
  const base=run().cases[0], reported={...base,reported:true};
  const proof=allProof;
  const ready=report({...run(),cases:[reported]},'a',proof);
  assert.match(ready,/Reported bug fixed:\*\* Yes[^]*New regression:\*\* None found[^]*Ready to merge:\*\* Yes/);
  assert.doesNotMatch(report(run(),'a'),/Reported bug fixed/);
  const unfixed=report({...run(),cases:[{...reported,result:'FAIL',confirmed:true,reason:'Still charges'}]},'a');
  assert.match(unfixed,/Reported bug fixed:\*\* No[^]*Ready to merge:\*\* No[^]*Still charges \(seen: saved after reload\)/);
  const failure={...run(),cases:[row({result:'FAIL',confirmed:true,finding:'lost-form'})],
    findings:[{key:'lost-form',type:'regression',confirmed:true,build:'a'}]};
  assert.match(report(failure,'a'),/New regression:\*\* Not known yet/);
  const broke=report(failure,'a',proof);
  assert.match(broke,/New regression:\*\* Yes: Test 1: submit/);
  const r={...run(),products:['Free','Pro'],findings:[{key:'OLD',type:'existing',confirmed:true,baseEvidence:'base'}],
    cases:[reported,{...base,id:'B',product:'Pro'},row(old),{...base,id:'C',product:'Free',scope:['form'],required:false,result:'N/A',reason:'Needs Pro'}]};
  const text=report(r,'a');
  assert.match(text,/1 failed \(old bug\)/);
  assert.match(text,/⚠️ Old bug \| – \| fails on base too \(seen: saved after reload\)/);
  assert.match(text,/### Does not apply\n\n- Free: form\. Needs Pro\n/);
  assert.doesNotMatch(text,/do not apply/);
  assert.match(report({...run(),mode:'pre'},'a'),/Ready to send to code review:/);
  assert.match(report(r,'a',()=>false),/Unverified \| – \| Needs Pro/);
  assert.match(report({...run(),cases:[reported],findings:[{key:reported.id,type:'incomplete',confirmed:true,build:'a'}]},'a',proof),/fixed:\*\* Yes/);
  assert.match(report({...run(),cases:[row({result:'NOT TESTED'})]},'a'),/regression:\*\* Not known yet/);
  assert.match(gate({...run(),cases:[{...reported,required:false}]},'a').gaps.join(),/must be a required test/);
  const unproven=report({...run(),cases:[{...reported,result:'FAIL'}]},'a');
  assert.match(unproven,/Reported bug fixed:\*\* Not shown yet/);
  assert.match(report({...run(),cases:[{...base,result:'FAIL',confirmed:true}]},'a'),/New regression:\*\* Not known yet/);
  assert.match(text,/Tests for this change[^]*\| 1 \|[^]*Older bugs[^]*\| 2 \|/);
});
test('proposed actions use the same evidence check as the verdict',()=>{
  const none=()=>false;
  assert.equal(verdictOf(run(),none),'INCOMPLETE');
  assert.equal(actions(run(),'a',none).at(-1).status,'QA review');
  // A pass never moves the card by itself: it stays put and the user is asked.
  assert.equal(actions(run(),'a').find(x=>x.action==='project').status,'QA review');
  assert.equal(actions(run(),'a').at(-1).action,'ask-in-chat');
  assert.ok(!actions(run(),'a',none).some(x=>x.action==='ask-in-chat'));
  assert.match(readFileSync(new URL('./qa.mjs',import.meta.url),'utf8'),/actions\(r,b,proof,result\)/);
});
test('proof for an old bug and for an exclusion must exist too',()=>{
  const found=e=>e==='shot-1', bug={...run(),findings:[{key:'OLD',type:'existing',confirmed:true,build:'a',baseEvidence:'nope.png'}]};
  assert.notEqual(verdictOf(bug,found),'PASS');
  bug.findings[0].baseEvidence='shot-1';
  assert.equal(verdictOf(bug,found),'PASS');
  const na=run(); na.cases.push({id:'N',required:false,result:'N/A',reason:'not affected',evidence:'nope.png'});
  assert.equal(verdictOf(na,found),'INCOMPLETE');
});
test('any security value except false stays private',()=>{
  for(const security of ['true','yes','unsure',1]) {
    const r={...run(),security};
    assert.deepEqual(actions(r,'a'),[]);
    assert.equal(verdictOf(r),'INCOMPLETE');
  }
  assert.equal(verdictOf({...run(),security:false}),'PASS');
});
test('an unknown result word never passes',()=>{
  const r=run(); r.cases.push({...r.cases[0],id:'B',required:false,reason:'extra',result:'fail',confirmed:true});
  assert.equal(verdictOf(r),'INCOMPLETE');
});
test('QA ownership and working copy guards',()=>{
  const dir=temp(), site=join(dir,'app/public'), plugins=join(site,'wp-content/plugins'), build=join(dir,'build');
  const plugin=join(plugins,'user-registration'), read=()=>readFileSync(join(plugin,'user-registration.php'),'utf8');
  try {
    mkdirSync(plugin,{recursive:true}); mkdirSync(join(build,'node_modules'),{recursive:true});
    writeFileSync(join(plugin,'user-registration.php'),'old'); writeFileSync(join(plugin,'gone.php'),'old');
    writeFileSync(join(build,'user-registration.php'),'new');
    assert.throws(()=>claim(site),/not a WordPress folder/i);
    writeFileSync(join(site,'wp-load.php'),'');
    assert.throws(()=>install(site,'user-registration',build),/not the QA site/i);
    assert.throws(()=>wp(site,['option','get','home']),/not the QA site/i);
    assert.equal(read(),'old');
    mkdirSync(join(plugin,'.git'));
    assert.throws(()=>claim(site),/working copy/i);
    rmSync(join(plugin,'.git'),{recursive:true});
    const sites=join(dir,'sites.json'); writeFileSync(sites,JSON.stringify({x:{name:'qa',domain:'qa.local',path:dir}}));
    assert.equal(listSites(sites)[0].qa,false);
    claim(site);
    assert.equal(listSites(sites)[0].qa,true);
    assert.throws(()=>install(site,'../themes',build),/plugin folder name/i);
    assert.throws(()=>install(site,'user-registration',join(dir,'missing')),/no plugin/i);
    assert.equal(read(),'old');
    install(site,'user-registration',build);
    assert.equal(read(),'new');
    assert.ok(!existsSync(join(plugin,'gone.php'))&&!existsSync(join(plugin,'node_modules')));
    writeFileSync(join(plugin,'.git'),'gitdir: elsewhere');
    assert.throws(()=>install(site,'user-registration',build),/working copy/i);
  } finally { rmSync(dir,{recursive:true}); }
});
const busyFile=site=>join(site,'wp-content/ur-qa-busy.json'), lockDir=site=>busyFile(site)+'.lock';
const qaSites=(dir,names)=>names.map(name=>{const site=join(dir,name);wpFolder(site);claim(site);return {id:name,name,site,qa:true,kind:'normal'};});
test('create only new QA sites',async()=>{
  const sites=[{name:'QA2',site:'x',qa:true}];
  for(const name of [undefined,'shop','qa-shop','../qa3','QA3']) await assert.rejects(create(name,'subdir',sites),/Name it qa/);
  await assert.rejects(create('qa2','subdir',sites),/already exists/);
  await assert.rejects(create('qa-ms','other',sites),/subdir or subdomain/);
});
test('runs never share a QA site',()=>{
  const dir=temp();
  try {
    const sites=['own','qa','qa2'].map(name=>{const site=join(dir,name);wpFolder(site);return {name,site,kind:'normal'};});
    const list=()=>sites.map(s=>({...s,qa:existsSync(join(s.site,'wp-content/ur-qa-site.json'))}));
    assert.throws(()=>take('PR-1','normal',list()),/No QA site/);
    claim(sites[1].site); claim(sites[2].site);
    assert.equal(take('PR-1','normal',list()).use,'qa@PR-1');
    assert.equal(take('PR-2','normal',list()).use,'qa2@PR-2');
    assert.throws(()=>take('PR-3','normal',list()),/PR-1.*PR-2/s);
    assert.throws(()=>reset(sites[0].site),/not the QA site/i);
    free(sites[1].site);
    assert.equal(take('PR-3','normal',list()).use,'qa@PR-3');
    writeFileSync(join(sites[2].site,'wp-config.php'),"define( 'MULTISITE', true );");
    assert.throws(()=>reset(sites[2].site),/multisite cannot be reset/i);
    assert.throws(()=>take('PR-4','multisite',list()),/No multisite/);
    free(sites[2].site);
    assert.equal(take('PR-4','multisite',list().map(s=>({...s,kind:s.name==='qa2'?'multisite':'normal'}))).use,'qa2@PR-4');
  } finally { rmSync(dir,{recursive:true}); }
});
test('a missing build folder never installs the current folder',()=>{
  const dir=temp();
  try {
    wpFolder(dir);writeFileSync(join(dir,'own.php'),'<?php');claim(dir);take('PR-1','normal',[{name:'qa',site:dir,qa:true,kind:'normal'}]);
    const p=spawnSync(process.execPath,[tool('site.mjs'),'install',dir+'@PR-1','user-registration'],{cwd:dir,encoding:'utf8'});
    assert.equal(p.status,1);
    assert.match(p.stderr,/Give the folder/);
    assert.ok(!existsSync(join(dir,'wp-content/plugins/user-registration')));
  } finally { rmSync(dir,{recursive:true}); }
});
test('only the run that reserved a site can work on it',()=>{
  const dir=temp(), build=join(dir,'build'), site=join(dir,'site');
  try {
    wpFolder(site);mkdirSync(build);writeFileSync(join(build,'own.php'),'<?php');claim(site);
    const cli=(...args)=>spawnSync(process.execPath,[tool('site.mjs'),...args],{encoding:'utf8'});
    const install=name=>cli('install',name,'user-registration',build);
    assert.match(install(site).stderr,/Reserve it first/);
    assert.equal(take('PR-1','normal',[{name:'qa',site,qa:true,kind:'normal'}]).use,'qa@PR-1');
    assert.match(install(site).stderr,/used by PR-1/);
    assert.match(install(site+'@PR-2').stderr,/used by PR-1/);
    for(const cmd of ['reset','setup','close','https','tunnel','wp','free']) assert.match(cli(cmd,site+'@PR-2').stderr,/used by PR-1/,cmd);
    assert.equal(install(site+'@PR-1').status,0);
    assert.equal(cli('free',site+'@PR-1').status,0);
    assert.throws(()=>take('two words','normal',[{name:'qa',site,qa:true,kind:'normal'}]),/Name the run/);
  } finally { rmSync(dir,{recursive:true}); }
});
test('list shows who holds a site, running sites go first and a free one is reused',async()=>{
  const dir=temp();
  try {
    const sites=qaSites(dir,['qa','qa2']);
    const status={qa:'halted',qa2:'running'};
    assert.deepEqual(runningFirst(sites,status).map(s=>s.name),['qa2','qa']);
    take('PR-1','normal',runningFirst(sites,status));
    const [qa,qa2]=overview(sites,status);
    assert.equal(qa.use,'free');
    assert.equal(qa.state,'halted');
    assert.equal(qa2.use.run,'PR-1');
    assert.equal(qa2.use.stale,false);
    assert.equal(overview(sites)[0].state,'unknown');
    assert.equal(reservation(sites[1].site,Date.now()+5*3_600_000).stale,true);
    assert.equal(spare('qa3',sites).name,'qa');
    assert.equal(spare('qa-ms',sites),undefined);
    writeFileSync(join(sites[0].site,'wp-config.php'),"define('SUBDOMAIN_INSTALL',true);");
    const ms=[{...sites[0],kind:'multisite'}];
    assert.equal(spare('qa-ms',ms),undefined);
    assert.equal(spare('qa-ms',ms,'subdomain').site,sites[0].site);
    assert.throws(()=>take('wrong','subdir',ms),/No subdir/);
    free(sites[1].site);
    mkdirSync(lockDir(sites[0].site));
    assert.equal(take('A','normal',sites).site,sites[1].site);
    rmSync(lockDir(sites[0].site),{recursive:true});
    free(sites[1].site);take('PR-1','normal',[sites[1]]);
    const site=ms[0].site;
    assert.equal(take('right','subdomain',ms).site,site);
    free(site);
    await assert.rejects(takeRunning('A','normal',sites,{},null,()=>false),/unknown/);
    assert.equal(reservation(site),null);
    assert.ok((await takeRunning('A','normal',sites,status,async id=>assert.equal(id,'qa'))).started);
    free(site);
    for(const next of ['A','B']){
      await assert.rejects(takeRunning('A','normal',sites,status,async()=>{
        free(site);take(next,'normal',sites);throw Error('timeout');
      }),/timeout/);
      assert.equal(reservation(site).run,next);
      free(site);
    }
    assert.deepEqual(await states(async()=>{throw Error('closed');}),{});
  } finally { rmSync(dir,{recursive:true}); }
});
test('take passes over an unusable site and stops when its own state is uncertain',async()=>{
  const dir=temp();
  try {
    const sites=qaSites(dir,['q1','q2']), [first,second]=sites, busy=busyFile(first.site), lock=lockDir(second.site);
    mkdirSync(lockDir(first.site));
    const taken=take('A','normal',sites);
    assert.equal(taken.site,second.site);
    assert.match(taken.skipped.join(),/q1: Reservation busy/);
    assert.throws(()=>take('B','normal',sites),/q1: Reservation busy.*q2 is used by A/s);
    rmSync(lockDir(first.site),{recursive:true});
    free(second.site);
    // A site that is not ready is given back and the next one is tried.
    const next=await takeRunning('A','normal',sites,{},null,site=>site===second.site);
    assert.equal(next.site,second.site);
    assert.match(next.skipped.join(),/q1: Site status unknown/);
    assert.equal(reservation(first.site),null);
    free(second.site);
    const down=()=>{throw Error('no wp');};
    await assert.rejects(takeRunning('A','normal',sites,{},null,down),/unusable: q1: [^;]*no wp[^;]*; q2: /);
    assert.equal(reservation(second.site),null);
    // Ownership or cleanup in doubt stops the run instead.
    await assert.rejects(takeRunning('A','normal',sites,{},null,()=>{free(first.site);take('B','normal',sites);return false;}),/q1: reservation changed/);
    assert.equal(reservation(first.site).run,'B');
    assert.equal(reservation(second.site),null);
    free(first.site);
    await assert.rejects(takeRunning('A','normal',sites,{},null,()=>{mkdirSync(lockDir(first.site));return false;}),/not released: Reservation busy/);
    assert.equal(reservation(second.site),null);
    rmSync(lockDir(first.site),{recursive:true});
    free(first.site);
    const {rmdirSync}=fs;
    fs.rmdirSync=()=>{throw Error('held open');};syncBuiltinESMExports();
    try {assert.throws(()=>take('A','normal',sites),/q1: [^]*lock stayed/);}
    finally {fs.rmdirSync=rmdirSync;syncBuiltinESMExports();}
    assert.equal(reservation(second.site),null);
    rmSync(lockDir(first.site),{recursive:true});
    free(first.site);
    // A site that does not start is given back the same way.
    const halted={q1:'halted',q2:'halted'}, boom=async id=>{if(id==='q1') throw Error('boom');};
    const started=await takeRunning('A','normal',sites,halted,boom);
    assert.ok(started.started);
    assert.match(started.skipped.join(),/q1: Start failed: boom/);
    assert.equal(reservation(first.site),null);
    free(second.site);
    await assert.rejects(takeRunning('A','normal',sites,halted,async()=>{throw Error('boom');}),/unusable: q1: Start failed: boom; q2: Start failed: boom/);
    assert.equal(reservation(second.site),null);
    await assert.rejects(takeRunning('A','normal',sites,halted,async()=>{free(first.site);take('B','normal',sites);throw Error('boom');}),/q1: reservation changed/);
    assert.equal(reservation(second.site),null);
    free(first.site);
    await assert.rejects(takeRunning('A','normal',sites,halted,async()=>{mkdirSync(lockDir(first.site));throw Error('boom');}),/q1: reservation not released/);
    assert.equal(reservation(second.site),null);
    rmSync(lockDir(first.site),{recursive:true});
    free(first.site);
    // An unreadable reservation is passed over, shown and left exactly as it was.
    writeFileSync(busy,'{half');
    assert.match(take('A','normal',sites).skipped.join(),/q1: Unreadable reservation/);
    assert.equal(readFileSync(busy,'utf8'),'{half');
    assert.match(overview(sites)[0].use,/Unreadable reservation/);
    assert.equal(spare('qa3',sites),undefined);
    assert.throws(()=>take('B','normal',sites),/unusable: q1: Unreadable[^]*q2 is used by A/);
    free(second.site);
    assert.equal(spare('qa3',sites).name,'q2');
    rmSync(join(first.site,'wp-content'),{recursive:true});writeFileSync(join(first.site,'wp-content'),'x');
    assert.match(take('A','normal',sites).skipped.join(),/q1: E/);
    free(second.site);
    const stuck=()=>writeFileSync(join(lock,'x'),'x');
    assert.throws(()=>change(second.site,()=>{stuck();throw Error('write failed');}),/write failed\. Also could not clear the lock/);
    rmSync(lock,{recursive:true});
    assert.throws(()=>change(second.site,stuck),/lock stayed/);
    rmSync(lock,{recursive:true});
    await assert.rejects(takeRunning('A','normal',[second],{q2:'halted'},async()=>{
      writeFileSync(busyFile(second.site),'{half');throw Error('did not start');
    }),/did not start\. The reservation was not released: Unreadable reservation/);
  } finally { rmSync(dir,{recursive:true}); }
});
test('a broken QA marker is reported and that site is never touched',()=>{
  const dir=temp();
  try {
    const [q1,q2]=qaSites(dir,['q1/app/public','q2/app/public']), file=join(q1.site,'wp-content/ur-qa-site.json'), sitesFile=join(dir,'sites.json');
    writeFileSync(sitesFile,JSON.stringify(Object.fromEntries(['q1','q2'].map(n=>[n,{id:n,name:n,domain:n+'.local',path:join(dir,n)}]))));
    for(const text of ['{half','','null','[]','{"stable":"no"}']) {
      writeFileSync(file,text);
      const list=listSites(sitesFile);
      assert.match(list[0].error,/Unreadable QA marker/,text);
      assert.deepEqual(list.map(s=>s.qa),[false,true]);
      assert.match(overview(list)[0].error,/Unreadable QA marker/);
      const taken=take('A','normal',list);
      assert.equal(taken.site,q2.site);
      assert.match(taken.skipped.join(),/q1: Unreadable QA marker/);
      free(q2.site);
      assert.throws(()=>take('A','normal',[list[0]]),/No QA site yet[^]*Unreadable QA marker/);
      for(const touch of [()=>claim(q1.site),()=>claim(q1.site,true),()=>install(q1.site,'user-registration',dir),()=>free(q1.site)])
        assert.throws(touch,/Unreadable QA marker/);
      assert.equal(readFileSync(file,'utf8'),text);
      assert.equal(reservation(q1.site),null);
    }
    // One that breaks after the list was read is still not reserved.
    writeFileSync(file,'\uFEFF{}');
    const list=listSites(sitesFile);
    assert.equal(list[0].kind,'normal');
    writeFileSync(file,'{half');
    assert.equal(take('A','normal',list).site,q2.site);
    assert.equal(reservation(q1.site),null);
  } finally { rmSync(dir,{recursive:true}); }
});
test('the stable site holds released versions only',()=>{
  const dir=temp(), build=join(dir,'build'), local=join(dir,'sites.json');
  try {
    mkdirSync(build);writeFileSync(join(build,'own.php'),'<?php');
    const paths={};
    for(const name of ['qa','qa-stable']) {const site=paths[name]=join(dir,name,'app/public');wpFolder(site);claim(site,name==='qa-stable');}
    writeFileSync(local,JSON.stringify(Object.fromEntries(Object.keys(paths).map(name=>[name,{name,domain:name+'.local',path:join(dir,name)}]))));
    claim(paths['qa-stable']);
    const sites=listSites(local);
    assert.equal(take('PR-1','normal',sites).use,'qa@PR-1');
    assert.throws(()=>take('PR-2','normal',sites),/busy/);
    assert.equal(take('PR-2','stable',sites).use,'qa-stable@PR-2');
    assert.throws(()=>install(paths['qa-stable'],'user-registration',build),/released versions only/);
    assert.throws(()=>release(paths.qa,[]),/not the stable site/);
    const calls=[], slug='user-registration';
    const run=(_,args)=>{
      calls.push(args.slice(1).join(' '));
      return args[1]==='list'?'[{"name":"user-registration-pro","status":"active"}]':'5.0';
    };
    assert.equal(release(paths['qa-stable'],[slug],run)[slug],'5.0');
    assert.deepEqual(calls.slice(1),['install '+slug+' --force','deactivate '+slug+'-pro','activate '+slug,'is-active '+slug,'get '+slug+' --field=version']);
  } finally { rmSync(dir,{recursive:true}); }
});
test('unquoted CRLF exports',()=>{
  assert.deepEqual(parseEnvrc('export X=php\r\nexport PATH=C:/bin:$PATH\r\n'),{env:{X:'php'},dirs:['C:/bin']});
});
test('quoted Windows paths in Local exports',()=>{
  const {env,dirs}=parseEnvrc('# note\nexport PHPRC="C:/run/php"\r\nexport PATH="C:/mysql/bin:$PATH"\nexport PATH="C:/php 8/bin:$PATH"\n');
  assert.deepEqual(env,{PHPRC:'C:/run/php'});
  assert.deepEqual(dirs,['C:/php 8/bin','C:/mysql/bin']);
});
test('missing proof never produces a reassuring headline or hides a bad exclusion',()=>{
  const render=c=>report({...run(),cases:[row(c)]},'a');
  for(const c of [{evidence:''},{result:'FAIL'},{build:'old'},{result:'NOT TESTED'}])
    assert.match(render(c),/New regression:\*\* Not known yet/);
  for(const change of [{product:''},{scope:[]},{product:'Other'},{scope:['other']},{reason:''},{build:'old'}]){
    const text=render({required:false,result:'N/A',reason:'absent',...change});
    assert.match(text,/Unverified/);
    assert.match(text,/Still to check/);
  }
  assert.match(render({reported:true}),/bug was not reproduced without this change/);
  assert.equal(verdictOf({...run(),cases:[row({reported:true})]}),'INCOMPLETE');
});
test('one old bug seen in two cases stays an old bug',()=>{
  const r=run(), proof=allProof;
  r.cases.push(row({...old,baseEvidence:'one'}),row({...old,id:'OLD-2',baseEvidence:'two'}));
  r.findings=[{type:'existing',key:'OLD',confirmed:true,build:'a',baseEvidence:'one'}];
  assert.equal(verdictOf(r,proof),'PASS');
});
test('an old-bug claim without base proof is left open, not blamed on the change',()=>{
  const claim=(extra={},more={})=>({...run(),cases:[...run().cases,row({...old,...extra})],
    findings:[{key:'OLD',type:'existing',confirmed:true,build:'a',baseEvidence:'base'}],...more});
  const none={found:()=>true,verifyBase:()=>false}, passes={found:()=>true,verifyBase:(r,c,result)=>result==='PASS'};
  const open=gate(claim(),'a',none);
  assert.equal(open.verdict,'INCOMPLETE');
  assert.deepEqual(open.failures,[]);
  assert.equal(open.gaps.length,1);
  assert.match(open.gaps[0],/older bug without proof/);
  assert.equal(verdictOf(claim({baseEvidence:undefined}),none),'INCOMPLETE');
  assert.match(report(claim(),'a',none),/New regression:\*\* Not known yet[^]*failed \(old or new\?\)/);
  assert.equal(verdictOf(claim(),passes),'FAIL');
  assert.equal(verdictOf(claim({required:true}),none),'FAIL');
  assert.equal(verdictOf(claim({finding:'none'}),none),'FAIL');
  const r=run();
  r.cases.push(row({id:'F-RA-X',test:'Reactivate after upgrade',result:'NEEDS CLARIFICATION'}));
  assert.match(gate(r,'a').gaps.join(),/F-RA-X: waiting for an answer/);
  const text=report(r,'a');
  assert.match(text,/- Test 2: Reactivate after upgrade: waiting for an answer/);
  assert.doesNotMatch(text,/F-RA-X/);
});
test('a failure that observed the expected value is a contradiction, not a defect',()=>{
  const same={id:'B',result:'FAIL',confirmed:true,finding:'k',actual:'saved',noBaseline:'new screen'};
  const seen=(cases,type='ui-blocker')=>({...run(),cases:[...run().cases,...cases.map(row)],findings:[{key:'k',type,confirmed:true,build:'a'}]});
  const children=r=>actions(r,'a').filter(x=>x.action==='child').length;
  for(const type of ['ui-blocker','regression','incomplete','security','existing']) {
    const r=seen([same],type);
    assert.equal(verdictOf(r,allProof),'INCOMPLETE',type);
    assert.equal(gate(r,'a',allProof).gaps.length,1,type);
  }
  assert.match(gate(seen([same]),'a').gaps.join(),/what was seen is what was expected/);
  assert.equal(children(seen([same])),0);
  // A real failure still counts, whether it backs the same finding or none.
  const real={...same,id:'C',actual:'lost'};
  assert.equal(verdictOf(seen([same,real])),'FAIL');
  assert.equal(children(seen([same,real])),1);
  const other=seen([same,{...real,finding:undefined}]);
  assert.equal(verdictOf(other),'FAIL');
  assert.equal(children(other),0);
});
test('a retest clears an earlier failure only as strongly as it has to',()=>{
  const failed={id:'O1',required:false,reason:'extra',result:'FAIL',confirmed:true,finding:'k',build:'z',supersededBy:'O2'};
  const retest=(before={},after={})=>({...run(),cases:[...run().cases,row({...failed,...before}),row({id:'O2',required:false,reason:'retest',...after})],
    findings:[{key:'k',type:'incomplete',confirmed:true,build:'z'}]});
  assert.equal(verdictOf(retest()),'PASS');
  assert.equal(verdictOf(retest({},{required:true})),'PASS');
  assert.equal(verdictOf(retest({required:true},{required:true})),'PASS');
  assert.match(report(retest(),'a'),/\*\*2 tests:\*\* 2 passed/);
  for(const after of [{result:'NOT TESTED'},{result:'FAIL',confirmed:true},{evidence:''},{method:'mock'},{build:'z'},{product:'Pro'},{scope:['other']},{steps:'other'},{expected:'other'},{kind:'upgrade'}])
    assert.notEqual(verdictOf(retest({},after)),'PASS',JSON.stringify(after));
  for(const before of [{required:true},{material:true},{reported:true},{real:true}])
    assert.notEqual(verdictOf(retest(before)),'PASS',JSON.stringify(before));
  assert.notEqual(verdictOf(retest({real:true,method:'api'},{real:true,method:'api'})),'PASS');
  assert.notEqual(verdictOf(retest(),{found:()=>true,verifyPass:(r,c)=>c.id==='O2'?'stale install':undefined}),'PASS');
});
test('a finding that blocks a run of passing tests is shown under the summary',()=>{
  const finding={key:'no-export',type:'incomplete',confirmed:true,build:'a',note:'The CSV export is missing.'};
  const r={...run(),cases:[row({reported:true})],findings:[finding]};
  const show=(change={},cases=r.cases)=>report({...r,cases,findings:[{...finding,...change}]},'a',allProof);
  assert.match(show(),/fixed:\*\* Yes[^]*merge:\*\* No[^]*1 passed\n\n### Problems that block this change\n\n- \*\*Requirement not met:\*\* The CSV export is missing\./);
  assert.match(show({note:''}),/no-export \(no explanation recorded\)/);
  assert.doesNotMatch(show({},[...r.cases,row({id:'B',result:'FAIL',confirmed:true,finding:'no-export'})]),/Problems that block this change/);
  for(const change of [{confirmed:false},{build:'z'},{type:'suggestion'}]) assert.doesNotMatch(show(change),/Problems that block this change/);
});
test('a reported bug that is still not fixed gets its own sub-issue',()=>{
  const failed={reported:true,result:'FAIL',confirmed:true,finding:'still'};
  const r={...run(),cases:[row(failed)],findings:[{key:'still',type:'incomplete',confirmed:true,build:'a'}]};
  const children=(change={},over={})=>actions({...r,cases:[row({...failed,...change})],...over},'a').filter(x=>x.action==='child').map(x=>x.key);
  assert.deepEqual(children(),['still']);
  // Any number of reproductions of one finding is one sub-issue. Without a finding, none, and it says so.
  const many=extra=>({...r,cases:[row(failed),row({...failed,id:'B',product:'Pro',...extra})]});
  const filed=x=>actions(x,'a').filter(a=>a.action==='child').map(a=>a.key);
  assert.deepEqual(filed(many({})),['still']);
  assert.deepEqual(filed(many({finding:undefined})),['still']);
  assert.match(gate(many({finding:undefined}),'a').gaps.join(),/B: the reported bug still happens\. Describe it/);
  for(const change of [{finding:undefined},{finding:'typo'}]) assert.deepEqual(children(change,{findings:[]}),[],JSON.stringify(change));
  assert.deepEqual(filed({...many({finding:undefined}),cases:[row({...failed,finding:undefined}),row({...failed,id:'B',finding:undefined})]}),[]);
  // The test and its finding must agree on what is confirmed.
  const finding=r.findings[0];
  for(const findings of [[{...finding,confirmed:false}],[finding,{...finding,confirmed:false}],[{...finding,confirmed:undefined}]]) {
    assert.deepEqual(children({},{findings}),[],JSON.stringify(findings));
    assert.match(gate({...r,findings},'a').gaps.join(),/Decide whether this is a real bug \(still\)/);
  }
  assert.deepEqual(children({confirmed:false}),[]);
  for(const type of ['regression','ui-blocker','existing']) assert.deepEqual(children({},{findings:[{...finding,type,confirmed:false}]}),[],type);
  // Other missing criteria stay in the parent report, and weak or private proof files nothing.
  for(const change of [{reported:false},{confirmed:false},{evidence:''},{actual:'saved'},{result:'PASS'}]) assert.deepEqual(children(change),[],JSON.stringify(change));
  assert.deepEqual(children({},{mode:'pre'}),[]);
  assert.deepEqual(children({},{security:true}),[]);
});
test('a retest closes the sub-issue of a fixed bug and only that one',()=>{
  const old=row({id:'old',result:'FAIL',confirmed:true,build:'old',finding:'bug',supersededBy:'A'});
  const finding={key:'bug',type:'regression',confirmed:true,build:'old',issue:'#12'};
  const closed=(cases=[],f={})=>{const r=run();r.cases.push(old,...cases);r.findings=[{...finding,...f}];return actions(r,'a').filter(x=>x.action==='close').map(x=>x.issue);};
  assert.deepEqual(closed(),['#12']);
  // Not fixed everywhere, never filed, or not a bug QA filed under the parent: stays open.
  assert.deepEqual(closed([row({id:'B',result:'FAIL',confirmed:true,finding:'bug'})]),[]);
  assert.deepEqual(closed([row({id:'B',result:'NOT TESTED',finding:'bug'})]),[]);
  assert.deepEqual(closed([{...old,id:'old-pro',product:'Pro',supersededBy:undefined}]),[]);
  assert.deepEqual(closed([],{issue:undefined}),[]);
  assert.deepEqual(closed([],{type:'existing'}),[]);
});
test('material risks cannot be waived and suggestions cannot excuse failures',()=>{
  const r=run();
  r.cases.push(row({id:'extra',material:true,required:false,reason:'may double charge',result:'BLOCKED'}));
  assert.equal(verdictOf(r),'INCOMPLETE');
  r.cases[1]=row(old);
  r.findings=[{key:'OLD',type:'suggestion',confirmed:true,build:'a'}];
  assert.equal(verdictOf(r),'FAIL');
});
test('a known risk without a finished test never passes',()=>{
  const leftover={risk:'an old renewal marker gives a second period',source:'code review',cases:['L']};
  const known=(cases,risk=leftover)=>{const r=run();r.risks.push(risk);r.cases.push(...cases);return r;};
  assert.equal(verdictOf(known([row({id:'L'})])),'PASS');
  // Neither a missing test nor an optional one that was skipped or passed closes a risk.
  for(const cases of [[],[row({id:'L',result:'NOT TESTED'})],
    [row({id:'L',required:false,result:'NOT TESTED',reason:'reviewer called it non-blocking'})],
    [row({id:'L',required:false,reason:'optional'})]]) {
    const result=gate(known(cases),'a');
    assert.equal(result.verdict,'INCOMPLETE');
    assert.match(result.gaps.join('\n'),/Risk not tested yet: an old renewal marker/);
    assert.deepEqual(result.finish,['L']);
  }
  for(const bad of [{...leftover,cases:[]},{...leftover,source:'somewhere'},{...leftover,risk:''},null])
    assert.equal(verdictOf(known([row({id:'L'})],bad)),'INCOMPLETE',JSON.stringify(bad));
  for(const risks of [undefined,[],'none']) assert.equal(verdictOf({...run(),risks}),'INCOMPLETE');
  // A failed test answers the risk: the verdict is FAIL and nothing is left to check for it.
  const failed=gate(known([row({id:'L',result:'FAIL',actual:'two periods',confirmed:true})]),'a');
  assert.equal(failed.verdict,'FAIL');
  assert.doesNotMatch(failed.gaps.join(),/Risk not tested/);
  const ruledOut=row({id:'L',required:false,result:'N/A',reason:'no renewals in this edition'});
  assert.equal(verdictOf(known([ruledOut])),'PASS');
  assert.equal(verdictOf(known([{...ruledOut,evidence:''}])),'INCOMPLETE');
  // A security risk keeps the whole run private, like a security case does.
  for(const security of [true,'uncertain']) {
    const hidden=known([row({id:'L'})],{...leftover,security});
    assert.equal(privateRun(hidden),true);
    assert.deepEqual(actions(hidden,'a'),[]);
  }
  // A retest closes the risk its earlier failure was linked to.
  const before=row({id:'L',result:'FAIL',confirmed:true,build:'old',supersededBy:'L2'});
  assert.equal(verdictOf(known([before,row({id:'L2'})])),'PASS');
  // An optional retest does not, and an open one is what is still owed.
  assert.equal(verdictOf(known([{...before,required:false,reason:'optional'},row({id:'L2',required:false,reason:'optional'})])),'INCOMPLETE');
  const waiting=gate(known([before,row({id:'L2',result:'BLOCKED',ask:'a key',tried:'the sandbox'})]),'a');
  assert.deepEqual([waiting.askUser.map(a=>a.case),waiting.finish],[['L2'],[]]);
  assert.match(report(known([row({id:'L',test:'Buy the plan again',result:'NOT TESTED'})]),'a'),/Risk not tested yet: an old renewal marker[^\n]*Buy the plan again/);
});
test('high impact changes and releases need an independent challenge, and its risks tested',()=>{
  assert.equal(verdictOf({...run(),impact:'high'}),'INCOMPLETE');
  const critical={...run(),impact:'critical'};
  assert.equal(verdictOf(critical),'INCOMPLETE');
  critical.challenge='challenge.md';
  assert.equal(verdictOf(critical),'INCOMPLETE');
  critical.risks.push({risk:'a double click charges twice',source:'challenger',cases:['A']});
  assert.equal(verdictOf(critical),'PASS');
  assert.equal(verdictOf({...critical,review:'challenge.md'}),'INCOMPLETE');
  assert.equal(verdictOf(critical,{found:name=>name!=='challenge.md'}),'INCOMPLETE');
  for(const impact of [undefined,'payments']) assert.equal(verdictOf({...run(),impact}),'INCOMPLETE');
});
test('an open test either asks for one exact thing or is still to be finished',()=>{
  const r=run();
  r.cases.push(row({id:'K',result:'BLOCKED',ask:'Mollie test API key',tried:'Looked in keys.json'}),
    row({id:'L',result:'BLOCKED',ask:'Mollie test API key'}),row({id:'M',result:'NOT TESTED'}));
  const result=gate(r,'a');
  assert.equal(result.verdict,'INCOMPLETE');
  assert.deepEqual(result.askUser,[{case:'K',ask:'Mollie test API key',tried:'Looked in keys.json'}]);
  assert.deepEqual(result.finish,['L','M']);
  // A result that is not proven yet is unfinished work too.
  const loose=run();
  loose.cases.push(row({id:'B',result:'FAIL',actual:'lost'}),row({id:'C',evidence:''}));
  assert.deepEqual(gate(loose,'a').finish,['B','C']);
  assert.deepEqual([gate(run(),'a').askUser,gate(run(),'a').finish],[[],[]]);
});
const shot=n=>'https://github.com/user-attachments/assets/'+String(n).repeat(8)+'-aaaa-bbbb-cccc-123456789abc';
const broken={id:'X',test:'Buy the plan again',steps:'Leave a renewal unpaid. Delete the subscription. Buy the plan again.',expected:'one month',actual:'two months',
  result:'FAIL',confirmed:true,finding:'double',evidenceCaption:'Two months given',evidenceUrl:shot(1),beforeUrl:shot(2)};
const doubled={key:'double',type:'regression',confirmed:true,build:'a',title:'One payment gives two periods',note:'A returning member gets a free month.',issue:'#77'};
const regressed={found:()=>true,verifyBase:(r,c,result)=>c.finding?result==='PASS':true};
test('a failed round leads with each bug once, its picture and its sub-issue',()=>{
  const r={...run(),round:2,summary:'Renewals work, buying again does not.',tested:'#5 at `abc`',products:['Free','Pro'],previousReport:'https://github.com/o/r/issues/1#issuecomment-9',
    cases:[row({}),row({id:'P',product:'Pro'}),row(broken),row({...broken,id:'Y',product:'Pro',evidenceUrl:shot(3)})],findings:[doubled]};
  const text=report(r,'a',regressed), visible=text.replace(/<details>[^]*?<\/details>/g,'');
  assert.match(text,/^## QA round 2: ❌ FAIL\n\nRenewals work, buying again does not\.\n\nFollows \[the last round\]/);
  assert.match(visible,/\*\*1\. One payment gives two periods\*\* · #77 · Free and Pro\n\nA returning member gets a free month\./);
  assert.doesNotMatch(visible,/\*\*2\. /);
  assert.match(visible,/\| Without this change \| With this change \|/);
  // One picture pair in view, the other edition folded away, and nothing twice.
  assert.equal((visible.match(/user-attachments/g)||[]).length,2);
  assert.equal(text.split(shot(3)).length,2);
  assert.match(text,/<summary>More screenshots \(1\)<\/summary>/);
  assert.match(text,/Next:\*\* Fix #77 on the same PR\. Then QA tests round 3\.$/);
  // GitHub would link "#2" to an unrelated issue.
  assert.doesNotMatch(text,/#[1-4]\b(?!\d)/);
});
test('a pass stays short, with one picture of the fixed bug in view',()=>{
  const cases=Array.from({length:12},(_,i)=>row({id:'T'+i,test:'Case '+i,purpose:'why',evidenceCaption:'Shot '+i,evidenceUrl:shot((i%9)+1).replace('aaaa','aaa'+i.toString(16)),...(i?{}:{reported:true})}));
  const text=report({...run(),round:1,cases},'a',allProof), visible=text.replace(/<details>[^]*?<\/details>/g,'');
  assert.equal((visible.match(/!\[/g)||[]).length,1);
  assert.match(text,/More screenshots \(11\)/);
  assert.ok(visible.length<2500,visible.length+' characters in view');
  assert.doesNotMatch(visible,/\| !\[/);
});
test('nothing that differs between editions, or still blocks, is left out',()=>{
  const two=(over={})=>({...run(),round:1,products:['Free','Pro'],cases:[row({}),row({id:'P',product:'Pro'}),row(broken),row({...broken,id:'Y',product:'Pro',actual:'fatal error',...over})],findings:[doubled]});
  assert.match(report(two(),'a',regressed),/Actual:\*\* Free: two months; Pro: fatal error/);
  assert.match(report(two(),'a',regressed),/Free: [^|]*two months[^|]* Pro: [^|]*fatal error/);
  // Same name but other steps is another test.
  assert.match(report(two({steps:'Use a team plan.'}),'a',regressed),/\| 3 \| Buy the plan again \| – \| ❌ Fail/);
  const more=two(); more.findings=[...more.findings,{key:'csv',type:'incomplete',confirmed:true,build:'a',note:'No CSV.'}];
  assert.match(report(more,'a',regressed),/Next:\*\* Fix #77 and the other problems above on the same PR/);
  const ask=report({...run(),cases:[row({result:'BLOCKED',ask:'key in C:/Users/me',tried:'x'})]},'a');
  assert.match(ask,/waiting for access or a decision/);
  assert.doesNotMatch(ask,/C:\/Users/);
});
test('a sub-issue uses only proven failures and says honestly whether it blocks',()=>{
  const older={...doubled,type:'existing',baseEvidence:'base'}, all=allProof;
  const required={...run(),cases:[row({}),row(broken)],findings:[older]};
  assert.match(defect(required,'a','double',all).body,/older bug, but the tested work needs it/);
  assert.match(defect({...required,cases:[row({}),row({...broken,required:false,reason:'extra'})]},'a','double',all).body,/does not block the PR/);
  const mixed={...run(),cases:[row({}),row({...broken,id:'V',actual:'one month'}),row(broken)],findings:[doubled]};
  assert.match(defect(mixed,'a','double',regressed).body,/\*\*Actual\*\* \| two months/);
});
test('a retest says what happened to each bug of the last round',()=>{
  const was={...broken,build:'old',supersededBy:'X2'}, now=over=>({...run(),round:2,cases:[...run().cases,row(was),row({...broken,id:'X2',result:'PASS',actual:'one month',finding:undefined,...over})],
    findings:[{...doubled,build:'old'}]});
  assert.match(report(now(),'a',regressed),/### Since the last round\n\n\| Bug \| Now \|\n\| --- \| --- \|\n\| One payment gives two periods \(#77\) \| ✅ Fixed \|/);
  const still={...now({result:'FAIL',actual:'two months',finding:'double'})}; still.findings=[...still.findings,doubled];
  assert.match(report(still,'a',regressed),/\(#77\) \| ❌ Still happens \|/);
  still.findings=[{...doubled,build:'old'}];
  assert.match(report(still,'a',regressed),/\(#77\) \| ❌ Still happens \|/);
  assert.match(report(now({result:'NOT TESTED'}),'a',regressed),/⚪ Not retested yet/);
});
test('every bug from the change gets its own sub-issue, in progress, in one format',()=>{
  const other={...broken,id:'Z',test:'Export members',finding:'export'}, r={...run(),round:1,cases:[row({}),row(broken),row(other)],findings:[doubled,{...doubled,key:'export',title:'Export is empty'}]};
  assert.deepEqual(actions(r,'a',regressed).filter(x=>x.action==='child'),[{action:'child',key:'double',status:'In progress'},{action:'child',key:'export',status:'In progress'}]);
  const issue=defect(r,'a','double',regressed);
  assert.equal(issue.title,'Bug: One payment gives two periods');
  assert.match(issue.body,/^A returning member gets a free month\.[^]*1\. Leave a renewal unpaid\.\n2\. Delete the subscription\.\n3\. Buy the plan again\./);
  assert.match(issue.body,/\*\*Actual\*\* \| two months \|\n\| \*\*Without this change\*\* \| Works as expected \|[^]*user-attachments[^]*same PR/);
  // Nothing private, unproven or unknown can be turned into an issue.
  assert.equal(defect({...r,security:true},'a','double',regressed),undefined);
  assert.equal(defect(r,'a','double',()=>false),undefined);
  assert.equal(defect(r,'a','typo',regressed),undefined);
});
test('skill size budget',()=>{
  const skill=fileURLToPath(new URL('..',import.meta.url)), MAX_FILES=30, MAX_BYTES=180_000, MAX_KNOWLEDGE_BYTES=50_000;
  // This test file is never loaded as guidance. Git may check files out with CRLF.
  const size=f=>readFileSync(f,'latin1').replaceAll('\r\n','\n').length;
  const files=readdirSync(skill,{recursive:true}).map(f=>join(skill,f)).filter(f=>statSync(f).isFile());
  const bytes=files.filter(f=>f!==fileURLToPath(import.meta.url)).reduce((sum,f)=>sum+size(f),0), knowledge=size(join(skill,'../../../.themegrill-qa/knowledge.md'));
  const advice='Merge or remove something old. Only the owner may raise this limit.';
  assert.ok(files.length<=MAX_FILES,files.length+' files. '+advice);
  assert.ok(bytes<=MAX_BYTES,bytes+' bytes. '+advice);
  assert.ok(knowledge<=MAX_KNOWLEDGE_BYTES,'knowledge.md has '+knowledge+' bytes. '+advice);
});
test('skill files link correctly and carry valid frontmatter',()=>{
  const skill=fileURLToPath(new URL('..',import.meta.url)), docs=readdirSync(skill,{recursive:true}).filter(f=>f.endsWith('.md'));
  assert.match(readFileSync(join(skill,'SKILL.md'),'utf8'),/^---\r?\nname: urm-qa\r?\ndescription: Use when .+\r?\n---/);
  for(const doc of docs) for(const [,link] of readFileSync(join(skill,doc),'utf8').matchAll(/\]\(([^)#]+)[^)]*\)/g))
    if(!/^https?:/.test(link)) assert.ok(existsSync(join(skill,dirname(doc),link)),doc+' -> '+link);
});

test('plain-language case details distinguish local, attached and missing evidence',()=>{
  const r=run(), c=r.cases[0];
  Object.assign(c,{test:'Save profile',purpose:'Members need their updates to persist.',
    steps:'Save and reload',expected:'saved',actual:'saved',evidence:'private-path/shot.png',
    evidenceCaption:'The new name survived reload'});
  const local=report(r,'a');
  assert.match(local,/<details>\n<summary>Steps and proof for every test<\/summary>\n\n\*\*1\. Save profile\*\* · ✅ Pass/);
  assert.match(local,/Why:\*\* Members need[^]*Steps:\*\* Save and reload[^]*Expected:\*\* saved/);
  assert.match(local,/The new name survived reload \(local only\)/);
  assert.doesNotMatch(local,/private-path/);
  c.evidenceUrl='https://github.com/user-attachments/assets/12345678-aaaa-bbbb-cccc-123456789abc';
  assert.ok(report(r,'a').includes('![The new name survived reload]('+c.evidenceUrl+')\n\n*The new name survived reload*'));
  assert.doesNotMatch(report({...r,security:true},'a'),/user-attachments/);
  assert.doesNotMatch(report(r,'a',()=>false),/user-attachments|local only/);
  c.evidenceUrl='https://example.org/secret';
  Object.assign(c,{result:'FAIL',actual:'lost',confirmed:true,reason:'The old value returned.'});
  const failed=report(r,'a');
  assert.match(failed,/### Bugs to fix\n\n\*\*1\. Save profile\*\*[^]*The old value returned[^]*Actual:\*\* lost[^]*<details>/);
  assert.doesNotMatch(failed,/example.org/);
});
