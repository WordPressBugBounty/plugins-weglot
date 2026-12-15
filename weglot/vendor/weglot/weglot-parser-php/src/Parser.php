<?php

namespace Weglot\Parser;

use Weglot\Parser\Check\DomCheckerProvider;
use Weglot\Parser\Check\Regex\JsonChecker;
use Weglot\Parser\Check\RegexCheckerProvider;
use Weglot\Parser\ConfigProvider\ConfigProviderInterface;
use Weglot\Parser\Definitions\Enum\WordType;
use Weglot\Parser\Definitions\Exception\InvalidWordTypeException;
use Weglot\Parser\Definitions\TranslateEntry;
use Weglot\Parser\Definitions\WordCollection;
use Weglot\Parser\Definitions\WordEntry;
use Weglot\Parser\Formatter\DomFormatter;
use Weglot\Parser\Formatter\ExcludeBlocksFormatter;
use Weglot\Parser\Formatter\IgnoredNodes;
use Weglot\Parser\Formatter\JsonFormatter;
use Weglot\Parser\Util\SourceType;
use Weglot\Parser\Util\Text;
use WGSimpleHtmlDom\simple_html_dom;
use WGSimpleHtmlDom\simple_html_dom_node;

/**
 * @phpstan-import-type NodeData from DomCheckerProvider
 *
 * @phpstan-type HtmlTree = array{
 *     type: SourceType::SOURCE_HTML,
 *     source: string,
 *     dom: simple_html_dom,
 *     nodes: array<int, NodeData>,
 *     regexes: array<int, array<string, mixed>>,
 * }
 * @phpstan-type JsonTree = array{
 *      type: SourceType::SOURCE_JSON,
 *      source: string,
 *      jsonArray: string,
 *      paths: array<int, array<string, mixed>>,
 *  }
 * @phpstan-type TextTree = array{
 *     type: SourceType::SOURCE_TEXT,
 *     source: string|null,
 *     text: string,
 * }
 */
class Parser
{
    public const ATTRIBUTE_NO_TRANSLATE = 'data-wg-notranslate';
    public const ATTRIBUTE_TRANSLATE = 'data-wg-translate';
    public const ATTRIBUTE_TRANSLATE_INSIDE_BLOCKS = 'data-wg-translate-inside-blocks';

    /**
     * @var int
     */
    protected $translationEngine;

    /**
     * @var ConfigProviderInterface
     */
    protected $configProvider;

    /**
     * @var array<string>
     */
    protected $excludeBlocks;

    /**
     * @var array<string>
     */
    protected $whiteList;

    /**
     * @var array<string>
     */
    protected $translateInsideExclusionsBlocks;

    /**
     * @var array<int, array<string, mixed>>
     */
    protected $customSwitchers;

    /**
     * @var string
     */
    protected $languageFrom;

    /**
     * @var string
     */
    protected $languageTo;

    /**
     * @var WordCollection
     */
    protected $words;

    /**
     * @var DomCheckerProvider
     */
    protected $domCheckerProvider;

    /**
     * @var RegexCheckerProvider
     */
    protected $regexCheckerProvider;

    /**
     * @var IgnoredNodes
     */
    protected $ignoredNodesFormatter;

    /**
     * @var array<string>
     */
    protected $mergedSelectorsRemove = [];

    /**
     * @param array<string>                    $excludeBlocks
     * @param array<int, array<string, mixed>> $customSwitchers
     * @param array<string>                    $whiteList
     * @param array<string>                    $translateInsideExclusionsBlocks
     */
    public function __construct(int $translationEngine, ConfigProviderInterface $config, array $excludeBlocks = [], array $customSwitchers = [], array $whiteList = [], array $translateInsideExclusionsBlocks = [])
    {
        $this
            ->setTranslationEngine($translationEngine)
            ->setConfigProvider($config)
            ->setExcludeBlocks($excludeBlocks)
            ->setWhiteList($whiteList)
            ->setTranslateInsideExclusionsBlocks($translateInsideExclusionsBlocks)
            ->setCustomSwitchers($customSwitchers)
            ->setWords(new WordCollection())
            ->setDomCheckerProvider(new DomCheckerProvider($this, $translationEngine))
            ->setRegexCheckerProvider(new RegexCheckerProvider($this))
            ->setIgnoredNodesFormatter(new IgnoredNodes());
    }

    /**
     * @return $this
     */
    public function setTranslationEngine(int $translationEngine)
    {
        $this->translationEngine = $translationEngine;

        return $this;
    }

    public function getTranslationEngine(): int
    {
        return $this->translationEngine;
    }

    /**
     * @param array<string> $excludeBlocks
     *
     * @return $this
     */
    public function setExcludeBlocks(array $excludeBlocks)
    {
        $this->excludeBlocks = $excludeBlocks;

        return $this;
    }

    /**
     * @return array<string>
     */
    public function getExcludeBlocks()
    {
        return $this->excludeBlocks;
    }

    /**
     * @param array<string> $whiteList
     *
     * @return $this
     */
    public function setWhiteList(array $whiteList)
    {
        $this->whiteList = $whiteList;

        return $this;
    }

    /**
     * @return array<string>
     */
    public function getWhiteList()
    {
        return $this->whiteList;
    }

    /**
     * @return array<string>
     */
    public function getTranslateInsideExclusionsBlocks()
    {
        return $this->translateInsideExclusionsBlocks;
    }

    /**
     * @param array<string> $translateInsideExclusionsBlocks
     *
     * @return $this
     */
    public function setTranslateInsideExclusionsBlocks(array $translateInsideExclusionsBlocks)
    {
        $this->translateInsideExclusionsBlocks = $translateInsideExclusionsBlocks;

        return $this;
    }

    /**
     * Elements matching one of these selectors, and everything inside them, are never merged into
     * the surrounding sentence (translation engines 2 and 3), as the JS integration does.
     *
     * @since 0.1.3
     *
     * @param array<string> $mergedSelectorsRemove
     *
     * @return $this
     */
    public function setMergedSelectorsRemove(array $mergedSelectorsRemove)
    {
        $this->mergedSelectorsRemove = $mergedSelectorsRemove;

        return $this;
    }

    /**
     * @since 0.1.3
     *
     * @return array<string>
     */
    public function getMergedSelectorsRemove()
    {
        return $this->mergedSelectorsRemove;
    }

    /**
     * @param array<int, array<string, mixed>> $customSwitchers
     *
     * @return $this
     */
    public function setCustomSwitchers(array $customSwitchers)
    {
        $this->customSwitchers = $customSwitchers;

        return $this;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getCustomSwitchers()
    {
        return $this->customSwitchers;
    }

    /**
     * @return $this
     */
    public function setConfigProvider(ConfigProviderInterface $config)
    {
        $this->configProvider = $config;

        return $this;
    }

    /**
     * @return ConfigProviderInterface
     */
    public function getConfigProvider()
    {
        return $this->configProvider;
    }

    /**
     * @param string $languageFrom
     *
     * @return $this
     */
    public function setLanguageFrom($languageFrom)
    {
        $this->languageFrom = $languageFrom;

        return $this;
    }

    /**
     * @return string
     */
    public function getLanguageFrom()
    {
        return $this->languageFrom;
    }

    /**
     * @param string $languageTo
     *
     * @return $this
     */
    public function setLanguageTo($languageTo)
    {
        $this->languageTo = $languageTo;

        return $this;
    }

    /**
     * @return string
     */
    public function getLanguageTo()
    {
        return $this->languageTo;
    }

    /**
     * @return $this
     */
    public function setWords(WordCollection $wordCollection)
    {
        $this->words = $wordCollection;

        return $this;
    }

    /**
     * @return WordCollection
     */
    public function getWords()
    {
        return $this->words;
    }

    /**
     * @return $this
     */
    public function setRegexCheckerProvider(RegexCheckerProvider $regexCheckerProvider)
    {
        $this->regexCheckerProvider = $regexCheckerProvider;

        return $this;
    }

    /**
     * @return RegexCheckerProvider
     */
    public function getRegexCheckerProvider()
    {
        return $this->regexCheckerProvider;
    }

    /**
     * @return $this
     */
    public function setDomCheckerProvider(DomCheckerProvider $domCheckerProvider)
    {
        $this->domCheckerProvider = $domCheckerProvider;

        return $this;
    }

    /**
     * @return DomCheckerProvider
     */
    public function getDomCheckerProvider()
    {
        return $this->domCheckerProvider;
    }

    /**
     * @return $this
     */
    public function setIgnoredNodesFormatter(IgnoredNodes $ignoredNodesFormatter)
    {
        $this->ignoredNodesFormatter = $ignoredNodesFormatter;

        return $this;
    }

    /**
     * @return IgnoredNodes
     */
    public function getIgnoredNodesFormatter()
    {
        return $this->ignoredNodesFormatter;
    }

    /**
     * Engine 2: the source content of each script and style the merge escaped, by element of
     * the parsed DOM.
     *
     * @var \SplObjectStorage<simple_html_dom_node, string>|null
     */
    private $rawTextOriginals;

    /**
     * A browser never decodes entities in a script or a style: a skipped text node there gets its
     * source content back as is, not through the record of escaped fragments.
     *
     * @param simple_html_dom_node $node
     */
    public function getRawTextOriginal($node): ?string
    {
        $element = $node->parent;
        if (null === $this->rawTextOriginals || null === $element || !$this->rawTextOriginals->contains($element)) {
            return null;
        }

        return $this->rawTextOriginals[$element];
    }

    /**
     * @param string             $source
     * @param array<int, string> $extraKeys
     *
     * @return array{tree: HtmlTree|JsonTree|TextTree|string, words: WordCollection}
     *
     * @throws InvalidWordTypeException
     */
    public function parse($source, $extraKeys = [])
    {
        $type = self::getSourceType($source);

        if (SourceType::SOURCE_HTML === $type) {
            $tree = $this->parseHTML($source);
        } elseif (SourceType::SOURCE_JSON === $type) {
            $tree = $this->parseJSON($source, $extraKeys);
        } else {
            $tree = $this->parseText($source);
        }

        return ['tree' => $tree, 'words' => $this->getWords()];
    }

    /**
     * @param string $source
     *
     * @phpstan-return HtmlTree|string
     */
    public function parseHTML($source)
    {
        // Each source restores its own fragments only: the JSON and regex checkers call parseHTML()
        // again on a value of this page, whose record must not leak into the page's nodes.
        $ignoredNodesFormatter = $this->getIgnoredNodesFormatter();
        $outerReplacements = $ignoredNodesFormatter->getReplacements();
        $outerRawTextOriginals = $this->rawTextOriginals;
        $ignoredNodesFormatter->setReplacements([]);
        $this->rawTextOriginals = null;

        try {
            return $this->parseHTMLSource($source);
        } finally {
            $ignoredNodesFormatter->setReplacements($outerReplacements);
            $this->rawTextOriginals = $outerRawTextOriginals;
        }
    }

    /**
     * @param string $source
     *
     * @phpstan-return HtmlTree|string
     */
    private function parseHTMLSource($source)
    {
        if (2 == $this->translationEngine) {
            $ignoredNodesFormatter = $this->getIgnoredNodesFormatter();
            $ignoredNodes = $ignoredNodesFormatter->getIgnoredNodes();
            $sourceDom = \WGSimpleHtmlDom\str_get_html(
                $source,
                true,
                true,
                WG_DEFAULT_TARGET_CHARSET,
                false
            );
            $renderedMarkup = '';
            $preservedFragments = [];
            $rawTexts = null;
            if (false !== $sourceDom) {
                $preservedFragments = $this->findUnmergeableFragments($sourceDom, $ignoredNodes);
                $rawTexts = array_map(static function ($element) {
                    return $element->innertext();
                }, $sourceDom->find('script, style'));
                $renderedMarkup = $this->renderedMarkup($sourceDom);
                $sourceDom->clear();
            }

            $ignoredNodesFormatter
                ->setSource($source)
                ->setRenderedMarkup($renderedMarkup)
                ->setPreservedFragments($preservedFragments)
                ->handle();
            $source = $ignoredNodesFormatter->getSource();
        }

        $dom = \WGSimpleHtmlDom\str_get_html(
            $source,
            true,
            true,
            WG_DEFAULT_TARGET_CHARSET,
            false
        );

        if (false === $dom) {
            return $source;
        }

        if (isset($rawTexts)) {
            $this->rawTextOriginals = $this->pairRawTexts($dom, $rawTexts);
        }

        if (!empty($this->whiteList)) {
            foreach ($dom->find('body') as $item) {
                $item->setAttribute('wg-mode-whitelist', '');
            }
        }
        if (!empty($this->excludeBlocks)) {
            $excludeBlocks = new ExcludeBlocksFormatter($dom, $this->excludeBlocks, $this->whiteList, $this->translateInsideExclusionsBlocks);
            $dom = $excludeBlocks->getDom();
        }

        list($nodes, $regexes) = $this->checkers($dom, $source);

        return [
            'type' => SourceType::SOURCE_HTML,
            'source' => $source,
            'dom' => $dom,
            'nodes' => $nodes,
            'regexes' => $regexes,
        ];
    }

    /**
     * Engine 2 merges by escaping inline tags in the raw source, which cannot evaluate a CSS
     * selector. The source is parsed on a throwaway DOM to find the matching tags, and only their
     * raw markup is kept: re-serialising the DOM would change the bytes, hence the words sent.
     *
     * Matching on markup has two known limits, both falling back on the usual merge: identical
     * markup outside the selector context is kept apart too, and uppercase tag or attribute names
     * never match, since the DOM lowercases them.
     *
     * @param simple_html_dom    $sourceDom    throwaway DOM of the source, shared with renderedMarkup()
     * @param array<int, string> $ignoredNodes
     *
     * @return array<int, string>
     */
    protected function findUnmergeableFragments($sourceDom, array $ignoredNodes)
    {
        if (empty($this->mergedSelectorsRemove)) {
            return [];
        }

        $fragments = [];
        foreach ($this->mergedSelectorsRemove as $selector) {
            foreach ($sourceDom->find($selector) as $match) {
                $fragments = array_merge($fragments, $this->findIgnoredFragments($match, $ignoredNodes));
            }
        }

        return array_values(array_unique($fragments));
    }

    /**
     * Pairs the scripts and styles of the parsed DOM with their source content, in document
     * order. Escaping inline tags in the source never adds nor removes one: on a count mismatch
     * nothing is paired, and the record of escaped fragments applies as for any other node.
     *
     * @param simple_html_dom    $dom
     * @param array<int, string> $rawTexts
     *
     * @return \SplObjectStorage<simple_html_dom_node, string>
     */
    private function pairRawTexts($dom, array $rawTexts): \SplObjectStorage
    {
        /** @var \SplObjectStorage<simple_html_dom_node, string> $originals */
        $originals = new \SplObjectStorage();
        $elements = $dom->find('script, style');
        if (\count($elements) !== \count($rawTexts)) {
            return $originals;
        }

        foreach ($elements as $index => $element) {
            if ($element->innertext() !== $rawTexts[$index]) {
                $originals[$element] = $rawTexts[$index];
            }
        }

        return $originals;
    }

    /**
     * The source as a browser parses it into markup: script, style, comments and the content of
     * the tags it shows as text or never renders are emptied, and so are the attribute values
     * holding a "<". Empties the DOM it is given: call it last.
     *
     * @param simple_html_dom $sourceDom
     */
    private function renderedMarkup($sourceDom): string
    {
        $this->emptyInertContent($sourceDom->root);

        return $sourceDom->save();
    }

    /**
     * @param simple_html_dom_node $node
     */
    private function emptyInertContent($node): void
    {
        foreach ($node->nodes as $child) {
            if ('comment' === $child->tag) {
                $child->outertext = '';
                continue;
            }

            if (\in_array($child->tag, ['script', 'style', 'textarea', 'title', 'template', 'noscript', 'xmp', 'iframe', 'noembed', 'noframes', 'plaintext'], true)) {
                $child->innertext = '';
                continue;
            }

            foreach ($child->getAllAttributes() as $name => $value) {
                if (\is_string($value) && str_contains($value, '<')) {
                    $child->setAttribute($name, '');
                }
            }

            $this->emptyInertContent($child);
        }
    }

    /**
     * Walks the whole subtree: find('*') only returns the direct children in simplehtmldom.
     *
     * @param simple_html_dom_node $node
     * @param array<int, string>   $ignoredNodes
     *
     * @return array<int, string>
     */
    private function findIgnoredFragments($node, array $ignoredNodes): array
    {
        $fragments = \in_array($node->tag, $ignoredNodes, true) ? [$node->outertext()] : [];

        foreach ($node->nodes as $child) {
            $fragments = array_merge($fragments, $this->findIgnoredFragments($child, $ignoredNodes));
        }

        return $fragments;
    }

    /**
     * @param string             $jsonString
     * @param array<int, string> $extraKeys
     *
     * @phpstan-return JsonTree
     *
     * @throws InvalidWordTypeException
     */
    public function parseJSON($jsonString, $extraKeys = [])
    {
        $checker = new JsonChecker($this, $jsonString, $extraKeys);

        return $checker->handle();
    }

    /**
     * @param string      $text
     * @param string|null $regex
     *
     * @phpstan-return TextTree
     *
     * @throws InvalidWordTypeException
     */
    public function parseText($text, $regex = null)
    {
        $this->getWords()->addOne(new WordEntry($text, WordType::TEXT));

        return ['type' => SourceType::SOURCE_TEXT, 'source' => $regex, 'text' => $text];
    }

    /**
     * @param simple_html_dom $dom
     * @param string          $source
     *
     * @return array{array<int, NodeData>, array<int, array<string, mixed>>}
     *
     * @throws InvalidWordTypeException
     */
    protected function checkers($dom, $source)
    {
        $nodes = $this->getDomCheckerProvider()->handle($dom);
        $regexes = $this->getRegexCheckerProvider()->handle($source);

        return [$nodes, $regexes];
    }

    /**
     * @param string                            $source
     * @param HtmlTree|JsonTree|TextTree|string $tree
     * @param int                               $index
     *
     * @return string
     */
    public function formatters($source, TranslateEntry $translateEntry, $tree, &$index = 0)
    {
        if (empty($tree['type'])) {
            return $source;
        }
        if (SourceType::SOURCE_TEXT === $tree['type']) {
            $outputWord = $translateEntry->getOutputWords()[$index] ?? null;
            if (null !== $outputWord) {
                $source = str_replace($tree['text'], $outputWord->getWord(), $source);
            }
            ++$index;
        }
        if (SourceType::SOURCE_JSON === $tree['type']) {
            $formatter = new JsonFormatter($this, $source, $translateEntry);
            $formatter->handle($tree, $index);
            $source = $formatter->getSource();
        }
        if (SourceType::SOURCE_HTML === $tree['type']) {
            $formatter = new DomFormatter($this, $translateEntry);
            $formatter->handle($tree['nodes'], $index);
            $source = $tree['dom']->save();
            foreach ($tree['regexes'] as $regex) {
                if (empty($regex['source'])) {
                    continue;
                }
                $translatedRegex = $this->formatters($regex['source'], $translateEntry, $regex, $index);
                if (isset($regex['revert_callback']) && $regex['revert_callback']) {
                    $translatedRegex = \call_user_func($regex['revert_callback'], $translatedRegex);
                }

                if (SourceType::SOURCE_TEXT === $regex['type'] && $regex['source'] == $regex['text']) {
                    $source = preg_replace('#\b'.preg_quote($regex['source'], '#').'\b#', $translatedRegex, $source);
                } else {
                    $source = str_replace($regex['source_before_callback'], $translatedRegex, $source);
                }
            }
        }

        return $source;
    }

    /**
     * @param string $source
     *
     * @return string
     */
    public static function getSourceType($source)
    {
        if (Text::isJSON($source)) {
            return SourceType::SOURCE_JSON;
        }
        if (Text::isHTML($source)) {
            return SourceType::SOURCE_HTML;
        }

        return SourceType::SOURCE_TEXT;
    }
}
