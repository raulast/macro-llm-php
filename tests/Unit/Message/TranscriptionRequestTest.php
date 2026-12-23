<?php

declare(strict_types=1);

namespace MacroLLM\Tests\Unit\Message;

use MacroLLM\Exception\MediaFileException;
use MacroLLM\Message\MediaFile;
use MacroLLM\Message\MediaPolicy;
use MacroLLM\Message\TranscriptionRequest;
use MacroLLM\Tests\TestCase;

final class TranscriptionRequestTest extends TestCase
{
    public function test_old_constructor_still_works_and_media_builds_from_file_path(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'macro-llm-tr-');
        $path = $tmp . '.wav';
        rename($tmp, $path);
        file_put_contents($path, 'AUDIO');

        try {
            $request = new TranscriptionRequest($path, 'es', 'lfm3-omni:latest');

            $this->assertSame($path, $request->filePath);
            $this->assertSame('es', $request->language);
            $this->assertSame('lfm3-omni:latest', $request->model);
            $this->assertSame('AUDIO', $request->media()->bytes());
        } finally {
            unlink($path);
        }
    }

    public function test_from_with_a_path_keeps_file_path_populated(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'macro-llm-tr-');
        $path = $tmp . '.wav';
        rename($tmp, $path);
        file_put_contents($path, 'AUDIO');

        $policy = MediaPolicy::default()->withAllowedPathRoots([sys_get_temp_dir()]);

        try {
            $request = TranscriptionRequest::from($path, language: 'es', model: 'm', policy: $policy);

            $this->assertSame($path, $request->filePath);
            $this->assertSame('es', $request->language);
            $this->assertSame('m', $request->model);
            $this->assertSame('AUDIO', $request->media()->bytes());
        } finally {
            unlink($path);
        }
    }

    public function test_from_with_a_media_file_leaves_file_path_empty(): void
    {
        $media   = MediaFile::fromBase64(base64_encode('AUDIO'), 'audio/wav');
        $request = TranscriptionRequest::from($media, model: 'm');

        $this->assertSame('', $request->filePath);
        $this->assertSame('AUDIO', $request->media()->bytes());
    }

    public function test_from_with_a_data_uri_is_decoded(): void
    {
        $b64     = base64_encode('AUDIO');
        $request = TranscriptionRequest::from('data:audio/wav;base64,' . $b64);

        $this->assertSame('', $request->filePath);
        $this->assertSame('AUDIO', $request->media()->bytes());
    }

    public function test_from_with_default_policy_rejects_a_readable_path_without_reading_it(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'macro-llm-tr-');
        $path = $tmp . '.wav';
        rename($tmp, $path);
        file_put_contents($path, 'SECRET');

        try {
            $this->expectException(MediaFileException::class);
            $this->expectExceptionMessage('neither an http(s) URL');
            TranscriptionRequest::from($path);
        } finally {
            unlink($path);
        }
    }

    public function test_from_with_a_path_outside_the_policy_root_is_rejected(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'macro-llm-tr-');
        $path = $tmp . '.wav';
        rename($tmp, $path);
        file_put_contents($path, 'AUDIO');

        $otherRoot = sys_get_temp_dir() . '/macro-llm-tr-other-' . uniqid('', true);
        mkdir($otherRoot);
        $policy = MediaPolicy::default()->withAllowedPathRoots([$otherRoot]);

        try {
            $this->expectException(MediaFileException::class);
            TranscriptionRequest::from($path, policy: $policy);
        } finally {
            unlink($path);
            rmdir($otherRoot);
        }
    }
}
