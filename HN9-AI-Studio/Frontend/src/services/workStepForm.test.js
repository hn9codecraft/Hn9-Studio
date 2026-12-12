import assert from 'node:assert/strict';
import test from 'node:test';
import { allowedFor, boxStatusLabel, gujaratiWarning, keyProblem, platformLabel, statusLabel } from './workStepForm.js';

test('status labels use plain English', () => {
  assert.equal(statusLabel('none'), 'No key');
  assert.equal(statusLabel('connected'), 'Connected');
  assert.equal(statusLabel('invalid_key'), 'Key rejected');
  assert.equal(statusLabel('unreachable'), 'Could not reach');
  assert.equal(statusLabel('rate_limited'), 'Could not reach');
  assert.equal(statusLabel('not_tested'), 'Not tested');
  assert.equal(statusLabel('not_verifiable'), 'Saved; checked on first generation');
});

test('a mismatched xAI key is not described as could not reach', () => {
  assert.equal(
    boxStatusLabel({ status: 'unreachable', format_message: 'This does not look like an xAI key.' }),
    'This does not look like an xAI key.',
  );
  assert.equal(boxStatusLabel({ status: 'invalid_key', format_message: 'This does not look like an xAI key.' }), 'Key rejected');
  assert.equal(boxStatusLabel({ status: 'unreachable' }), 'Could not reach');
});

test('Gujarati xAI is labelled experimental', () => {
  assert.equal(platformLabel('voice_gu', 'xai', 'xAI'), 'xAI (Experimental)');
  assert.equal(platformLabel('voice_en', 'xai', 'xAI'), 'xAI');
  assert.match(gujaratiWarning('voice_gu', 'xai'), /experimental/i);
  assert.equal(gujaratiWarning('voice_en', 'xai'), '');
});

test('allowed platforms come from the box', () => {
  const allowed = allowedFor('character_image', [
    { slug: 'openai', label: 'OpenAI' },
    { slug: 'gemini', label: 'Gemini' },
    { slug: 'xai', label: 'xAI' },
  ]);
  assert.deepEqual(allowed.map((item) => item.slug), ['openai', 'gemini', 'xai']);
  assert.equal(allowed.some((item) => item.slug === 'claude'), false);
});

test('client key checks reject empty-looking mistakes but allow a blank reuse', () => {
  assert.equal(keyProblem(''), '');
  assert.equal(keyProblem('   '), '');
  assert.match(keyProblem('abc def'), /spaces/);
  assert.match(keyProblem('••••1234'), /hidden/);
  assert.equal(keyProblem('xai-test-key-1234'), '');
});

test('a pristine key field shows no error and is not sent', async () => {
  const { fieldKeyError, keyToSend } = await import('./workStepForm.js');
  assert.equal(fieldKeyError('login-password', { touched: false }), '');
  assert.equal(fieldKeyError('has spaces', { touched: false }), '');
  assert.equal(keyToSend('login-password', false), '');
  assert.match(fieldKeyError('has spaces', { touched: true }), /spaces/);
  assert.equal(keyToSend('  xai-test-key-1234  ', true), 'xai-test-key-1234');
});
