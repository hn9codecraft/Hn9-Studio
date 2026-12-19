export function voiceModelLine(item) {
  if (!item?.model) {
    return '';
  }
  const provider = item.provider === 'xai' ? 'xAI' : 'ElevenLabs';

  return `Voice model: ${item.model} (${provider})`;
}

/** The ElevenLabs env hint is only for a language that is actually spoken by ElevenLabs. */
export function showElevenLabsVoiceWarning(item) {
  return Boolean(item) && item.provider !== 'xai' && item.voice_configured === false;
}
