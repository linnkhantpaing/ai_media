<?php

namespace App\Services\Brand;

/**
 * End card templates and the customer's design for one. A design is the template plus what the
 * customer changed: headline, subline, buttons, background, colours, duration, sound and the
 * headline animation. Empty texts mean "the template's text in the customer's language".
 */
final class OutroTemplates
{
    public const BUTTONS = ['like', 'follow', 'subscribe', 'share'];

    public const SOUNDS = ['auto', 'chime', 'whoosh', 'boom', 'none'];

    public const ANIMATIONS = ['auto', 'letters', 'words', 'typewriter', 'tracking', 'fade', 'wipe'];

    public const DURATIONS = [3, 4, 5];

    /** Background gradients: [from, to]. */
    public const GRADIENTS = [
        'midnight' => ['#0B1026', '#2B1E5C'], 'sunset' => ['#3A0D2E', '#C2410C'], 'ocean' => ['#04202E', '#0E6E8C'],
        'gold' => ['#140C02', '#5A3D0C'], 'neon' => ['#07021A', '#3B0A5C'], 'mono' => ['#050505', '#262626'],
    ];

    public const TEMPLATES = [
        'cinematic' => ['category' => 'end', 'accent' => '#E9C46A', 'text' => '#FFFFFF', 'background' => 'blur', 'sound' => 'boom', 'animation' => 'tracking', 'buttons' => ['like', 'follow'],
            'headline' => ['en' => 'THE END', 'my' => 'THE END', 'th' => 'THE END'],
            'subline' => ['en' => 'Thanks for watching', 'my' => 'ကြည့်ရှုပေးတဲ့အတွက် ကျေးဇူးတင်ပါတယ်', 'th' => 'ขอบคุณที่รับชม']],
        'sparkle' => ['category' => 'social', 'accent' => '#FFD400', 'text' => '#FFFFFF', 'background' => 'blur', 'sound' => 'chime', 'animation' => 'letters', 'buttons' => ['like', 'follow'],
            'headline' => ['en' => 'Thanks for watching!', 'my' => 'ကြည့်ပေးလို့ ကျေးဇူးပါ!', 'th' => 'ขอบคุณที่รับชม!'],
            'subline' => ['en' => 'Follow for more', 'my' => 'နောက်ထပ် ဗီဒီယိုများအတွက် Follow လုပ်ထားပါ', 'th' => 'กดติดตามเพื่อดูคลิปใหม่']],
        'neon' => ['category' => 'end', 'accent' => '#FF2BD6', 'text' => '#FFFFFF', 'background' => 'gradient:neon', 'sound' => 'chime', 'animation' => 'flicker', 'buttons' => ['like', 'subscribe'],
            'headline' => ['en' => 'SEE YOU NEXT TIME', 'my' => 'နောက်တစ်ကြိမ် ပြန်ဆုံမယ်', 'th' => 'แล้วพบกันใหม่'],
            'subline' => ['en' => '', 'my' => '', 'th' => '']],
        'glitch' => ['category' => 'social', 'accent' => '#00E5FF', 'text' => '#FFFFFF', 'background' => 'gradient:midnight', 'sound' => 'whoosh', 'animation' => 'glitch', 'buttons' => ['follow', 'share'],
            'headline' => ['en' => 'FOLLOW FOR MORE', 'my' => 'နောက်ထပ်ကြည့်ရန် Follow လုပ်ပါ', 'th' => 'กดติดตามดูเพิ่ม'],
            'subline' => ['en' => 'New videos every week', 'my' => 'ဗီဒီယိုအသစ်တွေ ပုံမှန်တင်ပေးနေပါတယ်', 'th' => 'คลิปใหม่ทุกสัปดาห์']],
        'elegant' => ['category' => 'end', 'accent' => '#F5F5F4', 'text' => '#FFFFFF', 'background' => 'blur', 'sound' => 'chime', 'animation' => 'words', 'buttons' => ['like', 'follow'],
            'headline' => ['en' => 'Thank you for watching', 'my' => 'ကြည့်ရှုပေးတဲ့အတွက် ကျေးဇူးတင်ပါတယ်', 'th' => 'ขอบคุณที่รับชม'],
            'subline' => ['en' => '', 'my' => '', 'th' => '']],
        'coming_soon' => ['category' => 'teaser', 'accent' => '#FFB703', 'text' => '#FFFFFF', 'background' => 'blur', 'sound' => 'boom', 'animation' => 'tracking', 'buttons' => ['follow', 'subscribe'],
            'headline' => ['en' => 'COMING SOON', 'my' => 'မကြာမီ လာမည်', 'th' => 'เร็ว ๆ นี้'],
            'subline' => ['en' => 'Part 2', 'my' => 'အပိုင်း ၂', 'th' => 'ภาค 2']],
        'next_episode' => ['category' => 'teaser', 'accent' => '#34E0A1', 'text' => '#FFFFFF', 'background' => 'blur', 'sound' => 'whoosh', 'animation' => 'wipe', 'buttons' => ['follow', 'subscribe'],
            'headline' => ['en' => 'NEXT EPISODE', 'my' => 'နောက်အပိုင်းမှာ ဆက်ကြည့်ပါ', 'th' => 'ตอนต่อไป'],
            'subline' => ['en' => 'Episode 2 · Coming soon', 'my' => 'အပိုင်း ၂ · မကြာမီ', 'th' => 'ตอนที่ 2 · เร็ว ๆ นี้']],
    ];

    /** Button labels when the Brand Kit leaves them empty. */
    public const LABELS = [
        'like' => ['en' => 'Like', 'my' => 'Like ပေးပါ', 'th' => 'กดไลก์'],
        'follow' => ['en' => 'Follow', 'my' => 'Follow လုပ်ပါ', 'th' => 'กดติดตาม'],
        'subscribe' => ['en' => 'Subscribe', 'my' => 'Subscribe လုပ်ပါ', 'th' => 'กดซับ'],
        'share' => ['en' => 'Share', 'my' => 'Share ပါ', 'th' => 'แชร์'],
    ];

    /** A complete, valid design; anything unknown falls back to the template's defaults. */
    public static function normalize(mixed $design): array
    {
        $design = is_array($design) ? $design : [];
        $id = isset(self::TEMPLATES[$design['template'] ?? null]) ? $design['template'] : 'cinematic';
        $template = self::TEMPLATES[$id];
        $color = fn (mixed $value, string $fallback): string => is_string($value) && preg_match('/^#[0-9A-Fa-f]{6}$/', $value) ? strtoupper($value) : $fallback;
        $buttons = array_values(array_unique(array_filter(is_array($design['buttons'] ?? null) ? $design['buttons'] : $template['buttons'], fn ($button) => in_array($button, self::BUTTONS, true))));
        $background = (string) ($design['background'] ?? $template['background']);
        if (! ($background === 'blur' || (str_starts_with($background, 'gradient:') && isset(self::GRADIENTS[substr($background, 9)])) || preg_match('/^image:[a-z0-9]{8,32}$/', $background))) {
            $background = $template['background'];
        }

        return [
            'template' => $id,
            'headline' => mb_substr(trim((string) ($design['headline'] ?? '')), 0, 40),
            'subline' => mb_substr(trim((string) ($design['subline'] ?? '')), 0, 60),
            'buttons' => array_slice($buttons, 0, 2),
            'background' => $background,
            'accent' => $color($design['accent'] ?? null, $template['accent']),
            'text' => $color($design['text'] ?? null, $template['text']),
            'duration' => in_array((int) ($design['duration'] ?? 0), self::DURATIONS, true) ? (int) $design['duration'] : 4,
            'sound' => in_array($design['sound'] ?? null, self::SOUNDS, true) ? $design['sound'] : 'auto',
            'animation' => in_array($design['animation'] ?? null, self::ANIMATIONS, true) ? $design['animation'] : 'auto',
        ];
    }

    /** The template's own design (used when a customer picks it in the gallery). */
    public static function defaults(string $id): array
    {
        $template = self::TEMPLATES[$id] ?? self::TEMPLATES['cinematic'];

        return self::normalize(['template' => isset(self::TEMPLATES[$id]) ? $id : 'cinematic', 'buttons' => $template['buttons'], 'background' => $template['background'],
            'accent' => $template['accent'], 'text' => $template['text']]);
    }

    /** Validation rules for a design under $prefix. */
    public static function rules(string $prefix): array
    {
        return [
            $prefix => ['sometimes', 'array:template,headline,subline,buttons,background,accent,text,duration,sound,animation'],
            $prefix.'.template' => ['sometimes', 'in:'.implode(',', array_keys(self::TEMPLATES))],
            $prefix.'.headline' => ['sometimes', 'nullable', 'string', 'max:40'],
            $prefix.'.subline' => ['sometimes', 'nullable', 'string', 'max:60'],
            $prefix.'.buttons' => ['sometimes', 'array', 'max:2'],
            $prefix.'.buttons.*' => ['in:'.implode(',', self::BUTTONS)],
            $prefix.'.background' => ['sometimes', 'string', 'max:60'],
            $prefix.'.accent' => ['sometimes', 'regex:/^#[a-fA-F0-9]{6}$/'],
            $prefix.'.text' => ['sometimes', 'regex:/^#[a-fA-F0-9]{6}$/'],
            $prefix.'.duration' => ['sometimes', 'integer', 'in:3,4,5'],
            $prefix.'.sound' => ['sometimes', 'in:'.implode(',', self::SOUNDS)],
            $prefix.'.animation' => ['sometimes', 'in:'.implode(',', self::ANIMATIONS)],
        ];
    }

    /** Template list for the gallery (texts in the customer's language, sample videos). */
    public static function catalog(string $locale): array
    {
        $rows = [];
        foreach (self::TEMPLATES as $id => $template) {
            $rows[] = ['id' => $id, 'category' => $template['category'], 'headline' => $template['headline'][$locale] ?? $template['headline']['en'],
                'subline' => $template['subline'][$locale] ?? $template['subline']['en'], 'defaults' => self::defaults($id),
                'sample' => '/images/outro-templates/'.$id.'.mp4', 'poster' => '/images/outro-templates/'.$id.'.jpg'];
        }

        return $rows;
    }

    public static function text(array $design, string $field, string $locale): string
    {
        if ($design[$field] !== '') {
            return $design[$field];
        }
        $texts = self::TEMPLATES[$design['template']][$field];

        return $texts[$locale] ?? $texts['en'];
    }

    public static function label(string $button, string $locale, array $custom = []): string
    {
        return trim((string) ($custom[$button] ?? '')) ?: (self::LABELS[$button][$locale] ?? self::LABELS[$button]['en']);
    }
}
