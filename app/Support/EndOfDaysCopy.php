<?php

namespace App\Support;

use App\Models\SiteOption;

final class EndOfDaysCopy
{
    public const OPTION = 'app.end-of-days-copy';

    /** @return array<string, array<string, array{label: string, default: string, max: int, type: string, required?: bool}>> */
    public static function groups(): array
    {
        return [
            'Farewell homepage' => [
                'farewell' => ['label' => 'Farewell message', 'default' => "Over the past few years, I’ve had a lot of fun making things and running STEM workshops with kids and communities across Queensland. Thanks to everyone who took part or helped make those sessions happen.\n\nI’m winding down the regular workshops and closing the online store. As for me, it’s on to new adventures.", 'max' => 2400, 'type' => 'textarea'],
                'future_projects' => ['label' => 'Future projects (optional)', 'default' => 'I may still take on the odd project. If you have something in mind, drop me a note. I might not get back to everyone, but I’d still love to hear from you.', 'max' => 1200, 'type' => 'textarea'],
                'signoff' => ['label' => 'Sign-off (optional)', 'default' => "Thanks for stopping by,\n- James", 'max' => 220, 'type' => 'textarea'],
                'contact_email' => ['label' => 'Contact email (optional)', 'default' => 'james@stemmechanics.com.au', 'max' => 254, 'type' => 'email'],
            ],
            'Minecraft archive' => [
                'archive_title' => ['label' => 'Page title', 'default' => 'Minecraft World Archive', 'max' => 100, 'type' => 'text', 'required' => true],
                'archive_intro' => ['label' => 'Archive introduction', 'default' => 'From Cairns Minecraft to STEMCraft, these were worlds we built together. Revisit old builds, explore what others made, or keep building in your own copy.', 'max' => 1200, 'type' => 'textarea'],
                'stemcraft_heading' => ['label' => 'STEMCraft section heading', 'default' => 'STEMCraft', 'max' => 100, 'type' => 'text', 'required' => true],
                'stemcraft_availability' => ['label' => 'STEMCraft availability note', 'default' => 'The world files aren’t available yet. When they’re ready, each download will show the Minecraft edition and version you’ll need.', 'max' => 1200, 'type' => 'textarea'],
                'stemcraft_compatibility' => ['label' => 'STEMCraft compatibility note', 'default' => 'Some server features, like custom items and minigames, may not work in your own copy.', 'max' => 1200, 'type' => 'textarea'],
                'cairns_heading' => ['label' => 'Cairns Minecraft section heading', 'default' => 'Cairns Minecraft', 'max' => 100, 'type' => 'text', 'required' => true],
                'cairns_intro' => ['label' => 'Cairns Minecraft introduction', 'default' => 'Cairns Minecraft ran from 2016 to 2022. These downloads preserve the worlds from the original community.', 'max' => 1200, 'type' => 'textarea'],
            ],
        ];
    }

    /** @return array<string, string> */
    public static function content(): array
    {
        $saved = json_decode((string) SiteOption::value(self::OPTION, '{}'), true);
        $copy = [];
        foreach (self::groups() as $fields) {
            foreach ($fields as $name => $field) {
                $value = is_array($saved) && is_string($saved[$name] ?? null) ? $saved[$name] : $field['default'];
                $copy[$name] = $value;
            }
        }

        return $copy;
    }

    /** @return array<string, list<string>> */
    public static function rules(): array
    {
        $rules = [];
        foreach (self::groups() as $fields) {
            foreach ($fields as $name => $field) {
                $rules[$name] = [($field['required'] ?? false) ? 'required' : 'nullable', 'string', 'max:'.$field['max']];
                if ($field['type'] === 'email') {
                    $rules[$name][] = 'email:rfc';
                }
            }
        }

        return $rules;
    }
}
