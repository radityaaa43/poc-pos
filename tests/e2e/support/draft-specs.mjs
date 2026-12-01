// Picks the e2e specs a draft PR runs: the specs the branch adds or changes, plus the
// feature folders that draft-map.json lists for the paths it changes. The full suite
// still runs when the PR is ready, so anything not picked here is only found later.
// CI: node tests/e2e/support/draft-specs.mjs >> "$GITHUB_OUTPUT" (checkout of the merge commit).
import { execFileSync } from 'node:child_process';
import { appendFileSync, existsSync, readdirSync, readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

export const MAX_MAPPED_SPECS = 40;

// Allow-lists: the picked paths are expanded unquoted in the workflow's shell.
const FOLDER = /^\d{2,3}-[a-z0-9-]+$/;
const SPEC = /^tests\/e2e\/features\/([^/]+)\/([0-9A-Za-z._-]+\.spec\.js)$/;

export function pickSpecs(e2eDir, changed, map) {
    const onDisk = (folder) => FOLDER.test(folder) && existsSync(join(e2eDir, 'features', folder));
    const folders = [];
    const dropped = [];
    const missing = [];
    let count = 0;

    for (const [prefix, mapped] of Object.entries(map)) {
        if (!changed.some((path) => path.startsWith(prefix))) {
            continue;
        }
        for (const folder of mapped) {
            if (folders.includes(folder) || dropped.includes(folder) || missing.includes(folder)) {
                continue;
            }
            if (!onDisk(folder)) {
                missing.push(folder);
                continue;
            }
            const size = readdirSync(join(e2eDir, 'features', folder)).filter((file) => file.endsWith('.spec.js')).length;
            if (count + size > MAX_MAPPED_SPECS) {
                dropped.push(folder);
                continue;
            }
            count += size;
            folders.push(folder);
        }
    }

    const files = changed
        .map((path) => SPEC.exec(path))
        .filter((match) => match && onDisk(match[1]) && !folders.includes(match[1]))
        .map(([, folder, file]) => `features/${folder}/${file}`);

    // The trailing slash keeps one folder's filter from matching a longer folder name.
    return { specs: [...folders.map((folder) => `features/${folder}/`), ...files], dropped, missing };
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
    const e2eDir = join(dirname(fileURLToPath(import.meta.url)), '..');
    // HEAD^1 of a pull_request merge commit is the base tip.
    const diff = execFileSync('git', ['diff', '--name-only', '-z', '--diff-filter=AMR', 'HEAD^1', 'HEAD'], { cwd: join(e2eDir, '..', '..'), encoding: 'utf8' });
    const map = JSON.parse(readFileSync(join(e2eDir, 'draft-map.json'), 'utf8'));
    const { specs, dropped, missing } = pickSpecs(e2eDir, diff.split('\0').filter(Boolean), map);

    const summary = [
        `Draft e2e picked: ${specs.join(' ') || 'nothing'}`,
        `Left to the full run (cap of ${MAX_MAPPED_SPECS} mapped spec files): ${dropped.join(' ') || 'nothing'}`,
        ...(missing.length ? [`draft-map.json names folders that do not exist: ${missing.join(' ')}`] : []),
    ].join('\n');
    console.error(summary);
    if (process.env.GITHUB_STEP_SUMMARY) {
        appendFileSync(process.env.GITHUB_STEP_SUMMARY, `${summary.replaceAll('\n', '\n\n')}\n`);
    }
    console.log(`specs=${specs.join(' ')}`);
}
