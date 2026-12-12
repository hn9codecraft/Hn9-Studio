<?php

declare(strict_types=1);

namespace App\Story\Support;

use App\Story\Models\StoryCharacter;
use App\Story\Models\StoryStyleBible;
use Throwable;

/**
 * Image prompt for one character. The project visual style and Look & Feel
 * come first, so a cartoon project is not drawn as a studio photograph.
 */
final class CharacterReferencePromptBuilder
{
    public function build(StoryCharacter $character): string
    {
        $look = $this->look($character);
        $lines = [];
        if ($look['visual'] !== '') {
            $lines[] = 'Draw this character in the project visual style. Follow that style exactly. Do not make a realistic photograph unless the style says photographic.';
            $lines[] = 'Visual style: '.$look['visual'];
        } else {
            $lines[] = 'Draw a clear character reference. No project visual style is set, so do not assume a photograph.';
        }
        if ($look['feel'] !== []) {
            $lines[] = 'Look & feel';
            foreach ($look['feel'] as $label => $text) {
                $lines[] = $label.': '.$text;
            }
        }
        $lines[] = 'Create a full character reference in that style, with a clear face, for later scenes.';
        $lines[] = 'Do not invent unrelated details. Keep only the attributes below.';
        $lines[] = 'Character name: '.$character->name;

        $fields = [
            'Who they are' => $character->short_description,
            'What they look like' => $character->appearance,
            'Clothing' => $character->clothing,
            'Personality' => $character->personality,
            'Age' => $character->age,
            'Gender' => $character->gender_presentation,
            'Face' => $character->face_description,
            'Hair' => $character->hair,
            'Voice' => $character->voice_description,
            'Anything that must always appear' => $character->special_details,
        ];
        foreach ($fields as $label => $value) {
            $text = $this->text($value);
            if ($text !== '') {
                $lines[] = $label.': '.$text;
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @return array{visual: string, feel: array<string, string>}
     */
    private function look(StoryCharacter $character): array
    {
        $empty = ['visual' => '', 'feel' => []];
        if (! $character->exists) {
            return $empty;
        }
        try {
            $character->loadMissing('workspace.bible', 'workspace.styleBible');
        } catch (Throwable) {
            return $empty;
        }
        $style = $character->workspace?->styleBible;
        $visual = $this->text($style?->visual_style) ?: $this->text($character->workspace?->bible?->video_style);
        $feel = [];
        if ($style instanceof StoryStyleBible) {
            foreach ([
                'Mood' => $style->mood,
                'Lighting' => $style->lighting,
                'Colours' => $style->color_direction,
                'Camera' => $style->camera_style,
                'Movement' => $style->animation_style,
                'Backgrounds' => $style->environment_style,
                'Rendering' => $style->rendering_style,
                'Detail level' => $style->visual_quality,
                'Other notes' => $style->art_direction_notes,
            ] as $label => $value) {
                $text = $this->text($value);
                if ($text !== '') {
                    $feel[$label] = $text;
                }
            }
        }

        return ['visual' => $visual, 'feel' => $feel];
    }

    private function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}
