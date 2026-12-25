import {execFileSync} from 'node:child_process';
import {readFileSync,readdirSync,existsSync} from 'node:fs';
import {resolve,join,basename} from 'node:path';
import {createHash} from 'node:crypto';
import {gate,actions,score} from './policy.mjs';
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
    const r=json(a),result=gate(r,b);
    output({...result,proposedActionsOnly:actions(r,b)});
    if(!['PASS','GO'].includes(result.verdict))process.exitCode=2;
    break;
  }
  case 'score':output(score(json(a),json(b)));break;
  case 'stale': {
    const changed=lines(git('.','diff','--name-only',sha('.',b),sha('.',c)));
    output(json(a).filter(e=>!e.paths?.length||e.paths.some(p=>changed.some(f=>f.startsWith(p)))).map(e=>e.id));break;
  }
  default:throw Error('Use inventory, impact, sync, range, hash, gate, stale or score. See references/discovery-and-impact.md.');
}
