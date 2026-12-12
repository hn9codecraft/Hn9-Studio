import assert from 'node:assert/strict';
import test from 'node:test';
import { formatInr, formatUsd, istDayLabel, notPriced, sourceLabel } from './usageFormat.js';

test('formats rupees and dollars and leaves missing prices blank', () => {
  assert.match(formatInr(112.8), /112\.80/);
  assert.match(formatInr(112.8), /₹|INR/);
  assert.match(formatUsd(1.2), /\$1\.20/);
  assert.equal(formatInr(null), '—');
  assert.equal(formatUsd(undefined), '—');
  assert.equal(notPriced(null), '—');
  assert.equal(notPriced(''), '—');
});

test('IST day labels use the calendar date', () => {
  assert.equal(istDayLabel('2026-12-12'), '12 Dec 2026');
  assert.equal(istDayLabel(''), '—');
});

test('price source labels', () => {
  assert.equal(sourceLabel('default'), 'Default');
  assert.equal(sourceLabel('edited'), 'Edited');
  assert.equal(sourceLabel('env'), 'Set in .env');
});
