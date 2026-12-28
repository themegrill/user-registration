import test from 'node:test';
import {createHash} from 'node:crypto';
import assert from 'node:assert/strict';
import {spawnSync} from 'node:child_process';
import {existsSync,mkdirSync,mkdtempSync,readdirSync,readFileSync,rmSync,statSync,writeFileSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {dirname,join} from 'node:path';
import {fileURLToPath} from 'node:url';
import {gate, actions, report} from './policy.mjs';
import {project, parseManifest, synced} from './project-pro.mjs';
import {claim, create, free, install, listSites, overview, parseEnvrc, release, reservation, reset, runningFirst, spare, states, take, wp} from './site.mjs';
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
test('every behavior needs a pass in every affected edition',()=>{
  const base=run().cases[0], r=run();
  r.products=['Free','Pro']; r.scope=['form','emails'];
  r.cases=[{...base,scope:['form','emails']},{...base,id:'B',product:'Pro',scope:['emails']}];
  assert.equal(gate(r,'a').verdict,'INCOMPLETE');
  assert.match(gate(r,'a').gaps.join(),/form in Pro/);
  const excluded={...base,id:'C',product:'Pro',scope:['form'],result:'N/A',required:false,reason:'Pro has no such form'};
  assert.equal(gate({...r,cases:[...r.cases,excluded]},'a').verdict,'PASS');
  assert.equal(gate({...r,cases:[...r.cases,{...excluded,evidence:''}]},'a').verdict,'INCOMPLETE');
  assert.equal(gate({...r,cases:[...r.cases,{...base,id:'C',product:'Pro'}]},'a').verdict,'PASS');
});
test('stale exclusions and broken replacements cannot erase coverage',()=>{
  const r=run();
  r.cases.push(row({id:'B',required:false,result:'N/A',reason:'unused',build:'old'}));
  assert.equal(gate(r,'a').verdict,'INCOMPLETE');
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
  assert.equal(gate(r,'a').verdict,'FAIL');
  assert.ok(!gate(r,'a').gaps.some(g=>g.startsWith('A FAIL')));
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
const old={id:'OLD-1',required:false,result:'FAIL',confirmed:true,reason:'fails on base too',finding:'OLD'};
const row=over=>({...run().cases[0],...over});
test('an unrelated existing bug or suggestion does not fail the assignment',()=>{
  for(const type of ['existing','suggestion']){
    const r=run(); r.cases.push(row(old)); r.findings=[{type,key:'OLD',confirmed:true,build:'a',baseEvidence:'base/fail.png'}];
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
test('projected sync needs observed Pro coverage',()=>{
  const r={...run(),sync:'projected',syncEvidence:'projection',followUp:'check merge'};
  assert.equal(gate(r,'a').verdict,'INCOMPLETE');
  r.products.push('Pro'); r.cases.push(row({id:'B',product:'Pro'}));
  assert.equal(gate(r,'a').verdict,'PASS');
});
test('an unrelated scenario cannot clear a failed case',()=>{
  for(const change of [{method:'cli'},{steps:'other'},{expected:'other'}]){
    const r=run(); r.cases.push(row({id:'old',build:'previous',result:'FAIL',supersededBy:'A',...change}));
    assert.notEqual(gate(r,'a').verdict,'PASS');
  }
});
test('private findings produce no public issue or report suggestions',()=>{
  const r=run(); r.findings=[{type:'regression',key:'private',security:true,build:'a',confirmed:true}];
  assert.equal(gate(r,'a').verdict,'FAIL');
  assert.deepEqual(actions(r,'a'),[]);
});

test('old finding needs every linked case to be retested successfully',()=>{
  const r=run();
  r.findings=[{key:'bug',build:'old',type:'regression',confirmed:true}];
  assert.equal(gate(r,'a').verdict,'INCOMPLETE');
  r.cases.push(row({id:'old',build:'old',result:'FAIL',confirmed:true,finding:'bug',supersededBy:'A'}));
  assert.equal(gate(r,'a').verdict,'PASS');
  r.cases[0].result='BLOCKED';
  assert.equal(gate(r,'a').verdict,'INCOMPLETE');
});
test('private or uncertain cases suppress remote suggestions',()=>{
  const r=run(); r.cases[0].security='uncertain';
  assert.equal(gate(r,'a').verdict,'INCOMPLETE');
  assert.deepEqual(actions(r,'a'),[]);
  r.cases[0].result='FAIL'; r.cases[0].confirmed=true;
  r.findings=[{key:'restricted',type:'existing',security:true,confirmed:true,build:'a'}];
  assert.equal(gate(r,'a').verdict,'FAIL');
});
test('existing bugs need base proof before filing',()=>{
  const bug={type:'existing',key:'OLD',confirmed:true,build:'a',baseEvidence:'base/fail.png'};
  const missing=actions({...run(),findings:[bug]},'a',e=>e!==bug.baseEvidence);
  assert.ok(!missing.some(a=>a.action==='independent'));
  const verdict=over=>{const r=run(); r.findings=[{...bug,...over}]; return gate(r,'a').verdict;};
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
  assert.equal(gate(r,'a').verdict,'PASS');
  assert.deepEqual(gate(r,'a').nonBlocking,['suggestion: tooltip']);
});
test('evidence that cannot be found does not count',()=>{
  assert.equal(gate(run(),'a',()=>false).verdict,'INCOMPLETE');
  assert.equal(gate(run(),'a',e=>e==='shot-1').verdict,'PASS');
});
test('an add-on only change does not need a Pro sync',()=>{
  const r={...run(),products:['Brevo'],cases:[row({product:'Brevo'})]};
  assert.equal(gate(r,'a').verdict,'PASS');
  r.products.push('Klaviyo');
  assert.equal(gate(r,'a').verdict,'INCOMPLETE');
});
test('CLI checks privacy and evidence',()=>{
  const dir=mkdtempSync(join(tmpdir(),'ur-qa-')), file=join(dir,'ledger.json');
  const cli=(r,id="a")=>{writeFileSync(file,JSON.stringify(r)); const p=spawnSync(process.execPath,[fileURLToPath(new URL('./qa.mjs',import.meta.url)),'gate',file,id],{encoding:'utf8'}); return {code:p.status,...JSON.parse(p.stdout)};};
  try {
    assert.equal(cli(run()).verdict,'INCOMPLETE');
    writeFileSync(join(dir,'shot-1'),'x');
    const r=run();
    const plugin={file:'user-registration/main.php',code:'a'.repeat(64)};
    Object.assign(r,{target:'PR',requirements:'save',plugins:{Free:plugin},review:'review.txt'});
    const save=(name,data)=>writeFileSync(join(dir,name),JSON.stringify(data));
    save('plan.json',r);
    const hash=createHash('sha256').update(JSON.stringify(r)).digest('hex');
    r.before=r.after=hash;
    Object.assign(r.cases[0],{build:hash,before:'before.json',after:'after.json',actual:'saved'});
    save('review.txt','checked');
    const snap={plugins:{[plugin.file]:{active:true,code:plugin.code}}};
    for(const name of ['before.json','after.json']) save(name,snap);
    const check=()=>cli(r,hash).verdict;
    assert.equal(check(),'PASS');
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
    assert.equal(cli({...r,mode:'release',major:false},hash).verdict,'HOLD');
    save('after.json',{plugins:{[plugin.file]:{active:true,code:'b'.repeat(64)}}});
    assert.equal(check(),'INCOMPLETE');
    save('after.json',snap);
    save('plan.json',{...r,target:'other'});
    assert.equal(check(),'INCOMPLETE');
    const release={...r,mode:'release',major:true,previous:{Free:'1'},approval:'approved',
      cases:[{...r.cases[0],kind:'fresh'},{...r.cases[0],id:'B',kind:'upgrade',from:'1'}]};
    save('plan.json',release);
    const id=createHash('sha256').update(JSON.stringify(release)).digest('hex');
    release.before=release.after=release.approvedBuild=id;
    for(const c of release.cases) c.build=id;
    assert.equal(cli(release,id).verdict,'GO');
    assert.equal(cli({...release,scope:more.scope,cases:[...release.cases,{...extra,build:id}]},id).verdict,'HOLD');
    assert.equal(cli({...release,major:false,approval:''},id).verdict,'HOLD');
    const hidden=cli({...run(),security:'uncertain'});
    assert.equal(hidden.doNotPublish,true);
    assert.ok(hidden.gaps.includes('Resolve private review'));
    assert.deepEqual(hidden.proposedActionsOnly,[]);
  } finally { rmSync(dir,{recursive:true}); }
});
test('the report shows a result for every case',()=>{
  const base=run().cases[0], old={...base,id:'old',build:'z',result:'FAIL',supersededBy:'A'};
  const r={...run(),products:['Free','Pro'],cases:[old,{...base,test:'Save | reload'},{...base,id:'B',product:'Pro',result:'FAIL',confirmed:true,actual:'lost\nafter reload'},{...base,id:'C',required:false,result:'NOT TESTED',actual:'',reason:'needs a key'},{...base,id:'D',result:undefined}]};
  const text=report(r,'a');
  assert.match(text,/QA result: ❌ FAIL/);
  assert.match(text,/\*\*4 tests:\*\* 1 passed, 1 failed, 2 not tested/);
  assert.match(text,/\| 1 \| Save \\\| reload \| Free \| ✅ Pass \| saved after reload \|/);
  assert.match(text,/\| 2 \| submit \| Pro \| ❌ Fail \| lost after reload \|/);
  assert.match(text,/⚪ Not tested \| needs a key/);
  assert.equal(text.split('\n').filter(l=>/^\| \d/.test(l)).length,4);
  assert.match(report(run(),'a'),/QA result: ✅ PASS[^]*\| # \| Test \| Result \| What happened \|/);
});
test('the report answers fixed, regression and merge, marks old bugs and leaves out proven exclusions',()=>{
  const base=run().cases[0], reported={...base,reported:true};
  const ready=report({...run(),cases:[reported]},'a');
  assert.match(ready,/Reported bug fixed:\*\* Yes[^]*New regression:\*\* None found[^]*Ready to merge:\*\* Yes/);
  assert.doesNotMatch(report(run(),'a'),/Reported bug fixed/);
  const unfixed=report({...run(),cases:[{...reported,result:'FAIL',confirmed:true,reason:'Still charges'}]},'a');
  assert.match(unfixed,/Reported bug fixed:\*\* No[^]*Ready to merge:\*\* No[^]*Still charges \(seen: saved after reload\)/);
  const broke=report({...run(),findings:[{key:'lost-form',type:'regression',confirmed:true,build:'a'}]},'a');
  assert.match(broke,/New regression:\*\* Yes: lost-form/);
  const r={...run(),products:['Free','Pro'],findings:[{key:'OLD',type:'existing',confirmed:true,baseEvidence:'base'}],
    cases:[reported,{...base,id:'B',product:'Pro'},row(old),{...base,id:'C',product:'Free',scope:['form'],required:false,result:'N/A',reason:'Needs Pro'}]};
  const text=report(r,'a');
  assert.match(text,/1 failed \(old bug\)/);
  assert.match(text,/⚠️ Old bug \| fails on base too \(seen: saved after reload\)/);
  assert.doesNotMatch(text,/Needs Pro|Does not apply/);
  assert.match(report({...run(),mode:'pre'},'a'),/Ready to send to code review:/);
  assert.match(report(r,'a',()=>false),/Unverified \| Needs Pro/);
  assert.match(report({...run(),cases:[reported],findings:[{key:reported.id,type:'incomplete',confirmed:true,build:'a'}]},'a'),/fixed:\*\* Yes/);
  assert.match(report({...run(),cases:[row({result:'NOT TESTED'})]},'a'),/regression:\*\* Not determined/);
  assert.match(gate({...run(),cases:[{...reported,required:false}]},'a').gaps.join(),/reported case must be required/);
  const unproven=report({...run(),cases:[{...reported,result:'FAIL'}]},'a');
  assert.match(unproven,/Reported bug fixed:\*\* Not proven/);
  assert.match(report({...run(),cases:[{...base,result:'FAIL',confirmed:true}]},'a'),/New regression:\*\* Not determined/);
  assert.match(text,/Tests for this change[^]*\| 1 \|[^]*Older bugs[^]*\| 3 \|/);
});
test('proposed actions use the same evidence check as the verdict',()=>{
  const none=()=>false;
  assert.equal(gate(run(),'a',none).verdict,'INCOMPLETE');
  assert.equal(actions(run(),'a',none).at(-1).status,'QA review');
  assert.match(readFileSync(new URL('./qa.mjs',import.meta.url),'utf8'),/actions\(r,b,proof,result\)/);
});
test('proof for an old bug and for an exclusion must exist too',()=>{
  const found=e=>e==='shot-1', bug={...run(),findings:[{key:'OLD',type:'existing',confirmed:true,build:'a',baseEvidence:'nope.png'}]};
  assert.notEqual(gate(bug,'a',found).verdict,'PASS');
  bug.findings[0].baseEvidence='shot-1';
  assert.equal(gate(bug,'a',found).verdict,'PASS');
  const na=run(); na.cases.push({id:'N',required:false,result:'N/A',reason:'not affected',evidence:'nope.png'});
  assert.equal(gate(na,'a',found).verdict,'INCOMPLETE');
});
test('any security value except false stays private',()=>{
  for(const security of ['true','yes','unsure',1]) {
    const r={...run(),security};
    assert.deepEqual(actions(r,'a'),[]);
    assert.equal(gate(r,'a').verdict,'INCOMPLETE');
  }
  assert.equal(gate({...run(),security:false},'a').verdict,'PASS');
});
test('an unknown result word never passes',()=>{
  const r=run(); r.cases.push({...r.cases[0],id:'B',required:false,reason:'extra',result:'fail',confirmed:true});
  assert.equal(gate(r,'a').verdict,'INCOMPLETE');
});
test('QA ownership and working copy guards',()=>{
  const dir=mkdtempSync(join(tmpdir(),'ur-qa-')), site=join(dir,'app/public'), plugins=join(site,'wp-content/plugins'), build=join(dir,'build');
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
test('create only new QA sites',async()=>{
  const sites=[{name:'QA2',site:'x',qa:true}];
  for(const name of [undefined,'shop','qa-shop','../qa3','QA3']) await assert.rejects(create(name,'subdir',sites),/Name it qa/);
  await assert.rejects(create('qa2','subdir',sites),/already exists/);
  await assert.rejects(create('qa-ms','other',sites),/subdir or subdomain/);
});
test('runs never share a QA site',()=>{
  const dir=mkdtempSync(join(tmpdir(),'ur-qa-'));
  try {
    const sites=['own','qa','qa2'].map(name=>{const site=join(dir,name);mkdirSync(join(site,'wp-content/plugins'),{recursive:true});writeFileSync(join(site,'wp-load.php'),'');return {name,site,kind:'normal'};});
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
  const dir=mkdtempSync(join(tmpdir(),'ur-qa-'));
  try {
    mkdirSync(join(dir,'wp-content/plugins'),{recursive:true});writeFileSync(join(dir,'wp-load.php'),'');writeFileSync(join(dir,'own.php'),'<?php');claim(dir);take('PR-1','normal',[{name:'qa',site:dir,qa:true,kind:'normal'}]);
    const p=spawnSync(process.execPath,[fileURLToPath(new URL('./site.mjs',import.meta.url)),'install',dir+'@PR-1','user-registration'],{cwd:dir,encoding:'utf8'});
    assert.equal(p.status,1);
    assert.match(p.stderr,/Give the folder/);
    assert.ok(!existsSync(join(dir,'wp-content/plugins/user-registration')));
  } finally { rmSync(dir,{recursive:true}); }
});
test('only the run that reserved a site can work on it',()=>{
  const dir=mkdtempSync(join(tmpdir(),'ur-qa-')), build=join(dir,'build'), site=join(dir,'site');
  try {
    mkdirSync(join(site,'wp-content/plugins'),{recursive:true});writeFileSync(join(site,'wp-load.php'),'');mkdirSync(build);writeFileSync(join(build,'own.php'),'<?php');claim(site);
    const cli=(...args)=>spawnSync(process.execPath,[fileURLToPath(new URL('./site.mjs',import.meta.url)),...args],{encoding:'utf8'});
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
  const dir=mkdtempSync(join(tmpdir(),'ur-qa-'));
  try {
    const sites=['qa','qa2'].map(name=>{const site=join(dir,name);mkdirSync(join(site,'wp-content/plugins'),{recursive:true});writeFileSync(join(site,'wp-load.php'),'');claim(site);return {id:name,name,site,qa:true,kind:'normal'};});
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
    assert.deepEqual(await states(async()=>{throw Error('closed');}),{});
  } finally { rmSync(dir,{recursive:true}); }
});
test('the stable site holds released versions only',()=>{
  const dir=mkdtempSync(join(tmpdir(),'ur-qa-')), build=join(dir,'build'), local=join(dir,'sites.json');
  try {
    mkdirSync(build);writeFileSync(join(build,'own.php'),'<?php');
    const paths={};
    for(const name of ['qa','qa-stable']) {const site=paths[name]=join(dir,name,'app/public');mkdirSync(join(site,'wp-content/plugins'),{recursive:true});writeFileSync(join(site,'wp-load.php'),'');claim(site,name==='qa-stable');}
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
test('skill size budget',()=>{
  const skill=fileURLToPath(new URL('..',import.meta.url)), MAX_FILES=30, MAX_BYTES=150_000, MAX_KNOWLEDGE_BYTES=50_000;
  const files=readdirSync(skill,{recursive:true}).map(f=>join(skill,f)).filter(f=>statSync(f).isFile());
  const bytes=files.reduce((sum,f)=>sum+statSync(f).size,0), knowledge=statSync(join(skill,'../../../.themegrill-qa/knowledge.md')).size;
  const advice='Merge or remove something old. Only the owner may raise this limit.';
  assert.ok(files.length<=MAX_FILES,files.length+' files. '+advice);
  assert.ok(bytes<=MAX_BYTES,bytes+' bytes. '+advice);
  assert.ok(knowledge<=MAX_KNOWLEDGE_BYTES,'knowledge.md has '+knowledge+' bytes. '+advice);
});
test('skill files link correctly and carry valid frontmatter',()=>{
  const skill=fileURLToPath(new URL('..',import.meta.url)), docs=readdirSync(skill,{recursive:true}).filter(f=>f.endsWith('.md'));
  assert.match(readFileSync(join(skill,'SKILL.md'),'utf8'),/^---\r?\nname: ur-qa\r?\ndescription: Use when .+\r?\n---/);
  for(const doc of docs) for(const [,link] of readFileSync(join(skill,doc),'utf8').matchAll(/\]\(([^)#]+)[^)]*\)/g))
    if(!/^https?:/.test(link)) assert.ok(existsSync(join(skill,dirname(doc),link)),doc+' -> '+link);
});
