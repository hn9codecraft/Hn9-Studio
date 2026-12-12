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

/** A mismatched key replaces the generic "Could not reach" label. A rejected key stays "Key rejected". */
export function boxStatusLabel(box) {
  const format = box && typeof box.format_message === 'string' ? box.format_message.trim() : '';
  if (format !== '' && box.status === 'unreachable') {
    return format;
  }

  return statusLabel(box?.status);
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

/** A field the user has not typed in never shows an error, even if the browser filled it. */
export function fieldKeyError(value, { touched = false } = {}) {
  if (!touched) {
    return '';
  }

  return keyProblem(value);
}

/** Only a value the user typed is sent. An autofilled password stays empty. */
export function keyToSend(value, touched) {
  if (!touched) {
    return '';
  }

  return String(value ?? '').trim();
}

export function allowedFor(step, providers) {
  return (providers || []).filter((item) => item && item.slug);
}
