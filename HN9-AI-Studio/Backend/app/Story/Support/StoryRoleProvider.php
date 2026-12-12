<?php

declare(strict_types=1);

namespace App\Story\Support;

use App\Support\WorkStepResolver;
use Throwable;

/**
 * Optional per-role provider.
 * Precedence: explicit request, then the work-step box, then the .env selector.
 * An empty result keeps the existing scored route.
 */
final class StoryRoleProvider
{
    public static function text(?string $requested): ?string
    {
        return self::chosen($requested, 'text', 'ai.story_text_provider');
    }

    public static function image(?string $requested, string $step = 'character_image'): ?string
    {
        return self::chosen($requested, $step, 'ai.story_image_provider');
    }

    private static function chosen(?string $requested, string $step, string $path): ?string
    {
        if (is_string($requested) && trim($requested) !== '') {
            return trim($requested);
        }
        $box = self::box($step);
        if ($box !== null) {
            return $box;
        }
        $configured = config($path);

        return is_string($configured) && trim($configured) !== '' ? trim($configured) : null;
    }

    private static function box(string $step): ?string
    {
        try {
            $provider = app(WorkStepResolver::class)->providerFor($step);
        } catch (Throwable) {
            return null;
        }

        return is_string($provider) && $provider !== '' ? $provider : null;
    }
}
