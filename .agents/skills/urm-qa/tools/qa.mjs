import {execFileSync} from 'node:child_process';
import {readFileSync,readdirSync,existsSync,realpathSync,statSync,writeFileSync} from 'node:fs';
import {resolve,join,basename,dirname,relative,isAbsolute} from 'node:path';
import {createHash} from 'node:crypto';
import {gate,actions,defect,privateRun,report, impacts, needsChallenge} from './policy.mjs';
import {parseManifest,synced} from './project-pro.mjs';
const [cmd,a,b,c]=process.argv.slice(2);
const json=p=>JSON.parse(readFileSync(p,'utf8').replace(/^\uFEFF/,''));
const output=o=>console.log(JSON.stringify(o,null,2));
const exec=(file,args,cwd)=>execFileSync(file,args,{cwd,encoding:'utf8',maxBuffer:64*1024*1024,windowsHide:true}).trimEnd();
const git=(root,...args)=>exec('git',args,root);
const sha=(root,ref)=>git(root,'rev-parse','--verify','--end-of-options',ref+'^{commit}');
const lines=s=>s?s.split(/\r?\n/):[];
const hash=p=>createHash('sha256').update(readFileSync(p)).digest('hex');
function inventory(dir) {
  return readdirSync(dir,{withFileTypes:true}).filter(e=>e.isDirectory()&&/^user-registration(?:-|$)/.test(e.name)).map(e=>{
    const root=resolve(dir,e.name);
    try {
      if(!existsSync(join(root,'.git'))) throw Error();
      return {name:e.name,head:sha(root,'HEAD'),dirty:!!git(root,'status','--porcelain')};
    } catch {return {name:e.name,unverified:true};}
  });
}
function compare(root,pro) {
  const manifest=readFileSync(join(root,'.github/sync-file-list.yml'),'utf8');
  const rules=parseManifest(manifest);
  const {target,paths,exclusions:exclude}=rules;
  const files=git(root,'ls-files','-z','--',...paths).split('\0').filter(p=>p&&synced(p,rules));
  if(!files.length)throw Error('No shared files found');
  const missing=[],different=[];
  for(const p of files){
    const from=join(root,p),to=join(pro,p);
    if(!existsSync(from)||!existsSync(to))missing.push(p);
    else if(hash(from)!==hash(to))different.push(p);
  }
  return {target,free:sha(root,'HEAD'),pro:sha(pro,'HEAD'),compared:files.length,exclude,missing,different,
    limitations:'Working tree bytes only. Check line endings, deletions, Pro-only files, generated assets, sync run and installed ZIP separately.'};
}
// Only accept nonempty run-local files, including after resolving symlinks.
function artifact(name) {
  if(typeof name!=='string'||!name.trim()) return;
  try {
    const root=realpathSync(dirname(a)), file=realpathSync(resolve(root,name)), rel=relative(root,file);
    const stat=statSync(file);
    if(!isAbsolute(rel)&&!rel.startsWith('..')&&stat.isFile()&&stat.size&&file!==realpathSync(a)) return file;
  } catch { /* Missing or unreadable proof leaves a gap. */ }
}
const found=text=>typeof text==='string'&&text.split(',').every(e=>e.trim()&&artifact(e.trim()));
function record(name) {
  try { return json(artifact(name)); } catch { return null; }
}
function verifyPlan(r,current,say) {
  const gaps=[], plan=record('plan.json');
  if(!Array.isArray(plan?.cases)||!plan.cases.some(c=>c?.required===true)
    ||hash(artifact('plan.json'))!==current) return ['The test plan saved before testing is missing or is for another build'];
  if(!artifact(r.review)||artifact(r.review)===artifact("plan.json")) gaps.push('Nobody else has checked that the tests cover enough');
  // New risks need coverage too. Major releases require approval for the expanded scope.
  if(!Array.isArray(plan.scope)||!plan.scope.length||!Array.isArray(r.scope)
    ||plan.scope.some(s=>!r.scope.includes(s))
    ||(plan.major&&r.scope.some(s=>!plan.scope.includes(s)))) gaps.push('What was tested does not match the planned areas');
  for(const key of ['products','mode','target','requirements','plugins','sync'])
    if(!plan[key]||JSON.stringify(plan[key])!==JSON.stringify(r[key])) gaps.push('Differs from the test plan: '+key);
  if(r.mode==='release'&&(plan.major!==r.major||JSON.stringify(plan.previous)!==JSON.stringify(r.previous)))
    gaps.push('Differs from the test plan: release details');
  if(JSON.stringify(plan.base)!==JSON.stringify(r.base)) gaps.push('Differs from the test plan: the build compared against');
  // Impact may be raised when the evidence changes, never lowered.
  if(!impacts.includes(plan.impact)||impacts.indexOf(r.impact)<impacts.indexOf(plan.impact)) gaps.push('Impact is missing from the test plan or was lowered since');
  const planned=Array.isArray(plan.risks)?plan.risks:[];
  if(!planned.length||(needsChallenge(plan)&&!planned.some(k=>k?.source==='challenger')))
    gaps.push('The test plan was saved without its risks, or without what the challenger found');
  const others=[r.review,'plan.json',...(r.cases||[]).flatMap(c=>[c.before,c.after,...(typeof c.evidence==='string'?c.evidence.split(','):[])])].map(v=>typeof v==='string'?artifact(v.trim()):undefined);
  if(needsChallenge(r)&&artifact(r.challenge)&&others.includes(artifact(r.challenge))) gaps.push('Save what the challenger found in a file of its own');
  for(const known of planned)
    if(!(Array.isArray(r.risks)?r.risks:[]).some(k=>k?.risk===known?.risk&&k?.source===known?.source
      &&Array.isArray(known?.cases)&&Array.isArray(k.cases)&&known.cases.every(id=>k.cases.includes(id)))) gaps.push('A planned risk is missing, was reworded or lost its test: '+known?.risk);
  const ids=new Set();
  for(const item of plan.cases) {
    if(!item?.id||ids.has(item.id)) return ['The test plan has a test with no ID or a repeated one'];
    ids.add(item.id);
    const c=r.cases?.find(x=>x.id===item.id);
    const promoted=item.required===false&&c?.required===true&&c.material===true&&typeof c.reason==='string'&&c.reason.trim();
    if(!c||c.supersededBy||(!promoted&&item.required!==c.required)||(item.material&&!c.material)||['product','scope','steps','expected','method','real','kind','from','reported'].some(k=>
      JSON.stringify(item[k])!==JSON.stringify(c[k]))) gaps.push('Changed since the test plan: '+say.case(item.id,item.test));
  }
  return gaps;
}
function verifyInstall(r,c) {
  const plugin=r.plugins?.[c.product];
  const before=artifact(c.before), after=artifact(c.after);
  const slug={Free:'user-registration',Pro:'user-registration-pro'}[c.product];
  if(slug&&!plugin?.file?.startsWith(slug+'/')) return 'tested on the wrong edition';
  // A build that will not activate must still be recordable as a failure: its files show which build it was.
  const stayedOff=c.result==='FAIL'&&c.activationFailed===true;
  if(!before||!after||before===after||!plugin?.file||!/^[a-f0-9]{64}$/.test(plugin.code)
    ||![before,after].every(path=>{
      const active=record(path)?.plugins?.[plugin.file];
      return active?.code===plugin.code&&(active.active===true||stayedOff);
    })) return 'could not confirm that this build was running on the site';
}
function verifyPass(r,c) {
  if(c.actual!==c.expected) return 'marked as passed, but what was seen differs from what was expected';
  return verifyInstall(r,c);
}
// A baseline observation must describe the same journey on the pinned base.
function verifyBase(r,c,result) {
  const b=record(c.baseEvidence), base=typeof r.base==='object'?r.base?.[c.product]:r.base;
  if(typeof base!=='string'||!/^([a-f0-9]{40}|[a-f0-9]{64})$/i.test(base)||base===c.build||
    b?.build!==base||b.result!==result||typeof b.actual!=='string'||!b.actual.trim()||!found(b.evidence)) return false;
  if(c.result==='FAIL'&&(c.actual===c.expected||verifyInstall(r,c))) return false;
  if(result==='FAIL'&&c.result==='FAIL'&&b.actual!==c.actual) return false;
  const same=['product','method','real','scope','steps','expected','kind','from'].every(k=>
    JSON.stringify(c[k])===JSON.stringify(b[k]));
  const candidate=new Set([r.review,'plan.json',...r.cases.flatMap(x=>[
    x.before,x.after,...(typeof x.evidence==='string'?x.evidence.split(','):[])
  ])].filter(v=>typeof v==='string'&&v.trim()).map(v=>artifact(v.trim())));
  const baselineFiles=new Set(r.cases.map(x=>artifact(x.baseEvidence)));
  const distinct=path=>!candidate.has(path)&&!baselineFiles.has(path);
  return same&&(b.actual===c.expected)===(result==='PASS')&&!candidate.has(artifact(c.baseEvidence))&&
    b.evidence.split(',').every(path=>distinct(artifact(path.trim())));
}
// What a formal report still needs before anyone may post it.
function unready(r,build) {
  const missing=[], text=v=>typeof v==='string'&&v.trim();
  if(!Number.isInteger(r.round)||r.round<1) missing.push('Set round to 1, or one more than the last QA report on the issue');
  if(r.round>1&&!/^https:\/\/github\.com\/\S+#issuecomment-\d+$/.test(r.previousReport||'')) missing.push('Set previousReport to the link of the last round');
  if(!text(r.summary)) missing.push('Write summary: one or two sentences on what a member or site owner can or cannot do');
  if(!text(r.tested)) missing.push('Write tested: PR links with commits, editions, WordPress, PHP and gateway mode');
  for(const c of r.cases||[]) if(c.result==='FAIL'&&c.confirmed===true&&c.build===build&&!(r.findings||[]).some(f=>f.key===c.finding&&f.build===build))
    missing.push('Describe the failed test "'+(c.test||c.id)+'" as a finding of this build, with its own key');
  for(const x of actions(r,build,proof)) {
    if(x.action!=='child') continue;
    const f=r.findings.find(y=>y.key===x.key&&y.build===build);
    if(!text(f.title)||!text(f.note)) missing.push('Give "'+x.key+'" a title (what breaks) and a note (who notices and how)');
    if(!/^(?:[\w.-]+\/[\w.-]+)?#\d+$/.test(f.issue||'')) missing.push('Create the sub-issue for "'+x.key+'" with the defect command, then save its number in the finding as issue');
  }
  return missing;
}
const proof={found,verifyPlan,verifyPass,verifyBase,verifyInstall};
switch(cmd){
  case 'inventory': output(inventory(resolve(a||'..')));break;
  case 'impact': {
    if(!a||!/^[a-zA-Z0-9_.:-]+$/.test(a))throw Error('Supply one literal symbol');
    const dir=resolve(b||'..'),results=[];
    for(const item of inventory(dir)){
      if(item.unverified){results.push(item);continue;}
      try{
        const hits=lines(git(join(dir,item.name),'grep','-l','-F','-e',a,'--','*.php','*.js','*.ts','*.tsx',':!*.min.js',':!vendor/**',':!tests/**',':!includes/libraries/**'));
        if(hits.length)results.push({...item,hits});
      }catch(e){if(e.status!==1)results.push({...item,unverified:true});}
    }
    output(results); break;
  }
  case 'sync': output(compare(resolve(a||'.'),resolve(b||'../user-registration-pro')));break;
  case 'range': {
    const root=resolve(c||'.'),base=sha(root,a),head=sha(root,b);
    git(root,'merge-base','--is-ancestor',base,head);
    const range=base+'..'+head;
    output({base,head,commits:lines(git(root,'log','--format=%H %s',range)),files:lines(git(root,'diff','--name-status',base,head))}); break;
  }
  case 'hash':output({file:basename(a),sha256:hash(a)});break;
  case 'gate': {
    const r=json(a),result=gate(r,b,proof);
    output({...result,doNotPublish:privateRun(r),proposedActionsOnly:actions(r,b,proof,result)});
    if(!['PASS','GO'].includes(result.verdict))process.exitCode=2;
    break;
  }
  case 'report': {
    const r=json(a);
    if(privateRun(r)) console.error('PRIVATE: contains a security case. Do not publish this.');
    const text=report(r,b,proof);
    if(r.mode==='formal'&&!privateRun(r)) {
      const missing=unready(r,b);
      if(missing.length) {
        console.error('Do not publish yet:\n- '+missing.join('\n- '));
        process.exitCode=2;
        break;
      }
      const valid=value=>typeof value==='string'&&/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,127}$/.test(value)&&!value.includes('--');
      if(valid(r.assignmentId)&&valid(r.roundId)) {
        console.log('<!-- ur-qa-report: '+r.assignmentId+' -->');
        console.log('<!-- urm-qa-round: '+r.roundId+' -->');
      } else {
        console.error('Do not publish: set assignmentId and roundId to safe identifiers first.');
        process.exitCode=2;
        break;
      }
    }
    console.log(text);break;
  }
  case 'defect': {
    const r=json(a), issue=defect(r,b,c,proof);
    if(!issue) throw Error('No public, proven bug with this key. Run gate and use a key from proposedActionsOnly.');
    const file=join(dirname(resolve(a)),'defect-'+c.replace(/[^\w-]+/g,'-')+'.md');
    writeFileSync(file,issue.body+'\n');
    output({title:issue.title,bodyFile:file,subIssue:issue.child,status:issue.status}); break;
  }
  default:throw Error('Use inventory, impact, sync, range, hash, gate, report or defect. See references/discovery-and-impact.md.');
}
