// Offline preflight only. The caller verifies evidence and resolves live IDs.
import {readFileSync} from 'node:fs';
import {fileURLToPath} from 'node:url';
import {resolve} from 'node:path';

const routes = new Map([
  ['developer:start', ['intake', 'In progress']],
  ['developer:verified', ['In progress', 'Code Review']],
  ['review:CHANGES REQUESTED', ['Code Review', 'In progress']],
  ['review:APPROVE FOR QA', ['Code Review', 'QA review']],
  ['qa:FAIL', ['QA review', 'In progress']],
  ['qa:PASS', ['QA review', 'Ready To Merge']],
]);

const normalize = value => typeof value==='string' ? value.trim().replace(/\s+/g,' ').toLowerCase() : '';
const heldLabel = /(?:^|[^a-z])(?:on[ -]?)?hold\b|\b(?:do not merge|don't merge|dnm|wip)\b/i;
// "Hold expiry" and WooCommerce "on-hold" are normal product language.
const heldTitle = /^(?:on[ -]?)?hold(?:\s*[:\-]|\s*$)|[\[(]\s*(?:on[ -]?)?hold\s*[\])]|(?:\s[-\u2013\u2014:|]|:)\s*(?:on[ -]?)?hold$|\b(?:do not merge|don['\u2019]t merge|dnm|wip)\b/i;
function matches(checked, live, forward) {
  if (!live || !Array.isArray(live.labels) || !normalize(live.title) || heldTitle.test(normalize(live.title)) ||
      live.labels.some(label=>!normalize(label?.name) || heldLabel.test(normalize(label.name)))) return false;
  if (forward && live.isDraft!==false) return false;
  const valid = sha => typeof sha==='string' && /^[0-9a-f]{40}$/.test(sha);
  return valid(checked?.base) && valid(checked?.head) && checked.base!==checked.head &&
    checked.base===live.baseRefOid && checked.head===live.headRefOid &&
    typeof checked.url==='string' && /^https:\/\/github\.com\/[^/]+\/[^/]+\/pull\/\d+$/.test(checked.url) &&
    checked.url===live.url;
}

export function transition(input) {
  if (!input || input.authorized !== true || input.hold !== false ||
      input.targetVerified !== true || input.currentRevision !== true) return null;
  const route = routes.get(input.event);
  if (!route || normalize(input.status)!==normalize(route[0])) return null;
  if (input.event === 'developer:start') return route[1];
  if (input.evidenceComplete!==true || !Array.isArray(input.companions)) return null;
  const forward = ['developer:verified', 'review:APPROVE FOR QA', 'qa:PASS'].includes(input.event);
  const seen = new Set();
  for (const item of [input,...input.companions]) {
    if (!matches(item?.checked,item?.live,forward) || seen.has(item.live.url)) return null;
    if (forward && !['passed','not-required'].includes(item.ci)) return null;
    seen.add(item.live.url);
  }
  if (input.event.startsWith('qa:') && input.doNotPublish!==false) return null;
  if (input.event !== 'developer:verified' && input.published !== true) return null;
  // A passed card waits in QA review until the user says yes in chat, after seeing the result.
  if (input.event === 'qa:PASS' && input.approvedInChat !== true) return null;
  return route[1];
}

const pathKey = path => process.platform==='win32' ? resolve(path).toLowerCase() : resolve(path);
if (process.argv[1] && pathKey(fileURLToPath(import.meta.url))===pathKey(process.argv[1])) {
  try {
    const next = transition(JSON.parse(readFileSync(0, 'utf8')));
    console.log(next ?? 'NO CHANGE');
    if (!next) process.exitCode = 1;
  } catch {
    console.error('Expected one JSON object on stdin');
    process.exitCode = 2;
  }
}
