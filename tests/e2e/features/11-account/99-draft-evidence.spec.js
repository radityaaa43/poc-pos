import { test, expect } from '../../support/fixtures.js';

// Evidence for #681 [TC-3]: fails on purpose on a draft pull request. Never merged.
test('draft evidence: this assertion is false on purpose', () => {
    expect(1).toBe(2);
});

// Second push: the run for the first one is cancelled [TC-5].
