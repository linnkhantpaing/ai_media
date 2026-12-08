<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Tests name their own models; the built-in automatic fallbacks are added only where a test asks.
        config(['media.auto_text_fallbacks' => [], 'media.auto_speech_fallbacks' => [], 'media.youtube_import' => true, 'media.early_separation' => false, 'media.ai_parallel' => 1]);
    }
}
