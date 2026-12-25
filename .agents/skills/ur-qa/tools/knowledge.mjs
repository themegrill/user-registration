import {readFileSync,readdirSync,existsSync} from 'node:fs';
import {resolve,join,dirname} from 'node:path';
import {fileURLToPath} from 'node:url';

const text = value => typeof value === 'string' && value.trim().length > 0;
const strings = value => Array.isArray(value) && value.length && value.every(text);
const fields = new Set(['id','status','checked','paths','symbol','evidence','testIntent',
  'scope','trigger','expected','replaces','reason','related']);
const states = new Set(['verified','source-observed, runtime unverified','needs revalidation','retired']);

export function audit(files) {
  const ids = new Map(), errors = [], warnings = [];
  for (const [file,body] of Object.entries(files)) {
    const limit = file==='knowledge/README.md' ? 100 : file.endsWith('SKILL.md') ? 200 :
      file.startsWith('knowledge/') ? 250 : 300;
    if (body.trimEnd().split(/\r?\n/).length > limit) warnings.push(file+' exceeds '+limit+' lines');
    if (!file.endsWith('.json')) continue;
    let entries;
    try { entries = JSON.parse(body); } catch { errors.push(file+' invalid JSON'); continue; }
    if (!Array.isArray(entries)) { errors.push(file+' needs an array'); continue; }
    for (const item of entries) {
      if (!text(item?.id) || !/^[a-z0-9]+(?:[.-][a-z0-9]+)+$/.test(item.id)) {
        errors.push(file+' invalid stable ID'); continue;
      }
      const key = file+' / '+item.id;
      if (ids.has(item.id)) errors.push(key+' duplicates '+ids.get(item.id));
      ids.set(item.id,file);
      if (!states.has(item.status) || !strings(item.paths) || !strings(item.evidence) ||
          !text(item.testIntent) || !/^\d{4}-\d{2}-\d{2}$/.test(item.checked) ||
          !Number.isFinite(Date.parse(item.checked)) ||
          new Date(item.checked).toISOString().slice(0,10)!==item.checked)
        errors.push(key+' missing or invalid evidence, date, paths, status or test intent');
      if (item.status==='retired' && !text(item.reason)) errors.push(key+' requires retirement reason');
      if (Object.keys(item).some(k=>!fields.has(k))) errors.push(key+' unexpected field, keep run data separate');
      const lines=JSON.stringify({...item,paths:[]},null,2).split('\n');
      if (lines.length>15 || item.paths?.length>15 || JSON.stringify(item).length>1600)
        warnings.push(key+' review entry size');
    }
  }
  return {errors,warnings};
}

const script = fileURLToPath(import.meta.url);
if (process.argv[1] && resolve(process.argv[1])===script) {
  const skill=dirname(dirname(script)), files={};
  for(const dir of ['.','knowledge','references','playbooks','templates'])
    for(const name of readdirSync(join(skill,dir)))
      if(/\.md$/.test(name) || (dir==='knowledge' && /\.json$/.test(name)))
        files[dir==='.'?name:dir+'/'+name]=readFileSync(join(skill,dir,name),'utf8').replace(/^\uFEFF/,'');
  const result=audit(files);
  const front=files['SKILL.md'].split(/^---\s*$/m)[1]||'';
  if(!/^name: ur-qa\s*$/m.test(front)||!/^description: Use when .+/m.test(front))
    result.errors.push('Check ur-qa name and trigger description in SKILL.md');
  for(const [file,body] of Object.entries(files))
    for(const [,link] of body.matchAll(/\]\(([^)]+)\)/g))
      if(!/^(?:https?:|#)/.test(link)&&!existsSync(resolve(skill,dirname(file),link.split('#')[0])))
        result.errors.push(file+' missing link '+link);
  console.log(JSON.stringify({files:Object.keys(files).length,...result},null,2));
  if(result.errors.length) process.exitCode=1;
}
