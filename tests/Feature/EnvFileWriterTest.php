<?php

namespace Tests\Feature;

use App\Services\EnvFileWriter;
use RuntimeException;
use Tests\TestCase;

class EnvFileWriterTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->path = tempnam(sys_get_temp_dir(), 'snapcode_env_');
        file_put_contents($this->path, "APP_NAME=SnapCode\nSERPER_API_KEY=old\n");
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
        parent::tearDown();
    }

    public function test_it_updates_existing_keys_and_preserves_other_lines(): void
    {
        $writer = new EnvFileWriter($this->path);
        $writer->set(['SERPER_API_KEY' => 'new_key_123']);

        $content = file_get_contents($this->path);
        $this->assertStringContainsString("APP_NAME=SnapCode\n", $content);
        $this->assertStringContainsString("SERPER_API_KEY=new_key_123\n", $content);
        $this->assertStringNotContainsString('old', $content);
    }

    public function test_it_appends_missing_keys_and_quotes_special_values(): void
    {
        $writer = new EnvFileWriter($this->path);
        $writer->set(['GEMINI_API_KEY' => 'value with space #1', 'EMPTY_KEY' => '']);

        $content = file_get_contents($this->path);
        $this->assertStringContainsString('GEMINI_API_KEY="value with space #1"', $content);
        $this->assertStringContainsString('EMPTY_KEY=', $content);
    }

    public function test_it_rejects_multiline_values_and_invalid_keys(): void
    {
        $writer = new EnvFileWriter($this->path);

        try {
            $writer->set(['SERPER_API_KEY' => "abc\nINJECTED=1"]);
            $this->fail('Expected exception for multiline value.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('single-line', $e->getMessage());
        }

        $this->expectException(RuntimeException::class);
        $writer->set(['bad-key' => 'x']);
    }
}
