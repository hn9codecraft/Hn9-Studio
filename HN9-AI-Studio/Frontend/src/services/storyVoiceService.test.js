import assert from 'node:assert/strict';
import test from 'node:test';
import { showElevenLabsVoiceWarning, voiceModelLine } from './storyVoiceForm.js';

test('xAI Hindi shows grok-tts and hides the ElevenLabs voice warning', () => {
  const hindi = { code: 'hi', label: 'Hindi', provider: 'xai', model: 'grok-tts', voice_configured: true };
  assert.equal(voiceModelLine(hindi), 'Voice model: grok-tts (xAI)');
  assert.equal(showElevenLabsVoiceWarning(hindi), false);
});

test('ElevenLabs still warns when that language has no voice', () => {
  const hindi = { code: 'hi', label: 'Hindi', provider: 'elevenlabs', model: 'eleven_multilingual_v2', voice_configured: false };
  assert.equal(voiceModelLine(hindi), 'Voice model: eleven_multilingual_v2 (ElevenLabs)');
  assert.equal(showElevenLabsVoiceWarning(hindi), true);
});
