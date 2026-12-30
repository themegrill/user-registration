const filled = v => typeof v === 'string' && v.trim().length > 0;
const list = a => Array.isArray(a) && a.length && a.every(filled);
const blockers = ['regression','incomplete','ui-blocker','security'];
const blockerTitles = {regression:'Regression',incomplete:'Requirement not met','ui-blocker':'UI blocker',security:'Security problem'};
// An existing bug is only excused with proof that the base build has it too.
const nonBlocking = (f,found) => filled(f.key) && f.confirmed===true && (f.type==='suggestion' || (f.type==='existing' && filled(f.baseEvidence) && found(f.baseEvidence)));
const TITLE_CHARS = 60;
export const impacts = ['low','medium','high','critical'];
const riskSources = ['issue','code review','diff','challenger','playbook','exploration'];
const openResults = ['BLOCKED','NOT TESTED','NEEDS CLARIFICATION'];
const results = ['PASS','FAIL','BLOCKED','NOT TESTED','NEEDS CLARIFICATION','N/A'];
// Fail closed: a value other than false or true is an unsettled suspicion.
const unsettled = item => ![undefined,null,false,true].includes(item.security);
const sensitive = item => item.security===true || unsettled(item) || item.type==='security';
/** Changes this big need a fresh challenger, whoever tests them. */
export const needsChallenge = r => r.mode==='release' || ['high','critical'].includes(r.impact);
const risksOf = r => Array.isArray(r.risks)?r.risks:[];
/** True when any part of the run must stay off public GitHub. */
export const privateRun = r => sensitive(r) || [...(r.cases||[]),...(r.findings||[]),...risksOf(r).filter(Boolean)].some(sensitive);
// How a gap names a test or finding. The report swaps in the numbers and names a reader can see.
const byId={case:id=>id,finding:key=>key};
/** Returns the verdict for a ledger and the reasons it cannot pass. */
export function gate(r,current,proof=()=>true,retired=new Set(),unverified=new Set(),settled=new Map(),say=byId) {
  const found=proof.found??proof;
  const gaps=proof.verifyPlan?.(r,current,say)??[], notRun=[], release=r.mode==='release';
  const planned=gaps.length===0;
  const check=(ok,msg)=>{ if(!ok) gaps.push(msg); };
  const stable=filled(current) && current===r.before && current===r.after;
  check(stable,'The installed build could not be confirmed. Check which build is on the site and test it again');
  check(['pre','formal','release'].includes(r.mode),'Say what kind of QA this is: pre, formal or release');
  check(r.mode!=='formal'||r.codeReview===true,'Confirm that code review is finished');
  check(filled(r.environment)&&r.reviewed===true,'Record the test setup, and have someone else check that the tests cover enough');
  check(impacts.includes(r.impact),'Say how much this change can hurt: low, medium, high or critical');
  const risks=risksOf(r);
  check(risks.length,'List every risk from the issue, the code review, the diff and the challenger, each with its test');
  if(needsChallenge(r)) {
    check(filled(r.challenge)&&found(r.challenge)&&r.challenge!==r.review,'Get a fresh challenger to look for what could break, before this passes');
    check(risks.some(k=>k?.source==='challenger'),'Test what the challenger found');
  }
  check(list(r.scope)&&list(r.products),'List what this change affects and which editions it ships in');
  check(r.sync==='unaffected' ? filled(r.syncReason) :
    filled(r.syncEvidence)&&(r.sync==='actual'||(!release&&r.sync==='projected'&&filled(r.followUp))),
    'Show the change working in Pro after the sync, or say why Pro is not affected');
  if(release) check(r.major===false||(r.major===true&&r.approvedBuild===current&&filled(r.approval)),'Get approval for the release test plan');
  check(r.sync!=='projected'||r.products?.includes('Pro'),'Test it in Pro too');
  check(![r,...(r.cases||[]),...(r.findings||[]),...risksOf(r).filter(Boolean)].some(unsettled),'Decide whether this is a security matter before anything is shared');
  // A result counts only with its own evidence, gathered on the current build.
  const judge=c=>{
    const problem=c.result==='PASS'?proof.verifyPass?.(r,c):c.result==='FAIL'&&proof.verifyInstall?.(r,c);
    const proven=!problem&&stable&&c.build===current&&[c.expected,c.steps,c.actual,c.evidence,c.method,c.product].every(filled)&&found(c.evidence)&&list(c.scope);
    const valid=proven&&['browser','sandbox','manual-live','cli','api'].includes(c.method)
      &&(!c.real||['browser','sandbox','manual-live'].includes(c.method));
    return {problem,proven,valid};
  };
  const regressions=[], newBlockers=[], disputed=new Set(), unreproduced=new Set();
  const ids=new Set(), passed=[], excluded=[], failures=[], replacements=new Map();
  for(const c of r.cases||[]) {
    const name=c.id||'unnamed', shown=say.case(name);
    check(filled(c.id)&&!ids.has(c.id),'A test has no ID or repeats one: '+name);
    ids.add(c.id);
    check(c.result===undefined||results.includes(c.result),shown+': unknown result "'+c.result+'"');
    if(stable && filled(c.build) && c.build!==current && filled(c.supersededBy)) {
      const replacement=r.cases.find(x=>x.id===c.supersededBy);
      // Only a row that could never block may be cleared by an optional retest, and only by a real pass.
      const optional=c.required===false&&!c.material&&!c.reported;
      if(replacement?.build===current && (replacement.required===true||(optional&&replacement.required===false
          &&replacement.result==='PASS'&&judge(replacement).valid)) && replacement.product===c.product
        && list(c.scope) && list(replacement.scope) && c.scope.every(s=>replacement.scope.includes(s))
        && replacement.method===c.method && replacement.steps===c.steps && replacement.expected===c.expected
        && replacement.kind===c.kind && replacement.reported===c.reported && replacement.from===c.from && (!c.real || replacement.real)) {
        replacements.set(c,replacement);
        continue;
      }
    }
    check(!c.supersededBy,shown+': the retest does not match the test it replaces');
    check(c.reported===undefined||typeof c.reported==='boolean',shown+': "reported" must be true or false');
    check(!c.reported||c.required===true,shown+': the test of the reported bug must be a required test');
    check(!c.material||(c.material===true&&c.required===true&&filled(c.reason)),shown+': a serious risk needs a required test and a reason');
    if(c.result==='N/A') {
      const complete=stable&&c.build===current&&filled(c.product)&&r.products?.includes(c.product)
        &&list(c.scope)&&c.scope.every(s=>r.scope?.includes(s))&&!c.supersededBy&&!c.material&&!c.reported;
      check(complete,shown+': marked "does not apply" on an old build or with details missing');
      const verified=filled(c.reason)&&filled(c.evidence)&&found(c.evidence)&&c.required===false;
      check(verified,shown+': say why it does not apply and attach proof');
      if(complete&&verified&&planned) {excluded.push(c);settled.set(c,'skip');}
      else unverified.add(c);
      continue;
    }
    // A failure that observed the expected value proves neither a pass nor a defect.
    if(c.result==='FAIL'&&filled(c.actual)&&c.actual===c.expected) {
      settled.set(c,'void'); unverified.add(c);
      gaps.push(shown+': marked as failed, but what was seen is what was expected. Correct one of them');
      continue;
    }
    const {problem,proven,valid}=judge(c);
    if(problem) gaps.push(shown+': '+problem);
    // Seen on an unproven build, so it is not a failure of this one.
    if(problem&&c.result==='FAIL') {settled.set(c,'void');unverified.add(c);continue;}
    if(c.result==='PASS'&&(!planned||!proven||(c.required!==false&&!valid))) unverified.add(c);
    if(c.reported&&c.result==='PASS'&&valid&&planned&&!proof.verifyBase?.(r,c,'FAIL')) {
      unreproduced.add(c);
      gaps.push(shown+': show the same bug happening without this change');
    }
    const excuse=c.result==='FAIL' && c.required===false && c.confirmed===true && valid && filled(c.reason)
      && filled(c.finding) && r.findings?.find(f=>f.key===c.finding && f.type==='existing' && nonBlocking(f,found));
    if(excuse&&!c.material&&!c.reported&&(!proof.verifyBase||
      (excuse.build===current&&proof.verifyBase(r,c,'FAIL')))) {
      settled.set(c,'old');
      continue;
    }
    if(c.result==='FAIL'&&c.confirmed===true&&valid) {
      // An optional "old bug" claim without proof is neither excused nor blamed on this change, unless base passes.
      const claimed=c.required===false&&!c.material&&!c.reported&&r.findings?.some(f=>filled(f.key)&&f.key===c.finding&&f.type==='existing');
      if(claimed&&!proof.verifyBase?.(r,c,'PASS')) {
        settled.set(c,'unproven');
        gaps.push(shown+': failed, and called an older bug without proof. Run it without this change and record the result');
        continue;
      }
      failures.push(name); settled.set(c,'failed'); continue;
    }
    if(c.result==='FAIL'&&stable&&c.build===current) unverified.add(c);
    if(c.required===false && c.result!=='FAIL') {
      check(filled(c.reason),shown+': say why this test is optional');
      if(c.result==='PASS') check(proven,shown+': marked as passed without proof');
      else notRun.push(name+' '+(c.result||'NOT TESTED')+': '+c.reason);
      continue;
    }
    check(c.required===true&&valid&&c.result==='PASS',shown+({PASS:': marked as passed, but the proof is incomplete',
      FAIL:': failed, but the failure is not confirmed with proof yet'}[c.result]||': '+(labels[c.result]||labels['NOT TESTED'])[1]+', so this is still open'));
    if(c.required===true&&valid&&c.result==='PASS') passed.push(c);
  }
  for(const s of r.scope||[]) check(passed.some(c=>c.scope.includes(s)&&c.method!=='mock'),'Nothing has passed yet for: '+s);
  for(const p of r.products||[]) {
    const cases=passed.filter(c=>c.product===p);
    // A pass in one edition says nothing about the same behavior in another.
    for(const s of r.scope||[]) check([...cases,...excluded.filter(c=>c.product===p)].some(c=>c.scope.includes(s)),'Nothing tested yet for '+s+' in '+p);
    check(cases.length,'No required test has passed in '+p);
    if(release) {
      check(cases.some(c=>c.kind==='fresh'),'Test a fresh install of '+p);
      check(cases.some(c=>c.kind==='upgrade'&&filled(c.from)&&c.from===r.previous?.[p]),'Test an update from the previous release of '+p);
    }
  }
  // An optional replacement was accepted above only as an evidenced pass.
  const cleared=c=>{const next=replacements.get(c);return !!next&&(next.required===false||passed.includes(next));};
  // Only a finished required test, or a proven exclusion, closes a risk. A reviewer calling it non-blocking does not.
  const closes=c=>passed.includes(c)||excluded.includes(c)||['failed','old'].includes(settled.get(c));
  const owed=new Set();
  for(const k of risks) {
    const complete=filled(k?.risk)&&riskSources.includes(k.source)&&list(k.cases);
    check(complete,'A risk needs a description, where it came from and a test: '+(k?.risk||'unnamed'));
    if(complete) for(const id of k.cases) {
      // A retest answers for the case it replaced.
      const planned=(r.cases||[]).find(c=>c.id===id), current=replacements.get(planned)||planned;
      if(current&&closes(current)) continue;
      owed.add(current?.id??id);
      gaps.push('Risk not tested yet: '+k.risk+' ('+say.case(current?.id??id)+')');
    }
  }
  // The same failure is proven on the base build, whether or not its test was optional.
  const onBase=c=>settled.get(c)==='old'||(settled.get(c)==='failed'&&proof.verifyBase?.(r,c,'FAIL'));
  for(const f of r.findings||[]) {
    const linked=(r.cases||[]).filter(c=>c.build===f.build&&c.finding===f.key&&c.result==='FAIL');
    // No failed test behind it holds up, so there is no failure behind it yet.
    if(linked.length&&linked.every(c=>settled.get(c)==='void')) continue;
    // Its tests already say which proof is missing.
    const unproven=f.type==='existing'&&linked.some(c=>settled.get(c)==='unproven');
    if(nonBlocking(f,found)) {
      if(proof.verifyBase&&f.type==='existing'&&f.build===current&&!unproven)
        check(linked.some(onBase),'Show that this older bug also happens without this change: '+say.finding(f.key));
      continue;
    }
    if(unproven) continue;
    if(filled(f.key)&&f.confirmed===true&&f.build!==current&&linked.length&&linked.every(cleared)) continue;
    const conflict=f.confirmed!==true&&f.build===current&&linked.some(c=>c.confirmed===true);
    if(conflict) disputed.add(f.key);
    check(filled(f.key)&&f.confirmed===true&&stable&&f.build===current&&blockers.includes(f.type),
      conflict?'Decide whether this is a real bug ('+say.finding(f.key)+'): the test says yes, the notes say no':'An issue found is still undecided: '+say.finding(f.key));
    if(stable&&f.build===current&&f.confirmed===true&&blockers.includes(f.type)) {
      failures.push(f.key);
      // A plan gap already explains why nothing can be filed for it yet.
      if(!planned||(f.type!=='regression'&&f.type!=='ui-blocker')) continue;
      const failed=filled(f.key)?linked.filter(c=>settled.get(c)==='failed'):[];
      if(failed.some(c=>proof.verifyBase?.(r,c,'PASS'))) regressions.push(f.key);
      else if(f.type==='regression') gaps.push('Not yet shown that this change caused it: '+say.finding(f.key)+'. Show it working without the change and failing with it');
      // A screen the base build lacks cannot pass there.
      else if(failed.some(c=>filled(c.noBaseline)&&!proof.verifyBase?.(r,c,'FAIL'))) newBlockers.push(f.key);
      else gaps.push('No separate bug report yet for the screen problem in '+say.finding(f.key)+': it needs a confirmed failed test with proof, and the screen working without this change (or noBaseline if the screen is new)');
    }
  }
  if(planned) for(const prev of replacements.keys()) if(cleared(prev)) retired.add(prev);
  // A reported bug that still fails gets one sub-issue per finding. A test ID never names a defect.
  const unfixed=[];
  for(const c of r.cases||[]) {
    if(!planned||c.reported!==true||settled.get(c)!=='failed') continue;
    if((r.findings||[]).some(f=>filled(f.key)&&f.key===c.finding&&f.build===current)) unfixed.push(c.finding);
    else gaps.push(say.case(c.id||'unnamed')+': the reported bug still happens. Describe it as a finding so one sub-issue can be filed');
  }
  // An open test is either waiting for one exact thing from the user, or unfinished work.
  const open=(r.cases||[]).filter(c=>!replacements.has(c)&&!closes(c)&&(c.required!==false||unverified.has(c)||settled.get(c)==='unproven'));
  const waiting=c=>openResults.includes(c.result)&&filled(c.ask)&&filled(c.tried);
  const asked=new Set(open.filter(waiting).map(c=>c.id));
  const finish=[...new Set([...open.map(c=>c.id),...owed])].filter(id=>!asked.has(id));
  const verdict=failures.length?(release?'NO-GO':'FAIL'):gaps.length?(release?'HOLD':'INCOMPLETE'):(release?'GO':'PASS');
  const linkedTo=f=>(r.cases||[]).filter(c=>c.finding===f.key&&c.build===f.build);
  const known=(r.findings||[]).filter(f=>nonBlocking(f,found)&&(!proof.verifyBase||f.type!=='existing'||linkedTo(f).some(onBase)));
  // An older bug that fails a required test gets its own issue, but is not listed as harmless.
  const accepted=known.filter(f=>!linkedTo(f).some(c=>settled.get(c)==='failed'));
  return {verdict,gaps,regressions:[...new Set(regressions)],newBlockers:[...new Set(newBlockers)],unfixed:[...new Set(unfixed)],disputed:[...disputed],unreproduced:[...unreproduced].map(c=>c.id),failures:[...new Set(failures)],notRun,askUser:open.filter(waiting).map(c=>({case:c.id,ask:c.ask,tried:c.tried})),finish,separate:known.map(f=>f.key),nonBlocking:accepted.map(f=>(f.type==='existing'?'Older bug: ':'Suggestion: ')+(f.note||say.finding(f.key)))};
}
const labels={UNVERIFIED:['⚠️ Unverified','unverified'],PASS:['✅ Pass','passed'],FAIL:['❌ Fail','failed'],UNPROVEN:['❓ Old or new?','failed (old or new?)'],OLD:['⚠️ Old bug','failed (old bug)'],BLOCKED:['⛔ Blocked','blocked'],'NOT TESTED':['⚪ Not tested','not tested'],'NEEDS CLARIFICATION':['❓ Needs an answer','waiting for an answer'],'N/A':['➖ Does not apply','do not apply']};
const cell=text=>String(text??'').replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;').replace(/\s+/g,' ').replaceAll('|','\\|').trim();
/** The three answers a reader wants first. All come from the ledger, so they cannot disagree with the verdict. */
function answers(mode,{verdict,failures,gaps,regressions,unreproduced},cases,unverified,settled) {
  const reported=cases.filter(c=>c.reported===true);
  const passed=reported.every(c=>c.required===true&&c.result==='PASS'&&!unverified.has(c));
  const fixed=reported.some(c=>settled.get(c)==='failed')?'No':!passed?'Not shown yet':
    unreproduced.length?'It works now, but the bug was not reproduced without this change':'Yes';
  const broken=regressions.map(cell);
  const ran=cases.some(c=>c.result==='PASS'&&c.method!=='mock'&&!unverified.has(c));
  const go={PASS:'Yes',GO:'Yes',FAIL:'No','NO-GO':'No'}[verdict]||'Not yet';
  return [...(reported.length?['**Reported bug fixed:** '+fixed]:[]),
    '**New regression:** '+(broken.length?'Yes: '+broken.join(', '):failures.length||gaps.length||!ran||unverified.size?'Not known yet':'None found in the tests that ran'),
    `**Ready to ${{release:'release',pre:'send to code review'}[mode]||'merge'}:** ${go}`];
}
/** Plain words for one row: the note if written, else what was seen or why it was not. */
function happened(c) {
  if(c.note) return c.note;
  if(c.result==='PASS') return c.actual;
  if(c.result==='FAIL') return c.reason&&c.actual?`${c.reason} (seen: ${c.actual})`:c.reason||c.actual;
  return c.reason||c.actual;
}
/** Result, the three answers and counts, then the cases grouped by what the reader has to do with them. */
export function report(r,current,proof=()=>true) {
  const retired=new Set(), unverified=new Set(), settled=new Map();
  const result=gate(r,current,proof,retired,unverified,settled), {verdict}=result;
  const icon={PASS:'✅',GO:'✅',FAIL:'❌','NO-GO':'❌'}[verdict]||'⚠️';
  // A proven exclusion is bookkeeping: the reader has nothing to do with it.
  const cases=(r.cases||[]).filter(c=>!retired.has(c)&&settled.get(c)!=='skip'), many=new Set(cases.map(c=>c.product)).size>1;
  const group=c=>unverified.has(c)?'tests':['old','unproven'].includes(settled.get(c))?settled.get(c):c.result==='NEEDS CLARIFICATION'?'ask':'tests';
  const label=c=>unverified.has(c)?labels.UNVERIFIED:group(c)==='old'?labels.OLD:group(c)==='unproven'?labels.UNPROVEN:labels[c.result]||labels['NOT TESTED'];
  const short=text=>text.length>TITLE_CHARS?text.slice(0,TITLE_CHARS-1)+'…':text;
  const number=new Map(cases.map((c,i)=>[c.id,'#'+(i+1)+' '+short(cell(c.test||c.steps||c.id))]));
  const say={case:(id,test)=>number.get(id)||test||id,
    finding:key=>(key&&cases.flatMap(c=>c.finding===key?number.get(c.id):[]).join(', '))||key};
  const readable=gate(r,current,proof,new Set(),new Set(),new Map(),say);
  // A confirmed finding can fail a run whose tests all passed, so the reader has to see it.
  const unshown=new Map((r.findings||[]).filter(f=>result.failures.includes(f.key)&&f.build===current&&f.confirmed===true&&blockers.includes(f.type)
    &&!cases.some(c=>c.finding===f.key&&c.result==='FAIL'&&!unverified.has(c))).map(f=>[f.key,f]));
  const blocking=[...unshown.values()].map(f=>'- **'+blockerTitles[f.type]+':** '+(cell(f.note)||cell(f.key)+' (no explanation recorded)'));
  const counts=Object.values(labels).map(([,word])=>[cases.filter(c=>label(c)[1]===word).length,word]).filter(([n])=>n).map(([n,word])=>n+' '+word);
  const row=cells=>'| '+cells.join(' | ')+' |', head=['#','Test',...(many?['Edition']:[]),'Result','What happened'];
  // Never print local artifact paths or accept a public URL as proof of a test.
  const detail=text=>cell(text).replace(/([`*_[\]~])/g,'\\$1');
  const shareable=!privateRun(r);
  const evidence=c=>{
    if(unverified.has(c)) return 'Result unverified. See the outstanding checks above.';
    if(!['PASS','FAIL'].includes(c.result)) return 'No verified result.';
    const found=proof.found??proof;
    if(!filled(c.evidence)||!found(c.evidence)) return 'No supporting artifact verified.';
    const caption=detail(c.evidenceCaption);
    const attached=shareable&&typeof c.evidenceUrl==='string'&&
      /^https:\/\/github\.com\/user-attachments\/assets\/[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i.test(c.evidenceUrl);
    if(attached&&caption) return '['+caption+']('+c.evidenceUrl+')';
    return (caption?caption+' (local only)':'Saved locally. No attachment shared.');
  };
  const details=cases.flatMap((c,i)=>{
    const passed=c.result==='PASS'&&!unverified.has(c);
    const heading='#'+(i+1)+' '+detail(c.test||c.steps||'Test')+(many?' ('+detail(c.product)+')':'')+' · '+label(c)[0];
    return ['',...(passed?['<details>','<summary>'+heading+'</summary>']:['#### '+heading]),'',
      '- **Why:** '+(detail(c.purpose)||'Purpose not recorded.'),
      '- **Steps:** '+(detail(c.steps)||'Steps missing.'),
      '- **Expected:** '+(detail(c.expected)||'Expectation missing.'),
      '- **Observed:** '+(detail(c.actual)||'No observation recorded.'),
      ...(filled(c.reason)&&c.reason!==c.actual?['- **Reason:** '+detail(c.reason)]:[]),
      '- **Evidence:** '+evidence(c),...(passed?['','</details>']:[])];
  });
  const section=(name,title)=>{
    const rows=cases.flatMap((c,i)=>group(c)===name?[row([i+1,cell(c.test||c.steps),...(many?[cell(c.product)]:[]),label(c)[0],cell(happened(c))])]:[]);
    return rows.length?['','### '+title,'',row(head),row(head.map(()=>'---')),...rows]:[];
  };
  return [`**QA result: ${icon} ${verdict}**`,'',...answers(r.mode,{...result,regressions:result.regressions.map(say.finding)},cases,unverified,settled).flatMap(line=>[line,'']),`**${cases.length} test${cases.length===1?'':'s'}:** ${counts.join(', ')}`,
    ...(blocking.length?['','### Problems that block this change','',...blocking]:[]),
    ...(readable.gaps.length?['','### Still to check','',...readable.gaps.map(g=>'- '+cell(g))]:[]),
    ...(readable.nonBlocking.length?['','### Noted, does not block this change','',...readable.nonBlocking.map(g=>'- '+cell(g))]:[]),
    ...section('tests','Tests for this change'),...section('unproven','Failed, not yet shown to be old or new'),...section('old','Older bugs (they happen without this change too)'),
    ...section('ask','Open questions (not a pass or a fail)'),
    ...(details.length?['','### Test details and evidence',...details]:[])].join('\n');
}
/** Lists the GitHub writes a finished run still needs. */
export function actions(r,current,proof=()=>true,result=gate(r,current,proof)) {
  if(privateRun(r)||r.mode!=='formal'||r.codeReview!==true||!filled(current)||current!==r.before||current!==r.after) return [];
  const out=[], seen=new Set();
  for(const f of r.findings||[]) {
    if(!filled(f.key)||seen.has(f.key)||result.disputed.includes(f.key)||f.build!==current||f.confirmed!==true) continue;
    seen.add(f.key);
    if(result.regressions.includes(f.key)||result.newBlockers.includes(f.key)||result.unfixed.includes(f.key)) out.push({action:'child',key:f.key});
    if(!result.unfixed.includes(f.key)&&result.separate.includes(f.key)) out.push({action:'independent',key:f.key});
  }
  out.push({action:'parent-report',verdict:result.verdict});
  out.push({action:'project',status:({FAIL:'In progress',PASS:'Ready To Merge',INCOMPLETE:'QA review'})[result.verdict]});
  return out;
}
