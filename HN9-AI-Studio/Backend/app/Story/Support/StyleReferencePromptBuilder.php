<?php

declare(strict_types=1);

namespace App\Story\Support;

use App\Story\Models\StoryStyleBible;
use Throwable;

/**
 * Image prompt for the project look. Visual style is first, then Look & Feel.
 */
final class StyleReferencePromptBuilder
{
    public function build(StoryStyleBible $style): string
    {
        $visual = $this->text($style->visual_style) ?: $this->bibleStyle($style);
        $lines = [];
        if ($visual !== '') {
            $lines[] = 'Draw in this visual style. This is the look of the whole video. Do not switch to a realistic photograph unless the style says photographic.';
            $lines[] = 'Visual style: '.$visual;
        } else {
            $lines[] = 'Draw a style reference. No project visual style is set, so do not assume a photograph.';
        }
        $lines[] = 'Look & feel';

        $fields = [
            'Mood' => $style->mood,
            'Lighting' => $style->lighting,
            'Colours' => $style->color_direction,
            'Camera' => $style->camera_style,
            'Movement' => $style->animation_style,
            'Backgrounds' => $style->environment_style,
            'Rendering' => $style->rendering_style,
            'Detail level' => $style->visual_quality,
            'Other notes' => $style->art_direction_notes,
            'Aspect ratio' => $style->aspect_ratio,
        ];
        $wroteFeel = false;
        foreach ($fields as $label => $value) {
            $text = $this->text($value);
            if ($text === '') {
                continue;
            }
            $lines[] = $label.': '.$text;
            $wroteFeel = true;
        }
        if (! $wroteFeel) {
            array_pop($lines);
        }
        $lines[] = 'Create a still that shows this direction for later scenes. Do not invent a different style.';

        return implode("\n", $lines);
    }

    private function bibleStyle(StoryStyleBible $style): string
    {
        if (! $style->exists) {
            return '';
        }
        try {
            $style->loadMissing('workspace.bible');
        } catch (Throwable) {
            return '';
        }

        return $this->text($style->workspace?->bible?->video_style);
    }

    private function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}
