<?php

namespace AmirGaberDev\BugHub\Tests\Unit;

use AmirGaberDev\BugHub\Support\RequestRecorder;
use AmirGaberDev\BugHub\Support\Sanitizer;
use AmirGaberDev\BugHub\Support\Secrets;
use PHPUnit\Framework\TestCase;

/** The agent removes what the libraries do. The names are in tests/Fixtures/secrets.json, the hub's too. */
class SecretsTest extends TestCase
{
    private function clean(mixed $value): mixed
    {
        return Sanitizer::clean($value);
    }

    private function list(string $key): array
    {
        return json_decode(file_get_contents(dirname(__DIR__) . '/Fixtures/secrets.json'), true, 512, JSON_THROW_ON_ERROR)[$key];
    }

    public function test_the_names(): void
    {
        foreach ($this->list('secret') as $name) {
            $this->assertTrue(Secrets::isSecret($name), $name);
        }
        foreach ($this->list('plain') as $name) {
            $this->assertFalse(Secrets::isSecret($name), $name);
        }
        foreach ([...$this->list('secret_in_url'), ...$this->list('secret')] as $name) {
            $this->assertTrue(Secrets::isSecret($name, true), "in a URL: $name");
        }
        foreach ($this->list('plain_in_url') as $name) {
            $this->assertFalse(Secrets::isSecret($name, true), "in a URL: $name");
        }
    }

    public function test_a_secret_is_removed_whatever_its_value_and_however_deep(): void
    {
        $values = ['1234', 1234, 12.5, -7, '', [1, 2, 3, 4], ['1', '2'], ['hunter2', ['a' => 1]], ['value' => 'hunter2', 'n' => [1, 2]], "hun\"ter,2}"];
        foreach ($this->list('secret') as $name) {
            foreach ($values as $value) {
                $data = ['id' => 7, $name => $value, 'name' => 'Ali', 'list' => [['deep' => [$name => $value]]]];
                $clean = ['id' => 7, $name => '[removed]', 'name' => 'Ali', 'list' => [['deep' => [$name => '[removed]']]]];
                $this->assertSame($clean, $this->clean($data), "$name " . json_encode($value));
                $json = json_encode($data);
                $this->assertSame($clean, json_decode($this->clean($json), true), $json);
                // JSON inside a text of a JSON
                $this->assertSame(['body' => $clean], array_map(fn ($b) => json_decode($b, true), json_decode($this->clean(json_encode(['body' => $json])), true)), $json);
            }
        }
        foreach ($this->list('plain') as $name) {
            foreach ([1234, '1234'] as $value) {
                $this->assertSame([$name => $value], $this->clean([$name => $value]));
                $this->assertSame(json_encode([$name => $value]), $this->clean(json_encode([$name => $value])));
            }
        }
    }

    public function test_texts_forms_and_cut_bodies(): void
    {
        foreach ($this->list('texts_with_1234') as $text) {
            $clean = $this->clean($text);
            $this->assertStringNotContainsString('1234', $clean, $text);
            $this->assertStringContainsString('[removed]', $clean, $text);
        }
        foreach ($this->list('texts_as_they_are') as $text) {
            $this->assertSame($text, $this->clean($text));
        }
        $this->assertSame('pin=[removed]&user[otp]=[removed]&user%5Bcvv%5D=[removed]&a=1&b=100%', $this->clean('pin=1234&user[otp]=55&user%5Bcvv%5D=777&a=1&b=100%'));
        $this->assertSame('{"z":1.10,"a":"حفظ, {ok}","token":null,"otp": "[removed]" ,"list":[{"pin":"[removed]"}],"b":"\"q\""}', $this->clean('{"z":1.10,"a":"حفظ, {ok}","token":null,"otp": 1234 ,"list":[{"pin":"12"}],"b":"\"q\""}'));
        $this->assertSame('https://x.test/a?pin=[removed]&id=5&sig=[removed]&key=[removed]', $this->clean('https://x.test/a?pin=1234&id=5&sig=9&key=abc'));
    }

    public function test_a_long_text_is_read_in_one_go(): void
    {
        $started = microtime(true);
        foreach (['{"token":"', 'a "token":"'] as $start) {
            $this->assertStringNotContainsString('hunter2', $this->clean($start . str_repeat('\\"hunter2', 50000)));
        }
        // nor can one be written to take long
        foreach (['"pin":[', '{"code":', '{"pin":{', 'pin=[', '"pin":"\\"', "pin='", '?pin=', '[{', 'a=&'] as $piece) {
            $this->clean(str_repeat($piece, intdiv(200000, strlen($piece))));
        }
        $this->assertLessThan(5, microtime(true) - $started);
    }

    public function test_an_errors_code_stays_and_a_typed_one_goes(): void
    {
        $this->assertSame(['code' => 500], Sanitizer::clean(['code' => 500]));
        $this->assertSame(['code' => 'OTP_INVALID'], Sanitizer::clean(['code' => 'OTP_INVALID']));
        $this->assertSame(['code' => '[removed]'], Sanitizer::clean(['code' => 4821]));
        $this->assertSame(['code' => 4821], Sanitizer::clean(['code' => 4821], null, false));
        $this->assertSame(['code' => '[removed]'], Sanitizer::clean(['code' => 123], null, true));
    }

    public function test_a_querys_secret_numbers_are_removed(): void
    {
        $this->assertSame(['[removed]', 'Ali', 3], RequestRecorder::bindings('update `cards` set `pin` = ?, `name` = ? where `id` = ?', [1234, 'Ali', 3]));
        $this->assertSame(['Ali', '[removed]', '[removed]'], RequestRecorder::bindings('insert into cards (name, card_number, cvv) values (?, ?, ?)', ['Ali', 4111, 123]));
        $this->assertSame("select * from cards where pin = '[removed]' and `cvv` = '[removed]' and id = 3 and code = 500", RequestRecorder::sql('select * from cards where pin = 1234 and `cvv` = "123" and id = 3 and code = 500'));
    }
}
