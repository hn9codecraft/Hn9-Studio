<?php

declare(strict_types=1);

namespace App\Story\Support;

use App\Support\WorkStepResolver;
use Throwable;

/**
 * Picks the voice vendor for one language.
 * A saved box wins over the .env selector. Gujarati stays on ElevenLabs unless
 * the voice_gu box is xAI with Experimental, or XAI_TTS_GUJARATI_EXPERIMENTAL is on.
 */
final class StoryVoiceProviderSelector
{
    public function providerFor(?string $language): string
    {
        $code = $this->language($language);
        $box = $this->box('voice_'.$code);
        $configured = $box ?? strtolower(trim((string) config('story_voice.providers.'.$code, 'elevenlabs')));
        if ($configured === '' || $configured === 'default') {
            $configured = 'elevenlabs';
        }
        if (! in_array($configured, ['elevenlabs', 'xai'], true)) {
            $configured = 'elevenlabs';
        }
        if ($configured === 'xai' && $code === 'gu' && ! $this->xaiAllowedForGujarati()) {
            return 'elevenlabs';
        }

        return $configured;
    }

    public function adapterKey(?string $language): string
    {
        return 'audio.'.$this->providerFor($language);
    }

    public function gujaratiExperimental(): bool
    {
        return filter_var(config('story_voice.xai_gujarati_experimental', false), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * True when Gujarati may be spoken by xAI: the env flag, or an explicit
     * Experimental pick on the Voice Gujarati box.
     */
    public function xaiAllowedForGujarati(): bool
    {
        if ($this->gujaratiExperimental()) {
            return true;
        }
        try {
            $resolver = app(WorkStepResolver::class);

            return $resolver->providerFor('voice_gu') === 'xai' && $resolver->experimental('voice_gu');
        } catch (Throwable) {
            return false;
        }
    }

    private function box(string $step): ?string
    {
        try {
            $provider = app(WorkStepResolver::class)->providerFor($step);
        } catch (Throwable) {
            return null;
        }

        return is_string($provider) && $provider !== '' ? $provider : null;
    }

    private function language(?string $language): string
    {
        $value = strtolower(trim((string) $language));
        if (in_array($value, StoryVoiceProfileResolver::CODES, true)) {
            return $value;
        }
        $fallback = strtolower(trim((string) config('story_voice.default_language', 'en')));

        return in_array($fallback, StoryVoiceProfileResolver::CODES, true) ? $fallback : 'en';
    }
}
