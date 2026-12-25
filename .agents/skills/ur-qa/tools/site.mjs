// Finds the QA site, hands a site to QA, swaps the plugin build on it, and runs WP-CLI and a tunnel for it.
import {execFileSync,spawn} from 'node:child_process';
import {copyFileSync,cpSync,existsSync,lstatSync,mkdirSync,readFileSync,readdirSync,renameSync,rmSync,writeFileSync} from 'node:fs';
import {Resolver} from 'node:dns/promises';
import {homedir,platform} from 'node:os';
import {basename,delimiter,join,resolve} from 'node:path';
import {setTimeout as sleep} from 'node:timers/promises';
import {fileURLToPath,pathToFileURL} from 'node:url';
const DNS_ATTEMPTS=45;
const MARKER='wp-content/ur-qa-site.json';
const SKIP=['.git','node_modules'];
const localSites=()=>join({win32:process.env.APPDATA||'',darwin:join(homedir(),'Library/Application Support')}[platform()]||join(homedir(),'.config'),'Local/sites.json');
const pluginDir=(site,slug='')=>join(site,'wp-content/plugins',slug);
const BUSY='wp-content/ur-qa-busy.json';
const TUNNEL='wp-content/mu-plugins/qa-tunnel.txt';
const exe=name=>platform()==='win32'?name+'.exe':name;
const mine=site=>{if(!existsSync(join(site,MARKER))) throw Error('This is not the QA site: '+site);};
const isWorkingCopy=dir=>existsSync(dir)&&(lstatSync(dir).isSymbolicLink()||existsSync(join(dir,'.git')));

/** Lists Local by Flywheel sites and marks the ones handed to QA. */
export function listSites(file=localSites()) {
  if(!existsSync(file)) return [];
  return Object.values(JSON.parse(readFileSync(file,'utf8'))).map(s=>{
    const site=join(s.path.replace(/^~/,()=>homedir()),'app/public');
    return {name:s.name,url:'https://'+s.domain,site,qa:existsSync(join(site,MARKER))};
  });
}

/** Hands a site to QA for good. Run it only after the owner agreed. */
export function claim(site) {
  if(!existsSync(join(site,'wp-load.php'))) throw Error('Not a WordPress folder: '+site);
  const copies=readdirSync(pluginDir(site)).filter(name=>isWorkingCopy(pluginDir(site,name)));
  if(copies.length) throw Error('This site holds a working copy of '+copies.join(', ')+'. Pick or create another site.');
  writeFileSync(join(site,MARKER),JSON.stringify({purpose:'UR QA site. Anything here may be changed or deleted by QA.',claimed:new Date().toISOString()},null,2)+'\n');
  return {site,qa:true};
}

/** Reserves the first idle QA site for one run, so two runs never change the same site. */
export function take(run,sites=listSites()) {
  if(!run) throw Error('Name the run, such as PR-1554');
  const ours=sites.filter(s=>s.qa), taken=[];
  if(!ours.length) throw Error('No QA site yet. Ask the user which site to use, then claim it.');
  for(const s of ours) {
    const file=join(s.site,BUSY);
    try {
      // The wx flag fails if the file exists, so two runs cannot both win.
      writeFileSync(file,JSON.stringify({run,since:new Date().toISOString()}),{flag:'wx'});
      return {name:s.name,site:s.site,run};
    } catch(error) {
      if(error.code!=='EEXIST') throw error;
      const busy=JSON.parse(readFileSync(file,'utf8'));
      taken.push(s.name+' is used by '+busy.run+' since '+busy.since);
    }
  }
  throw Error('Every QA site is busy: '+taken.join('; ')+'. Wait, create another one, or free one whose run has ended.');
}

/** Releases a site when its run ends. */
export function free(site,run) {
  mine(site);
  const file=join(site,BUSY);
  if(!existsSync(file)) return {site,free:true};
  const busy=JSON.parse(readFileSync(file,'utf8'));
  if(busy.run!==run) throw Error('This site is used by '+busy.run);
  rmSync(file);
  return {site,free:true};
}

/** Returns the QA site to a fresh WordPress, with every plugin inactive. */
export function reset(site) {
  mine(site);
  if(existsSync(join(site,TUNNEL))) throw Error('Stop the tunnel first');
  wp(site,['plugin','install','wp-reset','--activate']);
  wp(site,['reset','reset','--yes']);
  wp(site,['plugin','deactivate','wp-reset']);
  return {site,reset:true};
}

/** Prepares plans, form, pages and the PayPal sandbox. Keys go through a pipe and are never printed. */
export function setup(site) {
  const file=join(homedir(),'.ur-qa/keys.json'), {client_id,client_secret}=existsSync(file)?JSON.parse(readFileSync(file,'utf8')).paypal||{}:{};
  return wp(site,['eval-file',fileURLToPath(new URL('./qa-setup.php',import.meta.url))],JSON.stringify({client_id,client_secret}));
}

/** Cancels the run's PayPal sandbox subscriptions, removes its webhook and stops the tunnel. */
export function close(site) {
  try {return wp(site,['eval-file',fileURLToPath(new URL('./qa-close.php',import.meta.url))]);}
  finally {rmSync(join(site,TUNNEL),{force:true});}
}

/** Replaces one plugin on the QA site with a built folder. */
export function install(site,slug,build) {
  if(!/^[a-z0-9][a-z0-9-]*$/.test(slug||'')) throw Error('Give the plugin folder name, such as user-registration');
  mine(site);
  if(!existsSync(build||'')||!readdirSync(build).some(f=>f.endsWith('.php'))) throw Error('No plugin found in '+build);
  const target=pluginDir(site,slug), next=target+'.qa-next';
  if(isWorkingCopy(target)) throw Error('A working copy is installed there. Leave it alone: '+target);
  rmSync(next,{recursive:true,force:true});
  // Copy first, so a failed copy leaves the installed plugin in place.
  cpSync(build,next,{recursive:true,filter:from=>from===build||!SKIP.includes(basename(from))});
  rmSync(target,{recursive:true,force:true});
  renameSync(next,target);
  return {installed:target,from:build};
}

/** Turns the environment file Local writes for each site into variables and program folders. */
export function parseEnvrc(text) {
  const env={}, dirs=[];
  for(const [,key,value] of text.matchAll(/^export (\w+)="?([^"\n]*)"?\r?$/gm)) {
    if(key==='PATH') dirs.unshift(value.replace(/:\$PATH$/,''));
    else env[key]=value;
  }
  return {env,dirs};
}

/** Runs WP-CLI on the QA site with the PHP that Local gives it, or with wp from PATH elsewhere. */
export function wp(site,args,input) {
  mine(site);
  const options={cwd:site,input,encoding:'utf8',maxBuffer:64*1024*1024,windowsHide:true,stdio:['pipe','pipe','pipe']}, envrc=join(site,'../.envrc');
  if(!existsSync(envrc)) return execFileSync('wp',args,options);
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
  const own=join(homedir(),'.ur-qa',exe('cloudflared')), file=join(site,TUNNEL), host=new URL(wp(site,['option','get','home']).trim()).host;
  rmSync(file,{force:true});
  mkdirSync(join(site,'wp-content/mu-plugins'),{recursive:true});
  copyFileSync(fileURLToPath(new URL('./qa-tunnel.php',import.meta.url)),join(site,'wp-content/mu-plugins/qa-tunnel.php'));
  let opened=false;
  const child=spawn(existsSync(own)?own:'cloudflared',['tunnel','--no-autoupdate','--url','http://'+host,'--http-host-header',host],{stdio:['ignore','ignore','pipe'],windowsHide:true});
  const stop=()=>{rmSync(file,{force:true});child.kill();};
  child.on('error',()=>{console.error('Install cloudflared first. See references/payments-setup.md.');process.exitCode=1;});
  child.on('exit',()=>{rmSync(file,{force:true});process.exit();});
  child.stderr.on('data',text=>{
    const url=String(text).match(/https:\/\/[a-z0-9-]+\.trycloudflare\.com/)?.[0];
    if(url&&!opened) {
      opened=true;
      writeFileSync(file,url);
      publicIp(new URL(url).hostname).then(()=>console.log(url),error=>{console.error('The tunnel never became reachable: '+error.message);process.exitCode=1;child.kill();});
    }
  });
  // Removing the address file stops the tunnel. Windows does not deliver stop signals to it.
  const watch=setInterval(()=>{if(opened&&!existsSync(file)) {clearInterval(watch);child.kill();}},1000);
  for(const signal of ['SIGINT','SIGTERM','SIGHUP']) process.on(signal,()=>{stop();process.exit();});
}

/** Finds a site by its Local name or domain, or by its WordPress folder. */
export function find(name) {
  if(!name) throw Error('Name a site from the list, or give its WordPress folder');
  return listSites().find(s=>[s.name,s.url.slice(8)].some(n=>n.toLowerCase()===name.toLowerCase()))?.site||resolve(name);
}

if(import.meta.url===pathToFileURL(process.argv[1]||'').href) {
  const [cmd,name,...rest]=process.argv.slice(2);
  const print=value=>console.log(JSON.stringify(value,null,2));
  const run={
    list:()=>print(listSites()),
    claim:()=>print(claim(find(name))),
    install:()=>print(install(find(name),rest[0],resolve(rest[1]||''))),
    take:()=>print(take(name)),
    free:()=>print(free(find(name),rest[0])),
    reset:()=>print(reset(find(name))),
    setup:()=>process.stdout.write(setup(find(name))),
    close:()=>process.stdout.write(close(find(name))),
    wp:()=>process.stdout.write(wp(find(name),rest)),
    tunnel:()=>tunnel(find(name)),
  }[cmd];
  if(!run) throw Error('Use list, claim SITE, take RUN, free SITE RUN, install SITE PLUGIN_FOLDER BUILD_DIR, setup SITE, tunnel SITE, close SITE, wp SITE ARGS or reset SITE');
  run();
}
