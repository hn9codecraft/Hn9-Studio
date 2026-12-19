<?php

declare(strict_types=1);

namespace App\Services;

use App\AI\Support\ProviderErrorSanitizer;
use App\Models\AiProvider;
use App\Models\User;
use App\Support\ProviderKeyDetector;
use App\Support\RuntimeProviderCredentials;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

final class ProviderConnectionTester
{
    public function __construct(
        private ProviderCredentialService $credentials,
        private ProviderRegistryService $registry,
        private ProviderKeyDetector $detector,
    ) {}

    /**
     * @return array{slug: string, result: string, message: string, supported: bool, hint: string|null}
     */
    public function test(string $slug, ?User $user = null): array
    {
        if (! isset(RuntimeProviderCredentials::MAP[$slug])) {
            return [
                'slug' => $slug,
                'result' => 'unsupported',
                'message' => 'This provider cannot be tested here.',
                'supported' => false,
                'hint' => null,
            ];
        }

        $spec = $this->requestSpec($slug);
        if ($spec === null) {
            $stored = $this->store($slug, 'not_verifiable', $user);

            return [
                'slug' => $slug,
                'result' => 'not_verifiable',
                'message' => $stored['message'],
                'supported' => true,
                'hint' => null,
            ];
        }

        $key = $this->effectiveKey($slug);
        if ($key === null) {
            $stored = $this->store($slug, 'invalid_key', $user);

            return [
                'slug' => $slug,
                'result' => 'invalid_key',
                'message' => ProviderErrorSanitizer::message('No key is saved for this provider.', 'No key is saved for this provider.'),
                'supported' => true,
                'hint' => null,
            ];
        }

        $format = $this->detector->formatMessage($slug, $key);
        $hint = $this->detector->keyHint($slug, $key);

        try {
            $headers = [];
            foreach ($spec['headers'] as $name => $value) {
                $headers[$name] = str_replace('{key}', $key, $value);
            }
            $response = Http::connectTimeout(5)->timeout(10)->acceptJson()->withHeaders($headers)->get($spec['url']);
        } catch (ConnectionException) {
            $stored = $this->store($slug, 'unreachable', $user);

            return [
                'slug' => $slug,
                'result' => 'unreachable',
                'message' => $format ?? $stored['message'],
                'supported' => true,
                'hint' => $hint,
            ];
        }

        $status = $response->status();
        $result = match (true) {
            $status >= 200 && $status < 300 => 'connected',
            $status === 400 || $status === 401 || $status === 403 || $status === 422 => 'invalid_key',
            $status === 429 => 'rate_limited',
            default => 'unreachable',
        };
        $stored = $this->store($slug, $result, $user);
        $message = $format !== null && $result === 'unreachable' ? $format : $stored['message'];

        return [
            'slug' => $slug,
            'result' => $result,
            'message' => $message,
            'supported' => true,
            'hint' => $hint,
        ];
    }

    /**
     * @return array{url: string, headers: array<string, string>}|null
     */
    public function requestSpec(string $slug): ?array
    {
        return match ($slug) {
            'openai' => [
                'url' => rtrim((string) config('ai.providers.openai.base_url'), '/').'/models',
                'headers' => ['Authorization' => 'Bearer {key}'],
            ],
            'gemini' => [
                'url' => rtrim((string) config('ai.providers.gemini.base_url'), '/').'/'.trim((string) config('ai.providers.gemini.version', 'v1beta'), '/').'/models',
                'headers' => ['x-goog-api-key' => '{key}'],
            ],
            'elevenlabs' => [
                'url' => rtrim((string) config('ai.providers.elevenlabs.base_url'), '/').'/user',
                'headers' => ['xi-api-key' => '{key}'],
            ],
            'runway' => [
                'url' => rtrim((string) config('story_video.live_providers.runway.base_url'), '/').'/v1/organization',
                'headers' => [
                    'Authorization' => 'Bearer {key}',
                    'X-Runway-Version' => (string) config('story_video.live_providers.runway.api_version', '2024-11-06'),
                ],
            ],
            'xai' => [
                'url' => rtrim((string) config('ai.providers.xai.base_url', 'https://api.x.ai/v1'), '/').'/models',
                'headers' => ['Authorization' => 'Bearer {key}'],
            ],
            'claude' => [
                'url' => rtrim((string) config('ai.providers.claude.base_url', 'https://api.anthropic.com'), '/').'/v1/models',
                'headers' => [
                    'x-api-key' => '{key}',
                    'anthropic-version' => $this->claudeVersion(),
                ],
            ],
            'openrouter' => [
                'url' => rtrim((string) config('ai.providers.openrouter.base_url', 'https://openrouter.ai/api/v1'), '/').'/key',
                'headers' => ['Authorization' => 'Bearer {key}'],
            ],
            default => null,
        };
    }

    private function claudeVersion(): string
    {
        $version = config('ai.providers.claude.version');

        return is_string($version) && trim($version) !== '' ? $version : '2026-10-21';
    }

    private function effectiveKey(string $slug): ?string
    {
        $path = RuntimeProviderCredentials::MAP[$slug]['paths'][0];
        $value = config($path);

        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /**
     * @return array{message: string}
     */
    private function store(string $slug, string $result, ?User $user): array
    {
        $message = match ($result) {
            'connected' => 'Connected.',
            'invalid_key' => 'The key was rejected.',
            'rate_limited' => 'The provider asked us to wait.',
            'not_verifiable' => 'Key saved; it will be checked on the first generation.',
            default => 'The provider could not be reached.',
        };
        $message = ProviderErrorSanitizer::message($message, $message);
        $provider = AiProvider::query()->where('slug', $slug)->first();
        if ($provider instanceof AiProvider) {
            $this->registry->markTested($provider, $user, $result);
        }

        return ['message' => $message];
    }
}
