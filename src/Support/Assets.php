<?php

namespace AmirGaberDev\BugHub\Support;

class Assets
{
    /** The package stylesheet (scoped under .bh), inlined by the page views. */
    public static function css(): string
    {
        return (string) file_get_contents(__DIR__.'/../../resources/css/bughub.css');
    }
}
