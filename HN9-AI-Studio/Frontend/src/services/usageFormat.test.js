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

test('token chips and durations match the usage table', async () => {
  const { chipText, formatCompact, formatDuration, formatTokens, defaultRange } = await import('./usageFormat.js');
  assert.equal(formatTokens(null), 'n/a');
  assert.equal(formatCompact(18200), '18.2k');
  assert.equal(chipText('xAI', 18200), 'xAI 18.2k');
  assert.match(chipText('xAI', null, 12.5), /xAI/);
  assert.equal(formatDuration(850), '850 ms');
  assert.equal(formatDuration(1500), '1.5 s');
  assert.equal(formatDuration(null), 'n/a');
  const range = defaultRange(new Date('2026-12-12T12:00:00Z'));
  assert.equal(range.to, '2026-12-12');
  assert.equal(range.from, '2026-11-13');
});
