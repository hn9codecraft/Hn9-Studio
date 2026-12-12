<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Guesses a platform from a key prefix. Longest prefix wins.
 * A null result means the owner must pick the platform.
 *
 * Confirmed prefixes (2026-12-12):
 * - sk-ant- Claude: https://platform.claude.com/docs/en/get-api-key
 * - sk-or- OpenRouter (keys look like sk-or-v1-…): https://openrouter.ai/docs/api-reference/authentication
 * - sk-proj- OpenAI project keys: https://developers.openai.com/api/docs/guides/api-keys
 * - sk- OpenAI, ambiguous with other sk- vendors: https://developers.openai.com/api/reference/overview
 * - xai- xAI: https://docs.x.ai/docs/rest-api-reference/management/auth (example apiKey "xai-…")
 * - AIza Google / Gemini: https://docs.cloud.google.com/docs/authentication/api-keys
 *
 * ElevenLabs, Runway, Luma, and Seedance prefixes are not stated on those vendors'
 * official key pages, so they are not detected.
 */
final class ProviderKeyDetector
{
    /**
     * @return array{provider: string, ambiguous: bool}|null
     */
    public function detect(string $key): ?array
    {
        $key = trim($key);
        if ($key === '') {
            return null;
        }

        $rules = [
            ['sk-ant-', 'claude', false],
            ['sk-or-', 'openrouter', false],
            ['sk-proj-', 'openai', false],
            ['xai-', 'xai', false],
            ['AIza', 'gemini', false],
            ['sk-', 'openai', true],
        ];

        foreach ($rules as [$prefix, $provider, $ambiguous]) {
            if (str_starts_with($key, $prefix)) {
                return [
                    'provider' => $provider,
                    'ambiguous' => $ambiguous,
                ];
            }
        }

        return null;
    }

    /**
     * Null when this platform has no confirmed prefix, or the key matches.
     * A sentence when the owner picked a platform whose prefix we know and the key does not match.
     */
    public function formatMessage(string $provider, string $key): ?string
    {
        $key = trim($key);
        if ($key === '' || ! $this->hasKnownFormat($provider) || $this->matches($provider, $key)) {
            return null;
        }
        if ($provider === 'xai') {
            return 'This does not look like an xAI key.';
        }
        $label = match ($provider) {
            'openai' => 'OpenAI',
            'claude' => 'Claude',
            'gemini' => 'Gemini',
            'openrouter' => 'OpenRouter',
            default => $provider,
        };
        $article = preg_match('/^[aeiou]/i', $label) === 1 ? 'an' : 'a';

        return 'This does not look like '.$article.' '.$label.' key.';
    }

    /**
     * Extra sentence for a saved key that does not match a known prefix.
     * Only xAI has a confirmed hint. Other platforms stay on the format sentence.
     */
    public function keyHint(string $provider, string $key): ?string
    {
        if ($provider !== 'xai' || $this->formatMessage($provider, $key) === null) {
            return null;
        }

        return 'xAI API keys start with xai-';
    }

    private function hasKnownFormat(string $provider): bool
    {
        return in_array($provider, ['xai', 'claude', 'openrouter', 'gemini', 'openai'], true);
    }

    private function matches(string $provider, string $key): bool
    {
        return match ($provider) {
            'xai' => str_starts_with($key, 'xai-'),
            'claude' => str_starts_with($key, 'sk-ant-'),
            'openrouter' => str_starts_with($key, 'sk-or-'),
            'gemini' => str_starts_with($key, 'AIza'),
            'openai' => str_starts_with($key, 'sk-proj-')
                || (str_starts_with($key, 'sk-') && ! str_starts_with($key, 'sk-ant-') && ! str_starts_with($key, 'sk-or-')),
            default => true,
        };
    }
}
