// Finds the QA site, hands a site to QA, and swaps the plugin build on it.
import {cpSync,existsSync,lstatSync,readFileSync,readdirSync,renameSync,rmSync,writeFileSync} from 'node:fs';
import {homedir,platform} from 'node:os';
import {basename,join,resolve} from 'node:path';
import {pathToFileURL} from 'node:url';
const MARKER='wp-content/ur-qa-site.json';
const SKIP=['.git','node_modules'];
const localSites=()=>join({win32:process.env.APPDATA||'',darwin:join(homedir(),'Library/Application Support')}[platform()]||join(homedir(),'.config'),'Local/sites.json');
const pluginDir=(site,slug='')=>join(site,'wp-content/plugins',slug);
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

/** Replaces one plugin on the QA site with a built folder. */
export function install(site,slug,build) {
  if(!/^[a-z0-9][a-z0-9-]*$/.test(slug||'')) throw Error('Give the plugin folder name, such as user-registration');
  if(!existsSync(join(site,MARKER))) throw Error('This is not the QA site: '+site);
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

if(import.meta.url===pathToFileURL(process.argv[1]||'').href) {
  const [cmd,name,slug,build]=process.argv.slice(2);
  const known=listSites(), site=()=>{
    if(!name) throw Error('Name a site from the list, or give its WordPress folder');
    return known.find(s=>[s.name,s.url.slice(8)].some(n=>n.toLowerCase()===name.toLowerCase()))?.site||resolve(name);
  };
  const run={list:()=>known,claim:()=>claim(site()),install:()=>install(site(),slug,resolve(build||''))}[cmd];
  if(!run) throw Error('Use list, claim SITE, or install SITE PLUGIN_FOLDER BUILD_DIR');
  console.log(JSON.stringify(run(),null,2));
}
