<?php

namespace Tests\Unit;

use App\Services\Media\MediaVoices;
use App\Services\Media\SpokenText;
use Tests\TestCase;

class SpokenTextTest extends TestCase
{
    public function test_burmese_numbers_are_read_with_the_linked_tones(): void
    {
        $cases = [0 => 'သုည', 10 => 'တစ်ဆယ်', 15 => 'တစ်ဆယ့်ငါး', 105 => 'တစ်ရာ့ငါး', 1500 => 'တစ်ထောင့်ငါးရာ', 2024 => 'နှစ်ထောင့်နှစ်ဆယ့်လေး',
            25000 => 'နှစ်သောင်းငါးထောင်', 100000 => 'တစ်သိန်း', 1234567 => 'တစ်သန်းနှစ်သိန်းသုံးသောင်းလေးထောင့်ငါးရာ့ခြောက်ဆယ့်ခုနစ်', 20000000 => 'နှစ်ဆယ်သန်း'];
        foreach ($cases as $number => $words) {
            $this->assertSame($words, SpokenText::burmeseNumber($number), (string) $number);
        }
    }

    public function test_spoken_text_reads_numbers_and_drops_symbols_but_keeps_the_words(): void
    {
        $this->assertSame('နှစ်ထောင့်နှစ်ဆယ့်လေး ခုနှစ်မှာ ငါးဆယ်ရာခိုင်နှုန်း လျှော့ပြီး တစ်ထောင့်ငါးရာ ကျပ် သုံးဒသမငါး၊ ဟုတ်လား။',
            SpokenText::prepare('၂၀၂၄ ခုနှစ်မှာ 50% လျှော့ပြီး 1,500 ကျပ် 3.5 ... 😀 **ဟုတ်လား**', 'my'));
        $this->assertSame('Chapter 3 begins.', SpokenText::prepare('Chapter 3 begins.', 'en'), 'Only Burmese narration reads digits as words.');
    }

    public function test_syllables_count_burmese_syllables_not_characters(): void
    {
        $this->assertSame(9, SpokenText::syllables('ကောင်လေးဟာ အိပ်ရာက နိုးလာတော့'));
        $this->assertSame(3, SpokenText::syllables('မင်္ဂလာ'), 'A kinzi closes its syllable; the stacked consonant starts the next.');
        $this->assertSame(2, SpokenText::syllables('ကမ္ဘာ'));
    }

    public function test_pace_factor_corrects_gently_and_leaves_close_takes_alone(): void
    {
        $this->assertSame(1.0, MediaVoices::paceFactor(51, 10.0), 'A take at the target pace is untouched.');
        $this->assertSame(1.0, MediaVoices::paceFactor(51, 10.05), 'Under 1% off is left alone.');
        $this->assertSame(1.04, MediaVoices::paceFactor(40, 10.0), 'A slow take is nudged at most 4% (stretching changes the voice colour).');
        $this->assertSame(0.96, MediaVoices::paceFactor(80, 10.0), 'A fast take is nudged at most 4%.');
        $this->assertSame(1.0, MediaVoices::paceFactor(56, 10.0, 5.61), 'A faster take asked for by dubbing keeps its faster pace.');
    }
}
