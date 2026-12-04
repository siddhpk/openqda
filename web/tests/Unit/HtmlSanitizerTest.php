<?php

namespace Tests\Unit;

use App\Services\Qda\HtmlSanitizer;
use PHPUnit\Framework\TestCase;

class HtmlSanitizerTest extends TestCase
{
    public function test_scripts_handlers_and_dangerous_links_are_removed(): void
    {
        $html = '<html><head><script>steal()</script></head><body>'
            .'<p onclick="steal()">Hello <img src="x" onerror="steal()"> world</p>'
            .'<script>steal()</script><iframe src="https://evil.example"></iframe>'
            .'<a href="javascript:steal()">bad</a> <a href="jav&#x61;script:steal()">encoded</a>'
            .'<a href="/storage/x.html">relative</a> <a href="https://example.org">good</a>'
            .'<svg><script>steal()</script></svg><object data="x.swf"></object>'
            .'<form action="https://evil.example"><input name="password"></form>'
            .'</body></html>';
        $out = HtmlSanitizer::clean($html);

        $this->assertStringNotContainsStringIgnoringCase('script', $out);
        $this->assertStringNotContainsStringIgnoringCase('onerror', $out);
        $this->assertStringNotContainsStringIgnoringCase('onclick', $out);
        $this->assertStringNotContainsStringIgnoringCase('iframe', $out);
        $this->assertStringNotContainsStringIgnoringCase('javascript', $out);
        $this->assertStringNotContainsString('/storage/x.html', $out);
        $this->assertStringNotContainsString('<input', $out);
        $this->assertStringNotContainsString('<object', $out);
        $this->assertStringContainsString('href="https://example.org"', $out);
        $this->assertStringStartsWith('<html><body>', $out);
    }

    public function test_the_text_stays_so_codings_keep_their_place(): void
    {
        $html = '<html><body><h1 style="color:red" class="fixed inset-0 z-50">Interview 1</h1>'
            .'<p><font face="Arial">Q: How did you <b>feel</b>?</font></p>'
            .'<center>A: Safe.</center><ul><li>one</li><li>two</li></ul>'
            .'<table><tr><td colspan="2">cell</td></tr></table>'
            .'</body></html>';
        $out = HtmlSanitizer::clean($html);

        $this->assertSame(
            strip_tags(str_replace(['<br>', '<br/>'], '', $html)),
            strip_tags($out),
            'only tags and attributes go, never text'
        );
        $this->assertStringNotContainsString('style=', $out);
        $this->assertStringNotContainsString('class=', $out);
        $this->assertStringContainsString('<b>feel</b>', $out);
        $this->assertStringContainsString('<td colspan="2">', $out);
    }

    public function test_fragments_stay_fragments_and_long_texts_are_kept_whole(): void
    {
        $fragment = '<p>An edited text</p>';
        $this->assertSame($fragment, HtmlSanitizer::clean($fragment));

        $long = '<p>'.str_repeat('Lorem ipsum dolor sit amet. ', 5000).'</p>';
        $this->assertSame($long, HtmlSanitizer::clean($long));
        $this->assertSame('', HtmlSanitizer::clean(''));
    }
}
