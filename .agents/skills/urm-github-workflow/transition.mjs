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
  if (input.event !== 'developer:start' && input.evidenceComplete !== true) return null;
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
