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
}
