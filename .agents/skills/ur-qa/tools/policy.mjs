const filled = v => typeof v === 'string' && v.trim().length > 0;
const list = a => Array.isArray(a) && a.length && a.every(filled);
const blockers = ['regression','incomplete','ui-blocker','security'];
// An existing bug is only excused with proof that the base build has it too.
const nonBlocking = (f,found) => filled(f.key) && f.confirmed===true && (f.type==='suggestion' || (f.type==='existing' && filled(f.baseEvidence) && found(f.baseEvidence)));
const results = ['PASS','FAIL','BLOCKED','NOT TESTED','NEEDS CLARIFICATION','N/A'];
// Fail closed: a value other than false or true is an unsettled suspicion.
const unsettled = item => ![undefined,null,false,true].includes(item.security);
const sensitive = item => item.security===true || unsettled(item) || item.type==='security';
/** True when any part of the run must stay off public GitHub. */
export const privateRun = r => sensitive(r) || (r.cases||[]).some(sensitive) || (r.findings||[]).some(sensitive);
/** Returns the verdict for a ledger and the reasons it cannot pass. */
export function gate(r,current,proof=()=>true,retired=new Set(),unverified=new Set()) {
  const found=proof.found??proof;
  const gaps=proof.verifyPlan?.(r,current)??[], notRun=[], release=r.mode==='release';
  const planned=gaps.length===0;
  const check=(ok,msg)=>{ if(!ok) gaps.push(msg); };
  const stable=filled(current) && current===r.before && current===r.after;
  check(stable,'Recheck the installed and current build identities');
  check(['pre','formal','release'].includes(r.mode),'Resolve QA mode');
  check(r.mode!=='formal'||r.codeReview===true,'Confirm completed Code Review');
  check(filled(r.environment)&&r.reviewed===true,'Record environment and independent coverage review');
  check(list(r.scope)&&list(r.products),'Missing impact inventory');
  check(r.sync==='unaffected' ? filled(r.syncReason) :
    filled(r.syncEvidence)&&(r.sync==='actual'||(!release&&r.sync==='projected'&&filled(r.followUp))),
    'Verify integration and sync');
  if(release) check(r.major===false||(r.major===true&&r.approvedBuild===current&&filled(r.approval)),'Verify release plan approval');
  check(r.sync!=='projected'||r.products?.includes('Pro'),'Verify Pro coverage');
  check(![r,...(r.cases||[]),...(r.findings||[])].some(unsettled),'Resolve private review');
  const ids=new Set(), passed=[], excluded=[], failures=[], replacements=new Map();
  for(const c of r.cases||[]) {
    const name=c.id||'unnamed';
    check(filled(c.id)&&!ids.has(c.id),'Missing or duplicate case ID '+name);
    ids.add(c.id);
    check(c.result===undefined||results.includes(c.result),name+' has an unknown result: '+c.result);
    if(stable && filled(c.build) && c.build!==current && filled(c.supersededBy)) {
      const replacement=r.cases.find(x=>x.id===c.supersededBy);
      if(replacement?.build===current && replacement.required===true && replacement.product===c.product
        && list(c.scope) && list(replacement.scope) && c.scope.every(s=>replacement.scope.includes(s))
        && replacement.method===c.method && replacement.steps===c.steps && replacement.expected===c.expected
        && replacement.kind===c.kind && replacement.from===c.from && (!c.real || replacement.real)) {
        replacements.set(c,replacement);
        continue;
      }
    }
    check(!c.supersededBy,name+' invalid replacement');
    if(c.result==='N/A') {
      check(stable&&c.build===current&&filled(c.product)&&list(c.scope),name+' stale or incomplete exclusion');
      const verified=filled(c.reason)&&filled(c.evidence)&&found(c.evidence)&&c.required===false;
      check(verified,name+' needs verified exclusion');
      if(verified&&list(c.scope)) excluded.push(c);
      continue;
    }
    const problem=c.result==='PASS'&&proof.verifyPass?.(r,c);
    if(problem) gaps.push(name+' '+problem);
    const proven=!problem&&stable&&c.build===current&&[c.expected,c.steps,c.actual,c.evidence,c.method,c.product].every(filled)&&found(c.evidence)&&list(c.scope);
    const valid=proven&&['browser','sandbox','manual-live','cli','api'].includes(c.method)
      &&(!c.real||['browser','sandbox','manual-live'].includes(c.method));
    if(c.result==='PASS'&&(!planned||!proven||(c.required!==false&&!valid))) unverified.add(c);
    if(c.result==='FAIL' && c.required===false && c.confirmed===true && valid && filled(c.reason)
      && filled(c.finding) && r.findings?.some(f=>f.key===c.finding && nonBlocking(f,found))) continue;
    if(c.result==='FAIL'&&c.confirmed===true&&valid) { failures.push(name); continue; }
    if(c.required===false && c.result!=='FAIL') {
      check(filled(c.reason),name+' missing optional rationale');
      if(c.result==='PASS') check(proven,name+' PASS without evidence');
      else notRun.push(name+' '+(c.result||'NOT TESTED')+': '+c.reason);
      continue;
    }
    check(c.required===true&&valid&&c.result==='PASS',name+' '+(c.result||'NOT TESTED')+' or evidence missing');
    if(c.required===true&&valid&&c.result==='PASS') passed.push(c);
  }
  for(const s of r.scope||[]) check(passed.some(c=>c.scope.includes(s)&&c.method!=='mock'),'Unverified scope '+s);
  for(const p of r.products||[]) {
    const cases=passed.filter(c=>c.product===p);
    // A pass in one edition says nothing about the same behavior in another.
    for(const s of r.scope||[]) check([...cases,...excluded.filter(c=>c.product===p)].some(c=>c.scope.includes(s)),'Unverified '+s+' in '+p);
    check(cases.length,'No required pass for '+p);
    if(release) {
      check(cases.some(c=>c.kind==='fresh'),'Fresh install '+p);
      check(cases.some(c=>c.kind==='upgrade'&&filled(c.from)&&c.from===r.previous?.[p]),'Prior release upgrade '+p);
    }
  }
  for(const f of r.findings||[]) {
    if(nonBlocking(f,found)) continue;
    const linked=(r.cases||[]).filter(c=>c.build===f.build&&c.finding===f.key&&c.result==='FAIL');
    if(filled(f.key)&&f.confirmed===true&&f.build!==current&&linked.length&&
      linked.every(c=>passed.includes(replacements.get(c)))) continue;
    check(filled(f.key)&&f.confirmed===true&&stable&&f.build===current&&blockers.includes(f.type),'Resolve finding '+f.key);
    if(stable&&f.build===current&&f.confirmed===true&&blockers.includes(f.type)) failures.push(f.key);
  }
  if(planned) for(const [prev,next] of replacements) if(passed.includes(next)) retired.add(prev);
  const verdict=failures.length?(release?'NO-GO':'FAIL'):gaps.length?(release?'HOLD':'INCOMPLETE'):(release?'GO':'PASS');
  return {verdict,gaps,failures:[...new Set(failures)],notRun,nonBlocking:(r.findings||[]).filter(f=>nonBlocking(f,found)).map(f=>f.type+': '+f.key)};
}
const labels={UNVERIFIED:['⚠️ Unverified','unverified'],PASS:['✅ Pass','passed'],FAIL:['❌ Fail','failed'],BLOCKED:['⛔ Blocked','blocked'],'NOT TESTED':['⚪ Not tested','not tested'],'NEEDS CLARIFICATION':['❓ Needs an answer','waiting for an answer'],'N/A':['➖ Does not apply','not applicable']};
const cell=text=>String(text||'').replace(/\s+/g,' ').replaceAll('|','\\|').trim();
/** Result line, counts and one table row for every case, so a report cannot leave out what passed or failed. */
export function report(r,current,found=()=>true) {
  const retired=new Set(), unverified=new Set();
  const {verdict}=gate(r,current,found,retired,unverified), icon={PASS:'✅',GO:'✅',FAIL:'❌','NO-GO':'❌'}[verdict]||'⚠️';
  const cases=(r.cases||[]).filter(c=>!retired.has(c)), many=new Set(cases.map(c=>c.product)).size>1;
  const label=c=>unverified.has(c)?labels.UNVERIFIED:labels[c.result]||labels['NOT TESTED'];
  const counts=Object.values(labels).map(([,word])=>[cases.filter(c=>label(c)[1]===word).length,word]).filter(([n])=>n).map(([n,word])=>n+' '+word);
  const row=cells=>'| '+cells.join(' | ')+' |', head=['#','Test',...(many?['Edition']:[]),'Result','What happened'];
  return [`**QA result: ${icon} ${verdict}**`,'',`**${cases.length} test${cases.length===1?'':'s'}:** ${counts.join(', ')}`,'',row(head),row(head.map(()=>'---')),
    ...cases.map((c,i)=>row([i+1,cell(c.test||c.steps),...(many?[cell(c.product)]:[]),label(c)[0],cell(c.result==='PASS'||c.result==='FAIL'?c.actual:c.reason||c.actual)]))].join('\n');
}
/** Lists the GitHub writes a finished run still needs. */
export function actions(r,current,proof=()=>true,result=gate(r,current,proof)) {
  if(privateRun(r)||r.mode!=='formal'||r.codeReview!==true||!filled(current)||current!==r.before||current!==r.after) return [];
  const out=[], seen=new Set();
  for(const f of r.findings||[]) {
    if(!filled(f.key)||seen.has(f.key)||f.build!==current||f.confirmed!==true) continue;
    seen.add(f.key);
    if(['regression','ui-blocker'].includes(f.type)) out.push({action:'child',key:f.key});
    if(nonBlocking(f,proof.found??proof)) out.push({action:'independent',key:f.key});
  }
  out.push({action:'parent-report',verdict:result.verdict});
  out.push({action:'project',status:({FAIL:'In progress',PASS:'Ready To Merge',INCOMPLETE:'QA review'})[result.verdict]});
  return out;
}
