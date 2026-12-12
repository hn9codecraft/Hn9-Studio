export const STATUS_LABELS = {
  none: 'No key',
  connected: 'Connected',
  invalid_key: 'Key rejected',
  unreachable: 'Could not reach',
  rate_limited: 'Could not reach',
  not_tested: 'Not tested',
  not_verifiable: 'Saved; checked on first generation',
};

export function statusLabel(status) {
  return STATUS_LABELS[status] || 'Not tested';
}

export function platformLabel(step, provider, fallback = '') {
  if (step === 'voice_gu' && provider === 'xai') {
    return 'xAI (Experimental)';
  }

  return fallback || provider || '';
}

export function gujaratiWarning(step, provider) {
  return step === 'voice_gu' && provider === 'xai'
    ? 'xAI Gujarati is experimental. Leave this box on ElevenLabs unless you mean to try it.'
    : '';
}

export function keyProblem(value) {
  if (value == null || String(value).trim() === '') {
    return '';
  }
  const text = String(value);
  if (/\s/.test(text)) {
    return 'An API key cannot contain spaces.';
  }
  if (/^[•*]{4,}/u.test(text.trim())) {
    return 'Paste the key from the provider, not the hidden version.';
  }

  return '';
}

export function allowedFor(step, providers) {
  return (providers || []).filter((item) => item && item.slug);
}
