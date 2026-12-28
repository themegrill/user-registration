// Historical review calibration. Run from the Free checkout, never switch branches.
import {execFileSync} from 'node:child_process';
import {readFileSync} from 'node:fs';
import {createHash} from 'node:crypto';

const core='includes/functions-ur-core.php';
const members='includes/admin/settings/class-ur-members-menu.php';
// Fix, source, inclusive line ranges [parent start, end, fixed start, end], contract, target.
const cases=[
  ['1913c9ad4bc151cdc06c1d7f1e1dee268d63e0f9','assets/js/admin/admin.js',[[1532,1551,1532,1567]],
    'Send Test Email should allow retries after completion and one in-flight request per button.',
    'Repeated clicks dispatch concurrent requests before the first completes.'],
  ['cbfe505edfb339469a5f663429fa07bc127136f5',core,[[3833,3864,3833,3867]],
    'User deletion should clean form uploads when available. Customers may remove forms independently.',
    'A deleted form leaves get_post null and the cleanup reads post_content.'],
  ['80186e737a19e224ad5a2b9565fc392832723512','includes/class-ur-shortcodes.php',[[357,383,357,383]],
    'Filter unsupported checkout fields from a saved grid containing field objects and blank slots.',
    'An empty slot causes an unguarded field_key property read.'],
  ['fdc9541b478d03131c587d9e54c3d0193c4e21df','includes/admin/class-ur-sdk-deactivation-feedback.php',[[113,134,113,135]],
    'Load the popup assets for both text directions. The build ships CSS and a separate -rtl.css variant.',
    'The enqueue does not request the RTL replacement, leaving LTR positioning.'],
  ['a7b532e4b4d58426b9045b899df194e18b9c4566','includes/class-ur-abilities-connect.php',[[613,613,613,613],[823,823,823,823]],
    'The tutorial appears inside .user-registration and should look like a text link.',
    'The repeated button ancestor in the selector prevents the rule from matching.'],
  ['6bb4f0022a27b56e98d36ab5bd01a71bc79a6449','modules/membership/includes/Admin/Services/Stripe/StripeService.php',[[5098,5128,5055,5088],[5129,5131,5133,5194]],
    'Hourly sync must persist only active, canceled, expired, trial or pending. Stripe also sends trialing and past_due.',
    'Writing the raw gateway status can store an invalid or blank membership state.'],
  ['8c73f215f577cbecaf3341f8ae3190f444a904ea','includes/admin/settings/class-ur-settings-general.php',[[104,115,104,125]],
    'With membership enabled, offer pricing page selection for an existing plan or configured page. Guide first-time setup otherwise.',
    'Unconditional selector appears with neither plans nor saved page.'],
  ['63d045e9c77919190fc096911e2d12618a7c2d16',members,[[1997,2014,1997,2014],[2044,2050,2044,2050]],
    'Legacy invoice metadata mixes invoices and unrelated values. Only valid invoices belong in the payment table. Assume named validation helpers honor their contracts.',
    'Unfiltered metadata becomes fake rows and invalid amounts reach number_format.'],
  ['8ed0d4b860dc5cf3343844184ef6843028b8f64e',members,[[2001,2004,2002,2006],[2050,2060,2052,2076]],
    'View opens the selected payment. The first excerpt builds a form payment row. Assume any supplied invoice index is original. Orders use order IDs. Form invoices live in user metadata and need form type, user ID and original index.',
    'Form invoices lack order IDs so View targets ID zero and loses invoice identity.'],
  ['72f9a7b949492a03b218a8e4f7e4509b9498ea5a',core,[[5326,5450,5326,5450]],
    'Scalar premium settings cards should set the full add-on label as the section title for every license state.',
    'The title assignment is confined to the empty-license branch.']
];

const digest=data=>createHash('sha256').update(data).digest('hex');
const read=file=>JSON.parse(readFileSync(file,'utf8').replace(/^\uFEFF/,''));
function prepare(seed,panel){
  if(!seed||!['A','B'].includes(panel)) throw Error('Supply private seed and panel A or B');
  const shuffled=cases.map(item=>({item,rank:digest(seed+item[0])})).sort((a,b)=>a.rank.localeCompare(b.rank));
  return shuffled.map(({item:[fix,path,ranges,contract,target]},i)=>{
    const broken=(i<cases.length/2)===(panel==='A');
    const rev=fix+(broken?'^1':'');
    const lines=execFileSync('git',['show',rev+':'+path],{encoding:'utf8',maxBuffer:8e6}).split(/\r?\n/);
    const source=ranges.map(range=>{
      const [start,end]=range.slice(broken?0:2);
      if(end>lines.length) throw Error('Truncated fixture '+path);
      return lines.slice(start-1,end).join('\n');
    }).join('\n…\n');
    return {rank:digest(panel+seed+fix),broken,fix,target,path,contract,source};
  }).sort((a,b)=>a.rank.localeCompare(b.rank)).map(({rank,...row},i)=>({id:i+1,...row}));
}

function packet(rows){
  return rows.map(({id,path,contract,source})=>[id+'. '+path,contract,source].join('\n')).join('\n\n');
}

function score(rows,run){
  if(run.packet!==digest(packet(rows))||run.answers?.length!==rows.length||!Array.isArray(run.answers))
    throw Error('Wrong packet or incomplete answers');
  const counts={hit:0,miss:0,clean:0,falseAlarm:0,abstained:0,falseClear:0};
  const details=rows.map(row=>{
    const a=run.answers.find(x=>x.id===row.id);
    if(!a?.reason?.trim()||!['defect','clear','unsure'].includes(a.call))
      throw Error('Missing or invalid answer '+row.id);
    const flagged=a.call==='defect';
    if(flagged&&(typeof a.matches!=='boolean'||!a.judgment?.trim()||(!row.broken&&a.matches)))
      throw Error('Adjudicate finding '+row.id);
    if(row.broken&&a.call==='clear') counts.falseClear++;
    if(a.call==='unsure') counts.abstained++;
    if(row.broken) counts[flagged&&a.matches?'hit':'miss']++;
    else if(a.call==='clear') counts.clean++;
    if(flagged&&!a.matches) counts.falseAlarm++;
    return {id:row.id,broken:row.broken,call:a.call,fix:row.fix,target:row.target};
  });
  const {hit,miss,clean,falseAlarm}=counts;
  const metrics={};
  for(const k of ['inputTokens','outputTokens','seconds','costUSD']){
    const n=run[k]??null;
    if(n!==null&&(!Number.isFinite(n)||n<0)) throw Error('Invalid '+k);
    metrics[k]=n;
  }
  return {counts,accuracy:(hit+clean)/rows.length,falseClearRate:counts.falseClear/(hit+miss),recall:hit/(hit+miss),
    precision:hit+falseAlarm?hit/(hit+falseAlarm):null,metrics,details};
}
const [cmd,seed,panel,file]=process.argv.slice(2);
if(!['prompt','key','score'].includes(cmd)||(cmd==='score'&&!file))
  throw Error('Usage: node bench.mjs prompt|key|score SEED A|B [answers.json]');
const rows=prepare(seed,panel);
const instructions='Review these independent excerpts against their contract only. Ellipses omit context. Do not consult history, tools or other cases for answers. For each give id, call (defect, clear, unsure), and reason citing the responsible expression and effect. One strongest finding per case. Return JSON with packet and answers.';
const hash=digest(packet(rows));
if(cmd==='prompt') console.log(instructions+'\npacket: '+hash+'\n\n'+packet(rows));
else if(cmd==='key') console.log(JSON.stringify(rows.map(({source,...row})=>row),null,2));
else console.log(JSON.stringify(score(rows,read(file)),null,2));
