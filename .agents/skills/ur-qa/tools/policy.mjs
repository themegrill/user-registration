const filled = v => typeof v === 'string' && v.trim().length > 0;
const list = a => Array.isArray(a) && a.length && a.every(filled);
const blockers = ['regression','incomplete','ui-blocker'];
export function gate(r,current) {
  const gaps=[], release=r.mode==='release';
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
  const ids=new Set(), passed=[], failures=[];
  for(const c of r.cases||[]) {
    const name=c.id||'unnamed';
    check(filled(c.id)&&!ids.has(c.id),'Missing or duplicate case ID '+name);
    ids.add(c.id);
    if(stable && filled(c.build) && c.build!==current && filled(c.supersededBy)) {
      const replacement=r.cases.find(x=>x.id===c.supersededBy);
      if(replacement?.build===current && replacement.required===true && replacement.product===c.product
        && list(c.scope) && list(replacement.scope) && c.scope.every(s=>replacement.scope.includes(s))
        && replacement.kind===c.kind && replacement.from===c.from && (!c.real || replacement.real)) continue;
    }
    if(c.result==='N/A') {
      check(filled(c.reason)&&filled(c.evidence)&&c.required===false,name+' needs verified exclusion');
      continue;
    }
    const valid=stable&&c.build===current&&[c.expected,c.steps,c.actual,c.evidence,c.method,c.product].every(filled)
      &&list(c.scope)&&['browser','sandbox','manual-live','cli','api'].includes(c.method)
      &&(!c.real||['browser','sandbox','manual-live'].includes(c.method));
    if(c.result==='FAIL' && c.required===false && c.confirmed===true && valid && filled(c.reason)
      && filled(c.finding) && r.findings?.some(f=>f.key===c.finding && f.confirmed===true
        && f.build===current && ['existing','suggestion'].includes(f.type))) continue;
    if(c.result==='FAIL'&&c.confirmed===true&&valid) failures.push(name);
    if(c.required===false && c.result!=='FAIL') {
      check(filled(c.reason),name+' missing optional rationale');
      continue;
    }
    check(c.required===true&&valid&&c.result==='PASS',name+' '+(c.result||'NOT TESTED')+' or evidence missing');
    if(c.required===true&&valid&&c.result==='PASS') passed.push(c);
  }
  for(const s of r.scope||[]) check(passed.some(c=>c.scope.includes(s)&&c.method!=='mock'),'Unverified scope '+s);
  for(const p of r.products||[]) {
    const cases=passed.filter(c=>c.product===p);
    check(cases.length,'No required pass for '+p);
    if(release) {
      check(cases.some(c=>c.kind==='fresh'),'Fresh install '+p);
      check(cases.some(c=>c.kind==='upgrade'&&filled(c.from)&&c.from===r.previous?.[p]),'Prior release upgrade '+p);
    }
  }
  for(const f of r.findings||[]) {
    check(filled(f.key)&&f.confirmed===true&&stable&&f.build===current&&[...blockers,'existing','suggestion'].includes(f.type),'Resolve finding '+f.key);
    if(stable&&f.build===current&&f.confirmed===true&&blockers.includes(f.type)) failures.push(f.key);
  }
  const verdict=failures.length?(release?'NO-GO':'FAIL'):gaps.length?(release?'HOLD':'INCOMPLETE'):(release?'GO':'PASS');
  return {verdict,gaps,failures:[...new Set(failures)]};
}
export function actions(r,current) {
  if(r.mode!=='formal'||r.codeReview!==true||!filled(current)||current!==r.before||current!==r.after) return [];
  const result=gate(r,current), out=[], seen=new Set();
  for(const f of r.findings||[]) {
    if(!filled(f.key)||seen.has(f.key)||f.build!==current||f.confirmed!==true) continue;
    seen.add(f.key);
    if(['regression','ui-blocker'].includes(f.type)) out.push({action:'child',key:f.key});
    if(['existing','suggestion'].includes(f.type)) out.push({action:'independent',key:f.key});
  }
  out.push({action:'parent-report',verdict:result.verdict});
  out.push({action:'project',status:({FAIL:'In progress',PASS:'Ready To Merge',INCOMPLETE:'QA review'})[result.verdict]});
  return out;
}
export function score(expected,observed) {
  if(!list(expected)||!Array.isArray(observed)||!observed.every(filled)) throw Error('Supply known case IDs and adjudicated observed IDs');
  const truth=new Set(expected), found=new Set(observed);
  const hits=[...truth].filter(id=>found.has(id)).length;
  return {hits,missed:truth.size-hits,extra:found.size-hits,recall:hits/truth.size,precision:found.size?hits/found.size:null};
}
