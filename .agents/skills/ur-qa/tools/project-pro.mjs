import {execFileSync} from 'node:child_process';
import {mkdtempSync,mkdirSync,writeFileSync,readFileSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {resolve,join,dirname,basename} from 'node:path';
import {fileURLToPath} from 'node:url';
import {createHash} from 'node:crypto';

function safe(path) {
  if(path.split('/').some(s=>!s||s==='.'||s==='..'||/^\.git$/i.test(s)||/[\\:*?"<>|\x00-\x1f]|[. ]$/.test(s)))
    throw Error('Unsupported tree path '+path);
  return path;
}
/** Reads the Free to Pro sync rules from the manifest text. */
export function parseManifest(body){
  const rows=body.split(/\r?\n/).filter(s=>s.trim()&&!s.trim().startsWith('#'));
  const target=rows.shift();
  if(target!=='themegrill/user-registration-pro@develop:') throw Error('Review changed sync target');
  const paths=[], exclusions=[];
  while(rows.length){
    const m=rows.shift().match(/^    - (source: )?([\w./-]+)$/);
    if(!m)throw Error('Unsupported sync rule');
    paths.push(safe(m[2]));
    if(m[1]){
      if(rows.shift()!=='      exclude: |'||!/^        [\w./-]+$/.test(rows[0]||''))throw Error('Review sync exclusions');
      while(/^        [\w./-]+$/.test(rows[0]||''))exclusions.push(m[2]+'/'+safe(rows.shift().trim()));
    }
  }
  if(!paths.length)throw Error('Empty sync manifest');
  return {target,paths,exclusions};
}
/** Tells whether the sync rules copy a path. */
export function synced(p,rules){
  const matches=prefix=>p===prefix||p.startsWith(prefix+'/');
  return rules.paths.some(matches)&&!rules.exclusions.some(matches);
}
/** Builds a temporary Pro copy with the Free changes applied. */
export function project(base,head,pro,rules){
  const tree=new Map(pro),applied=[],excluded=[],drift=[],already=[];
  for(const p of new Set([...base.keys(),...head.keys()])){
    const old=base.get(p),next=head.get(p),existing=pro.get(p);
    if(!synced(p,rules)){
      if(old!==next)excluded.push(p);
      continue;
    }
    if(old===next){if(existing!==old)drift.push(p);continue;}
    if(!next)throw Error('Review deletion or rename before projecting '+p);
    if(existing===next){already.push(p);continue;}
    if(existing!==old)throw Error('Pro conflict or missing baseline at '+p);
    tree.set(p,next);
    applied.push(p);
  }
  return {tree,applied,excluded,drift,already};
}
function git(cwd,args,input){
  return execFileSync('git',args,{cwd,input,maxBuffer:256*1024*1024,windowsHide:true});
}
const rev=(repo,ref)=>git(repo,['rev-parse','--verify','--end-of-options',ref+'^{commit}']).toString().trim();
function files(repo,sha){
  const result=new Map();
  for(const row of git(repo,['ls-tree','-rz',sha]).toString().split('\0').filter(Boolean)){
    const m=row.match(/^(100644|100755) blob ([a-f0-9]+)\t(.+)$/);
    if(!m)throw Error('Unsupported file type, submodule or link in '+repo);
    result.set(safe(m[3]),m[1]+' '+m[2]);
  }
  return result;
}
function materialize(repo,entries,dest){
  if(!entries.length)return;
  const input=entries.map(([,value])=>value.split(' ')[1]+'\n').join('');
  const data=git(repo,['cat-file','--batch'],input);
  let offset=0;
  for(const [path,value] of entries){
    const [mode,id]=value.split(' ');
    const end=data.indexOf(10,offset);
    const [oid,type,size]=data.toString('ascii',offset,end).split(' ');
    if(oid!==id||type!=='blob'||!/^\d+$/.test(size))throw Error('Missing blob '+path);
    const bytes=data.subarray(end+1,end+1+Number(size));
    offset=end+Number(size)+2;
    const file=join(dest,safe(path));
    mkdirSync(dirname(file),{recursive:true});
    try {
      writeFileSync(file,bytes,{flag:'wx',mode:mode==='100755'?0o755:0o644});
    } catch(error) {
      if(error.code!=='EEXIST'||!readFileSync(file).equals(bytes))throw error;
      console.error('Identical case alias on this filesystem: '+path);
    }
    if(!readFileSync(file).equals(bytes))throw Error('Copy mismatch '+path);
  }
}
function main(){
  const [baseRef,headRef,proDir,proRef,...addons]=process.argv.slice(2);
  if(!proRef||addons.length%2)throw Error('Expected FREE_BASE FREE_HEAD PRO_DIR PRO_REF [ADDON_DIR ADDON_REF]...');
  const free=process.cwd(),pro=resolve(proDir);
  const base=rev(free,baseRef),head=rev(free,headRef),target=rev(pro,proRef);
  git(free,['merge-base','--is-ancestor',base,head]);
  const old=files(free,base),next=files(free,head),premium=files(pro,target);
  const config='.github/sync-file-list.yml';
  for(const path of [config,'.github/workflows/sync.yml'])
    if(!old.has(path)||old.get(path)!==next.get(path))throw Error('Review modified sync configuration '+path);
  const rules=parseManifest(git(free,['show',head+':'+config]).toString());
  const {tree,...report}=project(old,next,premium,rules);
  if(!report.applied.length&&!report.already.length)throw Error('No eligible changes. Check Free-only scope or companion PR.');
  const selected=new Set(report.applied);
  const dir=mkdtempSync(join(tmpdir(),'urm-pro-'));
  const dest=join(dir,'user-registration-pro');
  materialize(pro,[...tree].filter(([p])=>!selected.has(p)),dest);
  materialize(free,report.applied.map(p=>[p,next.get(p)]),dest);
  const companions={};
  for(let i=0;i<addons.length;i+=2){
    const repo=resolve(addons[i]),name=basename(repo),commit=rev(repo,addons[i+1]);
    if(!/^user-registration-[a-z0-9-]+$/.test(name)||name==='user-registration-pro'||companions[name])
      throw Error('Check add-on directory '+name);
    materialize(repo,[...files(repo,commit)],join(dir,name));
    companions[name]=commit;
  }
  const digest=createHash('sha256').update(JSON.stringify([...tree].sort())).digest('hex');
  const summary={base,head,pro:target,companions,digest,...report,stage:'source only, build and runtime verification pending'};
  writeFileSync(join(dir,'projection.json'),JSON.stringify(summary,null,2),{flag:'wx'});
  console.log(JSON.stringify({dir,...summary,drift:report.drift.length},null,2));
}
if(process.argv[1]&&resolve(process.argv[1])===fileURLToPath(import.meta.url))main();
