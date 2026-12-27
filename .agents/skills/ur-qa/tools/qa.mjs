import {execFileSync} from 'node:child_process';
import {readFileSync,readdirSync,existsSync,realpathSync,statSync} from 'node:fs';
import {resolve,join,basename,dirname,relative,isAbsolute} from 'node:path';
import {createHash} from 'node:crypto';
import {gate,actions,privateRun,report} from './policy.mjs';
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
  const paths=[], exclude=[];
  let source, target;
  for(const raw of lines(manifest)){
    const s=raw.trim();
    if(!s||s.startsWith('#')||s==='exclude: |')continue;
    if(/^themegrill\/user-registration-pro@[\w./-]+:$/.test(s)){target=s;continue;}
    const m=s.match(/^- (?:source: )?([\w./-]+)$/);
    if(m){source=m[1];paths.push(source);}
    else if(source&&/^[\w./-]+$/.test(s))exclude.push(source+'/'+s);
    else throw Error('Unsupported sync rule, inspect manually: '+s);
  }
  if(!target||!paths.length)throw Error('Verify sync target and manifest');
  const files=lines(git(root,'ls-files','--',...paths)).filter(p=>!exclude.includes(p));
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
  try {
    const root=realpathSync(dirname(a)), file=realpathSync(resolve(root,name)), rel=relative(root,file);
    const stat=statSync(file);
    if(!isAbsolute(rel)&&!rel.startsWith('..')&&stat.isFile()&&stat.size&&file!==realpathSync(a)) return file;
  } catch { /* Missing or unreadable proof leaves a gap. */ }
}
const found=text=>text.split(',').every(e=>e.trim()&&artifact(e.trim()));
function record(name) {
  try { return json(artifact(name)); } catch { return null; }
}
function verifyPlan(r,current) {
  const gaps=[], plan=record('plan.json');
  if(!Array.isArray(plan?.cases)||!plan.cases.some(c=>c?.required===true)
    ||hash(artifact('plan.json'))!==current) return ['Missing plan.json for this build'];
  if(!artifact(r.review)||artifact(r.review)===artifact("plan.json")) gaps.push('Missing coverage review');
  // New risks need coverage too. Major releases require approval for the expanded scope.
  if(!Array.isArray(plan.scope)||!plan.scope.length||!Array.isArray(r.scope)
    ||plan.scope.some(s=>!r.scope.includes(s))
    ||(plan.major&&r.scope.some(s=>!plan.scope.includes(s)))) gaps.push('Verify planned scope');
  for(const key of ['products','mode','target','requirements','plugins','sync'])
    if(!plan[key]||JSON.stringify(plan[key])!==JSON.stringify(r[key])) gaps.push('Verify planned '+key);
  if(r.mode==='release'&&(plan.major!==r.major||JSON.stringify(plan.previous)!==JSON.stringify(r.previous)))
    gaps.push('Verify planned release');
  const ids=new Set();
  for(const item of plan.cases) {
    if(!item?.id||ids.has(item.id)) return ['Invalid planned case ID'];
    ids.add(item.id);
    const c=r.cases?.find(x=>x.id===item.id);
    if(!c||c.supersededBy||['required','product','scope','steps','expected','method','real','kind','from'].some(k=>
      JSON.stringify(item[k])!==JSON.stringify(c[k]))) gaps.push('Plan changed: '+item.id);
  }
  return gaps;
}
function verifyPass(r,c) {
  if(c.actual!==c.expected) return 'observed value differs from expected';
  const plugin=r.plugins?.[c.product];
  const before=artifact(c.before), after=artifact(c.after);
  const slug={Free:'user-registration',Pro:'user-registration-pro'}[c.product];
  if(slug&&!plugin?.file?.startsWith(slug+'/')) return 'wrong edition';
  if(!before||!after||before===after||!plugin?.file||!/^[a-f0-9]{64}$/.test(plugin.code)
    ||![before,after].every(path=>{
      const active=record(path)?.plugins?.[plugin.file];
      return active?.active===true&&active.code===plugin.code;
    })) return 'verify active plugin snapshots';
}
const proof={found,verifyPlan,verifyPass};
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
    output({...result,...(privateRun(r)&&{doNotPublish:true}),proposedActionsOnly:actions(r,b,proof,result)});
    if(!['PASS','GO'].includes(result.verdict))process.exitCode=2;
    break;
  }
  case 'report': {
    const r=json(a);
    if(privateRun(r)) console.error('PRIVATE: contains a security case. Do not publish this.');
    console.log(report(r,b,proof));break;
  }
  default:throw Error('Use inventory, impact, sync, range, hash, gate or report. See references/discovery-and-impact.md.');
}
