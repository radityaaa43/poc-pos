import assert from 'node:assert/strict';
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pickSpecs } from './draft-specs.mjs';

// A throwaway e2e dir: { folder: number of spec files }.
function sandbox(folders) {
    const dir = mkdtempSync(join(tmpdir(), 'e2e-draft-'));
    for (const [folder, count] of Object.entries(folders)) {
        mkdirSync(join(dir, 'features', folder), { recursive: true });
        for (let i = 1; i <= count; i++) {
            writeFileSync(join(dir, 'features', folder, `${String(i).padStart(2, '0')}-step.spec.js`), '');
        }
    }
    return dir;
}

function pick(folders, changed, map = {}) {
    const dir = sandbox(folders);
    try {
        return pickSpecs(dir, changed, map);
    } finally {
        rmSync(dir, { recursive: true });
    }
}

const POS = 'resources/js/Components/POS/';

test('@TC-6 lists a changed spec', () => {
    const { specs } = pick({ '21-x': 1, '100-y': 1 }, ['tests/e2e/features/21-x/01-y.spec.js', 'tests/e2e/features/100-y/02-z.spec.js', 'tests/e2e/features/21-x/helper.js', 'app/Models/Cart.php']);

    assert.deepEqual(specs, ['features/21-x/01-y.spec.js', 'features/100-y/02-z.spec.js']);
});

test('@TC-6 a changed page selects its mapped folders once', () => {
    const map = { [POS]: ['20-cart', '21-checkout'], 'resources/js/Pages/Dashboard/Transactions/': ['21-checkout'] };
    const changed = [`${POS}Foo.jsx`, `${POS}Bar.jsx`, 'resources/js/Pages/Dashboard/Transactions/Index.jsx'];

    assert.deepEqual(pick({ '20-cart': 1, '21-checkout': 1 }, changed, map).specs, ['features/20-cart/', 'features/21-checkout/']);
});

test('@TC-6 a selected folder swallows its own changed spec', () => {
    const changed = [`${POS}Foo.jsx`, 'tests/e2e/features/20-cart/01-step.spec.js'];

    assert.deepEqual(pick({ '20-cart': 1 }, changed, { [POS]: ['20-cart'] }).specs, ['features/20-cart/']);
});

test('@TC-6 mapped folders stop at 40 spec files, in map order', () => {
    const changed = [`${POS}Foo.jsx`, 'tests/e2e/features/22-big/01-step.spec.js'];
    const { specs, dropped } = pick({ '20-a': 30, '22-big': 11, '23-c': 10 }, changed, { [POS]: ['20-a', '22-big', '23-c'] });

    // The branch's own changed spec is never capped.
    assert.deepEqual(specs, ['features/20-a/', 'features/23-c/', 'features/22-big/01-step.spec.js']);
    assert.deepEqual(dropped, ['22-big']);
});

test('@TC-6 ignores a mapped folder that is not on disk', () => {
    const { specs, missing } = pick({ '20-a': 1 }, [`${POS}Foo.jsx`], { [POS]: ['99-gone', '20-a'] });

    assert.deepEqual(specs, ['features/20-a/']);
    assert.deepEqual(missing, ['99-gone']);
});

test('@TC-6 drops names that could reach the shell or leave features/', () => {
    const changed = [
        'tests/e2e/features/21-x/a b.spec.js',
        'tests/e2e/features/21-x/;x.spec.js',
        'tests/e2e/features/21-x/$(x).spec.js',
        'tests/e2e/features/../01-y.spec.js',
        'tests/e2e/features/21-x;ls/01-y.spec.js',
        `${POS}Foo.jsx`,
    ];

    assert.deepEqual(pick({ '21-x': 1 }, changed, { [POS]: ['..', '21-x/../..', '$(x)'] }).specs, []);
});

test('@TC-6 nothing mapped gives nothing', () => {
    assert.deepEqual(pick({ '20-a': 1 }, ['resources/js/Components/Dashboard/Table.jsx'], { [POS]: ['20-a'] }).specs, []);
    assert.deepEqual(pick({ '20-a': 1 }, [], {}).specs, []);
});
