<?php

namespace AmirGaberDev\BugHub\Tests\Feature;

use AmirGaberDev\BugHub\Support\Signature;
use AmirGaberDev\BugHub\Tests\TestCase;

class SignatureTest extends TestCase
{
    public function test_valid_and_invalid(): void
    {
        $ts = (string) time();
        $sig = Signature::forBody($ts, '{"a":1}', 'k');
        $this->assertTrue(Signature::valid($ts, $sig, '{"a":1}', 'k', 300));
        $this->assertFalse(Signature::valid($ts, $sig, '{"a":2}', 'k', 300));
        $this->assertFalse(Signature::valid($ts, $sig, '{"a":1}', 'other', 300));
        $old = (string) (time() - 4000);
        $this->assertFalse(Signature::valid($old, Signature::forBody($old, 'x', 'k'), 'x', 'k', 300));
        $this->assertFalse(Signature::valid($ts, $sig, '{"a":1}', '', 300));
    }

    public function test_request_signature_binds_method_and_uri(): void
    {
        $this->assertNotSame(Signature::forRequest('1', 'GET', '/a', '', 'k'), Signature::forRequest('1', 'POST', '/a', '', 'k'));
        $this->assertNotSame(Signature::forRequest('1', 'GET', '/a', '', 'k'), Signature::forRequest('1', 'GET', '/b', '', 'k'));
    }
}
