import {randomUUID} from 'node:crypto';
import {execFileSync, spawn} from 'node:child_process';
import {tmpdir} from 'node:os';
import {join,resolve} from 'node:path';
import {setTimeout as sleep} from 'node:timers/promises';
import {fileURLToPath} from 'node:url';
import {listSites, takeRunning, reserved} from '../urm-qa/tools/site.mjs';

const id = () => 'urm-' + randomUUID();
const git = (...args) => execFileSync('git',args,{encoding:'utf8',windowsHide:true}).trim();

export function start(sha, branch, existing) {
  if (!/^[a-f0-9]{40}$/.test(sha || '') || git('rev-parse','--verify',sha+'^{commit}') !== sha)
    throw Error('Expected a full commit SHA');
  const run = id(), path = join(tmpdir(),run);
  const resume = branch === '--existing';
  if (resume) branch = existing;
  if ((resume && !branch) || (!resume && existing)) throw Error('Expected --existing BRANCH');
  if (branch && (branch.startsWith('-') || git('check-ref-format','--branch',branch) !== branch))
    throw Error('Invalid branch');
  if (resume && git('rev-parse','--verify','refs/heads/'+branch) !== sha)
    throw Error('Branch tip changed');
  const args = resume ? [path,branch] : branch ? ['-b',branch,path,sha] : ['--detach',path,sha];
  git('worktree','add',...args);
  if (git('-C',path,'rev-parse','HEAD') !== sha) throw Error('Unexpected revision. Inspect '+path);
  return {run,path,sha,branch:branch || null};
}

function setting(key, fallback, min) {
  const n = Number(process.env[key] ?? fallback);
  if (!Number.isSafeInteger(n) || n < min) throw Error('Invalid '+key);
  return n;
}

export async function acquire({limit=setting('URM_QA_MAX_SITES',3,1),
  wait=setting('URM_QA_WAIT_SECONDS',60,0), list=listSites, take=takeRunning}={}) {
  const run = id(), deadline = Date.now()+wait*1000;
  for (;;) {
    const sites = list().filter(s=>s.qa && s.kind==='normal')
      .sort((a,b)=>String(a.id).localeCompare(String(b.id))).slice(0,limit);
    try { return await take(run,'normal',sites); }
    catch (e) {
      const left = deadline-Date.now();
      if (left<=0 || e.code!=='URM_POOL_BUSY') throw e;
      await sleep(Math.min(left,2000));
    }
  }
}

export async function withSite(command,args,claim=acquire,release=handle=>reserved(handle,true)) {
  if (!command) throw Error('Expected a foreground program');
  let site, child, cancelled;
  function cancel(signal) {
    if (cancelled) return;
    cancelled=signal;
    // Never make the site available while the foreground child is still running.
    if (child && child.exitCode===null && child.signalCode===null) child.kill(signal);
  }
  const interrupt=()=>cancel('SIGINT'), terminate=()=>cancel('SIGTERM');
  process.on('SIGINT',interrupt);
  process.on('SIGTERM',terminate);
  try {
    site=await claim();
    console.error(JSON.stringify(site));
    const status=cancelled ? null : await new Promise((resolve,reject)=>{
      child=spawn(command,args,{stdio:'inherit',windowsHide:true,
        env:{...process.env,URM_QA_HANDLE:site.use,URM_QA_SITE:site.site}});
      child.on('error',error=>{
        if (!child.pid) reject(error);
        else console.error(error.message);
      });
      child.once('close',code=>resolve(code ?? 1));
    });
    return cancelled ? (cancelled==='SIGINT' ? 130 : 143) : status;
  } finally {
    process.off('SIGINT',interrupt);
    process.off('SIGTERM',terminate);
    if (site) release(site.use);
  }
}

const pathKey = path => process.platform==='win32' ? resolve(path).toLowerCase() : resolve(path);
if (process.argv[1] && pathKey(fileURLToPath(import.meta.url))===pathKey(process.argv[1])) {
  const [cmd,...args]=process.argv.slice(2);
  try {
    if (cmd==='run') process.exitCode=await withSite(args[0],args.slice(1));
    else if (cmd==='id' && !args.length) console.log(id());
    else if (cmd==='take' && !args.length) console.log(JSON.stringify(await acquire()));
    else if (cmd==='start' && args.length<=3) console.log(JSON.stringify(start(...args)));
    else throw Error('Use id, start SHA [BRANCH | --existing BRANCH], take or run PROGRAM ARG...');
  } catch (error) {console.error(error.message); process.exitCode=1;}
}
