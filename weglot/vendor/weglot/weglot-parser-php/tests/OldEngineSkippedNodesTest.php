<?php

namespace Weglot\Parser\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Weglot\Parser\ConfigProvider\ManualConfigProvider;
use Weglot\Parser\Definitions\Enum\BotType;
use Weglot\Parser\Formatter\IgnoredNodes;
use Weglot\Parser\Parser;

/**
 * Translation engines 1 and 2 print a node their checkers skip (inside <code>, "[vc_" text, an
 * excluded block, outside the whitelist) as they found it. The page's own entities stay escaped:
 * text a visitor wrote (a comment) must never become markup. Engine 2 only puts back the inline
 * tags its merge escaped in the source.
 */
class OldEngineSkippedNodesTest extends TestCase
{
    private const PAYLOAD = '&lt;svg onload=alert(1)&gt;';

    /**
     * @var array<string, mixed>
     */
    private $serverBackup = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->serverBackup = $_SERVER;
        $_SERVER['HTTP_HOST'] = 'example.com';
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->serverBackup;

        parent::tearDown();
    }

    /**
     * @param array<string> $excludeBlocks
     * @param array<string> $whiteList
     */
    private function parser(int $translationEngine, array $excludeBlocks = [], array $whiteList = []): Parser
    {
        return new Parser($translationEngine, new ManualConfigProvider('https://example.com/', BotType::HUMAN, 'title'), $excludeBlocks, [], $whiteList);
    }

    /**
     * The page as the parser prints it before any translation is applied: what a skipped node
     * becomes, since the formatters never touch it.
     */
    private function parsed(Parser $parser, string $body): string
    {
        $result = $parser->parse('<html><body><p>Control sentence</p>'.$body.'</body></html>');
        static::assertIsArray($result['tree']);

        return $result['tree']['dom']->save();
    }

    /**
     * @return array<string, array{int, array<string>, array<string>, string}>
     */
    public static function skippedNodes(): array
    {
        $cases = [];
        foreach ([1, 2, 3] as $engine) {
            $cases["engine $engine, inside <code>"] = [$engine, [], [], '<div class="comments"><p><code>'.self::PAYLOAD.'</code></p></div>'];
            $cases["engine $engine, \"[vc_\" text"] = [$engine, [], [], '<div class="comments"><p>[vc_row]'.self::PAYLOAD.'</p></div>'];
            $cases["engine $engine, excluded block"] = [$engine, ['.comments'], [], '<div class="comments"><p>Nice post '.self::PAYLOAD.'</p></div>'];
            $cases["engine $engine, outside the whitelist"] = [$engine, ['.comments'], ['.article'], '<div class="article"><p>Article</p></div><div class="comments"><p>Nice post '.self::PAYLOAD.'</p></div>'];
        }

        return $cases;
    }

    /**
     * The annotation is for PHPUnit 9, which the PHP 7.4 CI job resolves and which ignores attributes.
     *
     * @dataProvider skippedNodes
     *
     * @param array<string> $excludeBlocks
     * @param array<string> $whiteList
     */
    #[DataProvider('skippedNodes')]
    public function testASkippedNodeKeepsThePageEntities(int $engine, array $excludeBlocks, array $whiteList, string $body): void
    {
        $output = $this->parsed($this->parser($engine, $excludeBlocks, $whiteList), $body);

        static::assertStringNotContainsString('<svg', $output);
        static::assertStringContainsString(self::PAYLOAD, $output);
    }

    /**
     * The case the decode was written for (weglot-php 87c0967, 2018): engine 2 escapes inline
     * tags in the source to merge a sentence, and an excluded block must not show them escaped.
     */
    public function testEngine2PutsBackTheInlineTagsItEscapedInAnExcludedBlock(): void
    {
        $output = $this->parsed(
            $this->parser(2, ['.comments']),
            '<div class="comments"><p>Hello <strong>world</strong>, <em class="note">nested <b>bold</b></em> and '.self::PAYLOAD.'</p></div>'
        );

        static::assertStringContainsString('<p>Hello <strong>world</strong>, <em class="note">nested <b>bold</b></em> and '.self::PAYLOAD.'</p>', $output);
    }

    public function testEngine2PutsBackTheInlineTagsOutsideTheWhitelist(): void
    {
        $output = $this->parsed(
            $this->parser(2, ['.comments'], ['.article']),
            '<div class="article"><p>Article</p></div><div class="comments"><p>Hello <strong>world</strong> and '.self::PAYLOAD.'</p></div>'
        );

        static::assertStringContainsString('<p>Hello <strong>world</strong> and '.self::PAYLOAD.'</p>', $output);
    }

    public function testEngine2PutsBackTheInlineTagsOfAVcText(): void
    {
        $output = $this->parsed($this->parser(2), '<p>[vc_row] Hello <strong>world</strong></p>');

        static::assertStringContainsString('<p>[vc_row] Hello <strong>world</strong></p>', $output);
    }

    public function testEngine2SendsTheSameWordsAsBefore(): void
    {
        $parser = $this->parser(2);
        $parser->parse('<html><body><p>Hello <strong>world</strong> and '.self::PAYLOAD.'</p></body></html>');

        $words = [];
        foreach ($parser->getWords() as $word) {
            $words[] = $word->getWord();
        }

        static::assertSame(['Hello &lt;strong&gt;world&lt;/strong&gt; and '.self::PAYLOAD], $words);
    }

    /**
     * The merge escapes inline tags anywhere in the raw source. A tag that is not markup on the
     * page (a JS string, a comment, the text of a textarea, an attribute value) must not let a
     * visitor's identical entity text become live HTML.
     *
     * @return array<string, array{string}>
     */
    public static function inertCarriers(): array
    {
        $markup = '<b title=x onmouseover=alert(1)>x</b>';

        return [
            'script string' => ['<script>var s = "'.$markup.'";</script>'],
            'HTML comment' => ['<!-- '.$markup.' -->'],
            'textarea' => ['<textarea>'.$markup.'</textarea>'],
            'title' => ['<title>'.$markup.'</title>'],
            'template' => ['<template>'.$markup.'</template>'],
            'noscript' => ['<noscript>'.$markup.'</noscript>'],
            'attribute value' => ['<div data-x="'.$markup.'">a</div>'],
        ];
    }

    /**
     * @dataProvider inertCarriers
     */
    #[DataProvider('inertCarriers')]
    public function testEngine2KeepsAnEntityTextEscapedWhenTheSameTagIsNotMarkup(string $carrier): void
    {
        $output = $this->parsed(
            $this->parser(2, ['.comments']),
            $carrier.'<div class="comments"><p>&lt;b title=x onmouseover=alert(1)&gt;x&lt;/b&gt;</p></div>'
        );

        static::assertStringContainsString('<p>&lt;b title=x onmouseover=alert(1)&gt;x&lt;/b&gt;</p>', $output);
    }

    /**
     * The merge escapes the inline tags of a script or a style too, and a browser never decodes
     * entities there: their source content comes back byte for byte, entities included.
     */
    public function testEngine2GivesScriptsAndStylesTheirSourceContentBack(): void
    {
        $script = '<script>var tip = "<b title=x>x</b>"; var safe = "&lt;b title=x&gt;x&lt;/b&gt;";</script>';
        $style = '<style>.a:before{content:"<em>e</em>"}</style>';
        $jsonLd = '<script type="application/ld+json">{"name":"<strong>Shop</strong>"}</script>';

        $output = $this->parsed($this->parser(2, ['.comments']), $script.$style.$jsonLd.'<p>A <b title=x>x</b> b</p>');

        static::assertStringContainsString($script, $output);
        static::assertStringContainsString($style, $output);
        static::assertStringContainsString($jsonLd, $output);
    }

    /**
     * Matching is by text: an entity text identical to markup the page renders becomes that
     * markup, which already runs on the page. Nothing else is decoded.
     */
    public function testAnEntityTextIdenticalToRenderedMarkupBecomesThatMarkupOnly(): void
    {
        $output = $this->parsed(
            $this->parser(2, ['.comments']),
            '<p><b>real</b></p><div class="comments"><p>&lt;b&gt;real&lt;/b&gt; '.self::PAYLOAD.'</p></div>'
        );

        static::assertStringContainsString('<p><b>real</b> '.self::PAYLOAD.'</p>', $output);
    }

    public function testRestoringLeavesAnAttributeValueWithoutBreakout(): void
    {
        $source = '<p>A <b title="x &quot;y&quot;">bold</b> word</p>';
        $formatter = (new IgnoredNodes($source))->setRenderedMarkup($source);
        $formatter->handle();

        static::assertSame(
            'value <b title="x &quot;y&quot;">bold</b> and '.self::PAYLOAD,
            $formatter->restore('value &lt;b title="x &quot;y&quot;"&gt;bold&lt;/b&gt; and '.self::PAYLOAD)
        );
    }

    public function testAParseStartsWithAnEmptyRecord(): void
    {
        $parser = $this->parser(2, ['.comments']);
        $parser->parse('<html><body><p>First <b>page</b></p></body></html>');

        $output = $this->parsed($parser, '<div class="comments"><p>&lt;b&gt;page&lt;/b&gt;</p></div>');

        static::assertStringContainsString('<p>&lt;b&gt;page&lt;/b&gt;</p>', $output);
    }

    public function testEngine1RestoresNothing(): void
    {
        $output = $this->parsed(
            $this->parser(1, ['.comments']),
            '<p>Hello <strong>world</strong></p><div class="comments"><p>&lt;strong&gt;world&lt;/strong&gt;</p></div>'
        );

        static::assertStringContainsString('<p>&lt;strong&gt;world&lt;/strong&gt;</p>', $output);
    }

    /**
     * The JSON checker parses an HTML value with a nested parseHTML() on the same parser: the
     * value restores its own inline tags, and the page's record is not mixed with it.
     */
    public function testAJsonValueDoesNotRestoreTheTagsOfThePage(): void
    {
        $parser = $this->parser(2);
        $parser->parse('<html><body><p>Hello <strong>world</strong></p></body></html>');
        $result = $parser->parse((string) json_encode(['content' => '<div><p>[vc_row] &lt;strong&gt;world&lt;/strong&gt;</p></div>']));

        static::assertIsArray($result['tree']);
        $value = $result['tree']['paths'][0]['parsed'] ?? null;
        static::assertIsArray($value);
        static::assertSame('<div><p>[vc_row] &lt;strong&gt;world&lt;/strong&gt;</p></div>', $value['dom']->save());
    }

    /**
     * An HTML value inside a JSON is parsed by a nested parseHTML() on the same parser.
     */
    public function testEngine2RestoresOnlyItsInlineTagsInAnHtmlValueOfAJson(): void
    {
        $parser = $this->parser(2);
        $result = $parser->parse((string) json_encode(['content' => '<div><p>[vc_row] Hello <strong>world</strong> '.self::PAYLOAD.'</p></div>']));

        static::assertIsArray($result['tree']);
        $value = $result['tree']['paths'][0]['parsed'] ?? null;
        static::assertIsArray($value);
        static::assertSame('<div><p>[vc_row] Hello <strong>world</strong> '.self::PAYLOAD.'</p></div>', $value['dom']->save());
    }
}
