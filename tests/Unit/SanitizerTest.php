<?php

namespace AmirGaberDev\BugHub\Tests\Unit;

use AmirGaberDev\BugHub\Support\Sanitizer;
use PHPUnit\Framework\TestCase;

class SanitizerTest extends TestCase
{
    public function test_a_bearer_token_in_json_context_is_removed_whole(): void
    {
        $out = Sanitizer::clean('local.ERROR: failed {"user_id":3,"token":"Bearer xyz123 more","x":1}');
        $this->assertStringNotContainsString('xyz123', $out);
        $this->assertStringNotContainsString('Bearer', $out);
        $this->assertStringContainsString('"x":1', $out);
        $this->assertStringContainsString('"user_id":3', $out);
    }

    public function test_array_values_with_spaces_are_removed(): void
    {
        $out = Sanitizer::clean(['token' => 'Bearer xyz', 'ok' => 'keep this']);
        $this->assertSame('[removed]', $out['token']);
        $this->assertSame('keep this', $out['ok']);
    }

    public function test_api_key_in_a_query_string_is_removed_up_to_the_ampersand(): void
    {
        $out = Sanitizer::clean('GET /pay?a=1&api_key=sk_live_SECRET99&b=2 HTTP/1.1');
        $this->assertStringNotContainsString('SECRET99', $out);
        $this->assertStringContainsString('a=1', $out);
        $this->assertStringContainsString('b=2', $out);
        $this->assertStringContainsString('api_key=[removed]', $out);
    }

    public function test_trailing_space_after_a_query_secret_and_a_bare_bearer_header(): void
    {
        $out = Sanitizer::clean('api_key=abc123 failed; Authorization: Bearer tok.en-9');
        $this->assertStringNotContainsString('abc123', $out);
        $this->assertStringNotContainsString('tok.en-9', $out);
    }

    public function test_single_quoted_and_escaped_json_values(): void
    {
        $this->assertStringNotContainsString('hunter two', Sanitizer::clean("password='hunter two' ok"));
        $this->assertStringNotContainsString('hunter two', Sanitizer::clean('{\"password\":\"hunter two\"}'));
    }

    public function test_phone_numbers_are_masked_like_the_reporter(): void
    {
        $out = Sanitizer::maskPhones('{"phone":"0500001234","purchase_id":3,"at":"2026-12-09 16:02:39","total":120.5} +966500000138');
        $this->assertStringContainsString('******1234', $out);
        $this->assertStringNotContainsString('0500001234', $out);
        $this->assertStringNotContainsString('966500000138', $out);
        $this->assertStringContainsString('"purchase_id":3', $out);
        $this->assertStringContainsString('2026-12-09 16:02:39', $out);
    }
}
