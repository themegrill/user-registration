// Offline preflight only. The caller verifies evidence and resolves live IDs.
import {readFileSync} from 'node:fs';
import {pathToFileURL} from 'node:url';

const routes = new Map([
  ['developer:start', ['intake', 'In progress']],
  ['developer:verified', ['In progress', 'Code Review']],
  ['review:CHANGES REQUESTED', ['Code Review', 'In progress']],
  ['review:APPROVE FOR QA', ['Code Review', 'QA review']],
  ['qa:FAIL', ['QA review', 'In progress']],
  ['qa:PASS', ['QA review', 'Ready To Merge']],
]);

export function transition(input) {
  if (!input || input.authorized !== true || input.hold !== false ||
      input.targetVerified !== true || input.currentRevision !== true) return null;
  const route = routes.get(input.event);
  if (!route || input.status !== route[0]) return null;
  if (input.event === 'developer:start') return route[1];
  if (input.evidenceComplete !== true) return null;
  // Compare the evidence with a separate live read, including the target branch.
  for (const field of ['base', 'head']) {
    const sha = input.checked?.[field];
    if (typeof sha !== 'string' || !/^[0-9a-f]{40}$/.test(sha) ||
        sha !== input.live?.[field]) return null;
  }
  const forward = ['developer:verified', 'review:APPROVE FOR QA', 'qa:PASS'].includes(input.event);
  if (forward && (input.draft !== false || !['passed', 'not-required'].includes(input.ci))) return null;
  if (input.event !== 'developer:verified' && input.published !== true) return null;
  return route[1];
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  try {
    const next = transition(JSON.parse(readFileSync(0, 'utf8')));
    console.log(next ?? 'NO CHANGE');
    if (!next) process.exitCode = 1;
  } catch {
    console.error('Expected one JSON object on stdin');
    process.exitCode = 2;
  }
}
