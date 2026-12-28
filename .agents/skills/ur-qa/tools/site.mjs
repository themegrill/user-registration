// Finds the QA site, hands a site to QA, swaps the plugin build on it, and runs WP-CLI and a tunnel for it.
import {execFileSync,spawn} from 'node:child_process';
import {copyFileSync,cpSync,existsSync,lstatSync,mkdirSync,mkdtempSync,readFileSync,readdirSync,renameSync,rmSync,statSync,utimesSync,writeFileSync} from 'node:fs';
import {randomBytes} from 'node:crypto';
import {Resolver} from 'node:dns/promises';
import {homedir,platform,tmpdir} from 'node:os';
import {basename,delimiter,join,resolve} from 'node:path';
import {setTimeout as sleep} from 'node:timers/promises';
import {fileURLToPath,pathToFileURL} from 'node:url';
const CREATE_SECONDS=300;
const START_SECONDS=120;
const STALE_HOURS=4;
const MS_PER_HOUR=3_600_000;
const DNS_ATTEMPTS=45;
const MARKER='wp-content/ur-qa-site.json';
const SKIP=['.git','node_modules'];
const localSites=()=>join({win32:process.env.APPDATA||'',darwin:join(homedir(),'Library/Application Support')}[platform()]||join(homedir(),'.config'),'Local/sites.json');
const pluginDir=(site,slug='')=>join(site,'wp-content/plugins',slug);
const BUSY='wp-content/ur-qa-busy.json';
const SLUG=/^[a-z0-9][a-z0-9-]*$/;
const RUN=/^[\w.-]+$/;
const TUNNEL='wp-content/mu-plugins/qa-tunnel.txt';
const exe=name=>platform()==='win32'?name+'.exe':name;
const mine=site=>{if(!existsSync(join(site,MARKER))) throw Error('This is not the QA site: '+site);};
const CLOSE=fileURLToPath(new URL('./qa-close.php',import.meta.url));
const isMultisite=site=>existsSync(join(site,'wp-config.php'))&&/^\s*define\(\s*['"]MULTISITE['"]\s*,\s*true/mi.test(readFileSync(join(site,'wp-config.php'),'utf8'));
const isSubdomain=site=>/['"]SUBDOMAIN_INSTALL['"]\s*,\s*true/i.test(readFileSync(join(site,'wp-config.php'),'utf8'));
const isStable=site=>existsSync(join(site,MARKER))&&JSON.parse(readFileSync(join(site,MARKER),'utf8')).stable===true;
const isWorkingCopy=dir=>existsSync(dir)&&(lstatSync(dir).isSymbolicLink()||existsSync(join(dir,'.git')));

/** Lists Local by Flywheel sites and marks the ones handed to QA. */
export function listSites(file=localSites()) {
  if(!existsSync(file)) return [];
  return Object.values(JSON.parse(readFileSync(file,'utf8'))).map(s=>{
    const site=join(s.path.replace(/^~/,()=>homedir()),'app/public');
    return {id:s.id,name:s.name,url:'https://'+s.domain,site,qa:existsSync(join(site,MARKER)),kind:isStable(site)?'stable':isMultisite(site)?'multisite':'normal'};
  });
}

/** Hands a site to QA for good. Run it only after the owner agreed. A stable site only ever holds released versions. */
export function claim(site,stable=false) {
  if(!existsSync(join(site,'wp-load.php'))) throw Error('Not a WordPress folder: '+site);
  const copies=readdirSync(pluginDir(site)).filter(name=>isWorkingCopy(pluginDir(site,name)));
  if(copies.length) throw Error('This site holds a working copy of '+copies.join(', ')+'. Pick or create another site.');
  writeFileSync(join(site,MARKER),JSON.stringify({purpose:'UR QA site. Anything here may be changed or deleted by QA.',stable:stable||isStable(site),claimed:new Date().toISOString()},null,2)+'\n');
  return {site,qa:true};
}

/** Sends one request to the running Local app. */
async function local(query,variables) {
  const file=join(localSites(),'../graphql-connection-info.json');
  if(!existsSync(file)) throw Error('Local by Flywheel is not on this computer');
  const {url,authToken}=JSON.parse(readFileSync(file,'utf8'));
  const reply=await fetch(url,{method:'POST',headers:{'content-type':'application/json',authorization:'Bearer '+authToken},body:JSON.stringify({query,variables})})
    .catch(()=>{throw Error('Open the Local app, then try again');});
  const {data,errors}=await reply.json();
  if(errors) throw Error('Local refused: '+errors[0].message);
  return data;
}

/** Creates a new QA site in Local and claims it. A qa-ms name makes a multisite, with subfolders unless subdomain is asked for. A qa-stable name makes the site for released versions. */
export async function create(name,kind='subdir',sites=listSites()) {
  if(!/^qa(-ms|-stable)?\d*$/.test(name||'')) throw Error('Name it qa, qa2 and so on, qa-ms for a multisite, or qa-stable for released versions');
  if(!['subdir','subdomain'].includes(kind)) throw Error('A multisite is subdir or subdomain');
  const folder=join(homedir(),'Local Sites',name);
  if(sites.some(s=>s.name.toLowerCase()===name)||existsSync(folder)) throw Error(name+' already exists');
  // Nobody needs this password: sign in through Local, or set a new one with WP-CLI.
  const input={name,path:folder,domain:name+'.local',environment:'preferred',multiSite:name.startsWith('qa-ms')?kind[0].toUpperCase()+kind.slice(1):'No',wpAdminUsername:'admin',wpAdminPassword:randomBytes(18).toString('base64url'),wpAdminEmail:'admin@example.com'};
  const {addSite:{id}}=await local('mutation($input:AddSiteInput!){addSite(input:$input){id}}',{input});
  for(let second=0;second<CREATE_SECONDS;second++) {
    await sleep(1000);
    const {job}=await local('query($id:ID!){job(id:$id){status error}}',{id});
    if(job?.status==='failed') throw Error('Local could not create '+name+': '+JSON.stringify(job.error));
    if(job?.status==='successful') return claim(join(folder,'app/public'),name.startsWith('qa-stable'));
  }
  throw Error('Local is still creating '+name+'. Look at the Local app.');
}

/** The reservation on a site, or null when it is free. Stale means no command used it for STALE_HOURS. */
export function reservation(site,now=Date.now()) {
  const file=join(site,BUSY);
  if(!existsSync(file)) return null;
  const busy=JSON.parse(readFileSync(file,'utf8'));
  const used=new Date(Math.max(Date.parse(busy.since),statSync(file).mtimeMs)).toISOString();
  return {...busy,used,stale:now-Date.parse(used)>STALE_HOURS*MS_PER_HOUR};
}

/** Each site's status as Local reports it. Empty when the Local app is closed, so it shows as unknown. */
export async function states(ask=local) {
  try {return Object.fromEntries((await ask('{sites{id status}}')).sites.map(s=>[s.id,s.status]));}
  catch {return {};}
}

/** What list prints: every QA site with its status and who holds it. */
export const overview=(sites,status={},now=Date.now())=>sites.map(({id,...s})=>s.qa?{...s,state:status[id]||'unknown',use:reservation(s.site,now)||'free'}:s);

/** Running sites first, so a run takes one that already answers. */
export const runningFirst=(sites,status)=>[...sites].sort((a,b)=>(status[b.id]==='running')-(status[a.id]==='running'));

/** A free QA site that could serve instead of a new one with this name. */
export function spare(name,sites,layout='subdir') {
  const kind=name.startsWith('qa-ms')?'multisite':name.startsWith('qa-stable')?'stable':'normal';
  return sites.find(s=>s.qa&&s.kind===kind&&(kind!=='multisite'||isSubdomain(s.site)===(layout==='subdomain'))&&!reservation(s.site));
}

/** Starts a stopped site in Local and waits until it runs. */
async function start(id) {
  await local('mutation($id:ID!){startSite(id:$id){id}}',{id});
  for(let second=0;second<START_SECONDS;second++) {
    await sleep(1000);
    if((await states())[id]==='running') return;
  }
  throw Error('Local did not start the site. Start it in the Local app.');
}

/** Reserves a site with take() and starts it when Local has it stopped. */
async function takeRunning(run,kind) {
  const sites=listSites(), status=await states(), taken=take(run,kind,runningFirst(sites,status));
  const {id}=sites.find(s=>s.site===taken.site);
  if(!status[id]||status[id]==='running') return taken;
  try {await start(id);}
  catch(error) {if(reservation(taken.site)?.run===run) rmSync(join(taken.site,BUSY),{force:true});throw error;}
  return {...taken,started:true};
}

/** Reserves the first idle QA site for one run, so two runs never change the same site. */
export function take(run,kind='normal',sites=listSites()) {
  if(!RUN.test(run||'')) throw Error('Name the run without spaces, such as PR-1554');
  const ours=sites.filter(s=>s.qa&&s.kind===kind), taken=[];
  if(!ours.length) throw Error({multisite:'No multisite for QA yet. Create one: create qa-ms',stable:'No stable site yet. Create one: create qa-stable'}[kind]||'No QA site yet. Ask the user which site to use.');
  for(const s of ours) {
    const file=join(s.site,BUSY);
    try {
      // The wx flag fails if the file exists, so two runs cannot both win.
      writeFileSync(file,JSON.stringify({run,since:new Date().toISOString()}),{flag:'wx'});
      return {use:s.name+'@'+run,site:s.site};
    } catch(error) {
      if(error.code!=='EEXIST') throw error;
      const busy=reservation(s.site);
      taken.push(s.name+' is used by '+busy.run+' since '+busy.since+(busy.stale?' (unused for '+STALE_HOURS+' hours or more: ask the user before freeing it)':''));
    }
  }
  throw Error('Every QA site is busy: '+taken.join('; ')+'. Create the next one, or wait.');
}

/** Releases a site when its run ends. */
export function free(site) {
  mine(site);
  rmSync(join(site,BUSY),{force:true});
  return {site,free:true};
}

/** Returns the QA site to a fresh WordPress, with every plugin inactive. */
export function reset(site) {
  mine(site);
  if(existsSync(join(site,TUNNEL))) throw Error('Stop the tunnel first');
  if(isMultisite(site)) throw Error('A multisite cannot be reset. For a fresh start, add a new sub-site: wp SITE@RUN site create --slug=NAME');
  // Resetting forgets which PayPal subscriptions and webhook are ours.
  wp(site,['eval-file',CLOSE],paypalKeys());
  wp(site,['plugin','install','wp-reset','--activate']);
  wp(site,['reset','reset','--yes']);
  wp(site,['plugin','deactivate','wp-reset']);
  return {site,reset:true};
}

/** Moves the site's address and saved links to https. Local already serves it with its own certificate. */
export function https(site) {
  mine(site);
  if(existsSync(join(site,TUNNEL))) throw Error('Stop the tunnel first');
  const {host}=new URL(address(site));
  wp(site,['search-replace','http://'+host,'https://'+host,'--all-tables','--skip-columns=guid','--quiet']);
  return {site,address:address(site)};
}

/** PayPal sandbox app keys of this computer, as text for a pipe. */
function paypalKeys() {
  const file=join(homedir(),'.ur-qa/keys.json'), {client_id,client_secret}=existsSync(file)?JSON.parse(readFileSync(file,'utf8')).paypal||{}:{};
  return JSON.stringify({client_id,client_secret});
}

/** Prepares plans, form, pages and the PayPal sandbox. Keys go through a pipe and are never printed. */
export function setup(site) {
  // The address changes with every tunnel, so remove the webhook that still names the last one.
  wp(site,['eval-file',CLOSE,'webhook'],paypalKeys());
  return wp(site,['eval-file',fileURLToPath(new URL('./qa-setup.php',import.meta.url))],paypalKeys());
}

/** Cancels the run's PayPal sandbox subscriptions, removes its webhook and stops the tunnel. */
export function close(site) {
  try {return wp(site,['eval-file',CLOSE],paypalKeys());}
  finally {rmSync(join(site,TUNNEL),{force:true});}
}

/** Replaces one plugin on the QA site with a built folder. */
export function install(site,slug,build) {
  if(!SLUG.test(slug||'')) throw Error('Give the plugin folder name, such as user-registration');
  mine(site);
  if(isStable(site)) throw Error('This site holds released versions only. Install the build on another QA site.');
  if(!existsSync(build||'')||!readdirSync(build).some(f=>f.endsWith('.php'))) throw Error(build?'No plugin found in '+build:'Give the folder that holds the built plugin');
  const target=pluginDir(site,slug), next=target+'.qa-next';
  if(isWorkingCopy(target)) throw Error('A working copy is installed there. Leave it alone: '+target);
  rmSync(next,{recursive:true,force:true});
  // Copy first, so a failed copy leaves the installed plugin in place.
  cpSync(build,next,{recursive:true,filter:from=>from===build||!SKIP.includes(basename(from))});
  rmSync(target,{recursive:true,force:true});
  renameSync(next,target);
  return {installed:target,from:build};
}

/** Free from WordPress.org, Pro and add-ons from GitHub releases. */
export function release(site,slugs,run=wp) {
  mine(site);
  if(!isStable(site)) throw Error('This is not the stable site. Reserve it with: take RUN stable');
  const plugin=(...args)=>run(site,['plugin',...args]).trim();
  const has=JSON.parse(plugin('list','--fields=name,version,status','--format=json')), versions={};
  for(const slug of slugs.length?slugs:['user-registration','user-registration-pro']) {
    if(!SLUG.test(slug)) throw Error('Give plugin folder names, such as user-registration-mollie');
    if(isWorkingCopy(pluginDir(site,slug))) throw Error('Refusing to replace a working copy');
    if(slug==='user-registration'){
      plugin('install',slug,'--force');
      const pro='user-registration-pro';
      if(has.some(p=>p.name===pro&&p.status==='active')) plugin('deactivate',pro);
      plugin('activate',slug);
      plugin('is-active',slug);
      versions[slug]=plugin('get',slug,'--field=version');
      continue;
    }
    const gh=(...args)=>execFileSync('gh',['release',...args,'--repo','themegrill/'+slug],{encoding:'utf8',windowsHide:true});
    const latest=gh('view','--json','tagName','--jq','.tagName').trim(), version=latest.replace(/^v/,'');
    if(has.find(p=>p.name===slug)?.version!==version) {
      const dir=mkdtempSync(join(tmpdir(),'ur-qa-release-'));
      try {
        gh('download',latest,'--pattern','*.zip','--dir',dir);
        const zips=readdirSync(dir);
        if(zips.length!==1) throw Error('Expected one ZIP in the release of '+slug+', found '+zips.length);
        plugin('install',join(dir,zips[0]),'--force');
      } finally {rmSync(dir,{recursive:true,force:true});}
    }
    versions[slug]=plugin('get',slug,'--field=version');
    if(versions[slug]!==version) throw Error(slug+' '+latest+' was released, but the site has '+versions[slug]);
  }
  return versions;
}

/** Turns the environment file Local writes for each site into variables and program folders. */
export function parseEnvrc(text) {
  const env={}, dirs=[];
  for(const [,key,value] of text.matchAll(/^export (\w+)="?([^"\r\n]*)"?\r?$/gm)) {
    if(key==='PATH') dirs.unshift(value.replace(/:\$PATH$/,''));
    else env[key]=value;
  }
  return {env,dirs};
}

/** Runs WP-CLI on the QA site with the PHP that Local gives it, or with wp from PATH elsewhere. */
export function wp(site,args,input) {
  mine(site);
  const options={cwd:site,input,encoding:'utf8',maxBuffer:64*1024*1024,windowsHide:true,stdio:['pipe','pipe','pipe']}, envrc=join(site,'../.envrc');
  if(!existsSync(envrc)) {
    const phar=process.env.UR_QA_WP_CLI;
    if(phar) return execFileSync('php',[phar,...args],options);
    if(platform()==='win32') throw Error('This site is not in Local. Set UR_QA_WP_CLI to your wp-cli.phar and keep php on the PATH.');
    return execFileSync('wp',args,options);
  }
  const {env,dirs}=parseEnvrc(readFileSync(envrc,'utf8'));
  const php=dirs.map(d=>join(d,exe('php'))).find(existsSync), phar=dirs.map(d=>join(d,'../wp-cli.phar')).find(existsSync);
  if(!php||!phar) throw Error('Start the site in Local, then try again');
  const inherited=Object.fromEntries(Object.entries(process.env).filter(([key])=>key.toUpperCase()!=='PATH'));
  // Hide PHP startup notices, such as a missing optional extension, so output stays parseable.
  return execFileSync(php,['-d','display_startup_errors=0','-d','display_errors=stderr',phar,...args],
    {...options,env:{...inherited,...env,PATH:[...dirs,process.env.PATH].join(delimiter)}});
}

/** Address to test: the tunnel while one is open, otherwise the site's own. */
export const address=site=>existsSync(join(site,TUNNEL))?readFileSync(join(site,TUNNEL),'utf8').trim():wp(site,['option','get','home']).trim();

/** Finds a new tunnel through public DNS, because an office resolver can keep saying it does not exist. */
export async function publicIp(host) {
  const dns=new Resolver();
  dns.setServers(['1.1.1.1','8.8.8.8']);
  for(let attempt=1;;attempt++) {
    try {return (await dns.resolve4(host))[0];}
    catch(error) {if(attempt===DNS_ATTEMPTS) throw error;await sleep(1000);}
  }
}

/** Opens a public address for the QA site until the process stops, and prints it once it can be reached. */
export function tunnel(site) {
  mine(site);
  if(isMultisite(site)&&isSubdomain(site)) throw Error('A tunnel cannot reach sub-sites on subdomains. Use a multisite with subfolders.');
  const own=join(homedir(),'.ur-qa',exe('cloudflared')), file=join(site,TUNNEL);
  // A tunnel that was killed leaves its address behind, and the site would still answer with it.
  rmSync(file,{force:true});
  const host=new URL(address(site)).host;
  mkdirSync(join(site,'wp-content/mu-plugins'),{recursive:true});
  copyFileSync(fileURLToPath(new URL('./qa-tunnel.php',import.meta.url)),join(site,'wp-content/mu-plugins/qa-tunnel.php'));
  let opened=false, reached=false, said='';
  const child=spawn(existsSync(own)?own:'cloudflared',['tunnel','--no-autoupdate','--url','http://'+host,'--http-host-header',host],{stdio:['ignore','ignore','pipe'],windowsHide:true});
  const stop=()=>{rmSync(file,{force:true});child.kill();};
  child.on('error',()=>{console.error('Install cloudflared first. See references/payments-setup.md.');process.exit(1);});
  child.on('exit',()=>{
    rmSync(file,{force:true});
    if(!reached) console.error('The tunnel did not open. cloudflared said: '+said.trim().split('\n').slice(-3).join(' '));
    process.exit(reached?0:1);
  });
  child.stderr.on('data',text=>{
    said=(said+text).slice(-2000);
    const url=String(text).match(/https:\/\/(?!api\.)[a-z0-9-]+\.trycloudflare\.com/)?.[0];
    if(url&&!opened) {
      opened=true;
      writeFileSync(file,url);
      publicIp(new URL(url).hostname).then(()=>{reached=true;console.log(url);},error=>{said='its address never became reachable, '+error.message;child.kill();});
    }
  });
  // Removing the address file stops the tunnel. Windows does not deliver stop signals to it.
  const watch=setInterval(()=>{if(opened&&!existsSync(file)) {clearInterval(watch);child.kill();}},1000);
  for(const signal of ['SIGINT','SIGTERM','SIGHUP']) process.on(signal,()=>{stop();process.exit();});
}

/** Finds the site a run reserved, from SITE@RUN. Another run's site is refused. */
export function reserved(name='') {
  const at=name.lastIndexOf('@'), run=at>0&&RUN.test(name.slice(at+1))?name.slice(at+1):undefined;
  const site=find(run?name.slice(0,at):name), file=join(site,BUSY);
  mine(site);
  if(!existsSync(file)) throw Error('Reserve it first: site.mjs take RUN');
  const busy=JSON.parse(readFileSync(file,'utf8'));
  if(busy.run!==run) throw Error('This site is used by '+busy.run+'. Name your own as SITE@RUN.');
  const now=new Date();
  utimesSync(file,now,now);
  return site;
}

/** Finds a site by its Local name or domain, or by its WordPress folder. */
function find(name) {
  if(!name) throw Error('Name a site from the list, or give its WordPress folder');
  return listSites().find(s=>[s.name,s.url.slice(8)].some(n=>n.toLowerCase()===name.toLowerCase()))?.site||resolve(name);
}

if(import.meta.url===pathToFileURL(process.argv[1]||'').href) {
  const [cmd,name,...rest]=process.argv.slice(2);
  const print=value=>console.log(JSON.stringify(value,null,2));
  const run={
    list:async()=>print(overview(listSites(),await states())),
    create:async()=>{
      const layout=rest.find(a=>a!=='--new'), idle=spare(name||'',listSites(),layout);
      if(idle&&!rest.includes('--new')) throw Error(idle.name+' is free. Reserve it with take RUN. To create another anyway, add --new.');
      print(await create(name,layout));
    },
    claim:()=>print(claim(find(name),rest[0]==='stable')),
    release:()=>print(release(reserved(name),rest)),
    install:()=>print(install(reserved(name),rest[0],rest[1]&&resolve(rest[1]))),
    take:async()=>print(await takeRunning(name,rest[0])),
    free:()=>print(free(reserved(name))),
    reset:()=>print(reset(reserved(name))),
    https:()=>print(https(reserved(name))),
    setup:()=>process.stdout.write(setup(reserved(name))),
    close:()=>process.stdout.write(close(reserved(name))),
    wp:()=>process.stdout.write(wp(reserved(name),rest)),
    tunnel:()=>tunnel(reserved(name)),
  }[cmd];
  if(!run) throw Error('Use list, create qa2|qa-ms [subdomain]|qa-stable [--new], claim SITE [stable] or take RUN [multisite|stable]. Then, with the SITE@RUN that take prints: install SITE@RUN PLUGIN_FOLDER BUILD_DIR, release SITE@RUN [PLUGIN_FOLDER...], or setup, tunnel, close, https, reset, free or wp SITE@RUN ARGS');
  try {await run();}
  catch(error) {console.error(String(error.stderr||'').trim()||'Error: '+error.message);process.exitCode=1;}
}
