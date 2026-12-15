<?php

namespace Weglot\Parser\Check;

use Weglot\Parser\Check\Dom\AbstractDomChecker;
use Weglot\Parser\Definitions\Enum\WordType;
use Weglot\Parser\Definitions\Exception\InvalidWordTypeException;
use Weglot\Parser\Definitions\WordEntry;
use Weglot\Parser\Parser;
use Weglot\Parser\Util\Text;
use WGSimpleHtmlDom\simple_html_dom;
use WGSimpleHtmlDom\simple_html_dom_node;

/**
 * @phpstan-type NodeData = array{
 *     node: simple_html_dom_node,
 *     class: class-string<AbstractDomChecker>,
 *     property: string,
 *     attributes?: array<string, mixed>,
 * }
 */
class DomCheckerProvider
{
    /**
     * @var array<int, string>
     */
    protected $inlineNodes = [
        'a', 'span',
        'strong', 'b',
        'em', 'i',
        'small', 'big',
        'sub', 'sup',
        'abbr',
        'acronym',
        'bdo',
        'cite',
        'kbd',
        'q', 'u', 'mark',
    ];

    public const DEFAULT_CHECKERS_NAMESPACE = '\\Weglot\\Parser\\Check\\Dom\\';

    /**
     * Checkers loaded on every provider, in the order they run (alphabetical, as the former directory scan).
     *
     * @var array<int, class-string<AbstractDomChecker>>
     */
    public const DEFAULT_CHECKERS = [
        Dom\Button::class,
        Dom\ExternalLinkHref::class,
        Dom\IframeSrc::class,
        Dom\ImageAlt::class,
        Dom\ImageDataSource::class,
        Dom\ImageSource::class,
        Dom\InputButtonDataValue::class,
        Dom\InputButtonOrderText::class,
        Dom\InputRadioOrderText::class,
        Dom\LinkDataContent::class,
        Dom\LinkDataHover::class,
        Dom\LinkDataText::class,
        Dom\LinkDataTitle::class,
        Dom\LinkDataTooltip::class,
        Dom\LinkDataValue::class,
        Dom\LinkHref::class,
        Dom\LinkTitle::class,
        Dom\MetaContent::class,
        Dom\MetaTitleContent::class,
        Dom\Placeholder::class,
        Dom\SpanTitle::class,
        Dom\TdDataTitle::class,
        Dom\Text::class,
    ];

    /**
     * @var Parser
     */
    protected $parser;

    /**
     * @var array<int, class-string<AbstractDomChecker>>
     */
    protected $checkers = [];

    /**
     * @var array<string, mixed>
     */
    protected $discoverCaching = [];

    /**
     * @var int
     */
    protected $translationEngine;

    /**
     * @var \SplObjectStorage<simple_html_dom_node, null>|null
     */
    protected $unmergeableNodes;

    /**
     * @param int $translationEngine
     */
    public function __construct(Parser $parser, $translationEngine)
    {
        $this->setParser($parser);
        $this->setTranslationEngine($translationEngine);
        $this->loadDefaultCheckers();
    }

    /**
     * @return $this
     */
    public function setParser(Parser $parser)
    {
        $this->parser = $parser;

        return $this;
    }

    /**
     * @return Parser
     */
    public function getParser()
    {
        return $this->parser;
    }

    /**
     * @param array<int, string> $inlineNodes
     *
     * @return $this
     */
    public function setInlineNodes($inlineNodes)
    {
        $this->inlineNodes = $inlineNodes;

        return $this;
    }

    /**
     * @return array<int, string>
     */
    public function getInlineNodes()
    {
        return $this->inlineNodes;
    }

    /**
     * @param string $node
     *
     * @return $this
     */
    public function addInlineNode($node)
    {
        $this->inlineNodes[] = $node;

        return $this;
    }

    /**
     * @param int $translationEngine
     *
     * @return $this
     */
    public function setTranslationEngine($translationEngine)
    {
        $this->translationEngine = $translationEngine;

        return $this;
    }

    /**
     * @return int
     */
    public function getTranslationEngine()
    {
        return $this->translationEngine;
    }

    /**
     * @param class-string<AbstractDomChecker> $checker
     *
     * @return $this
     */
    public function addChecker($checker)
    {
        $this->checkers[] = $checker;

        return $this;
    }

    /**
     * @param array<int, class-string<AbstractDomChecker>> $checkers
     *
     * @return $this
     */
    public function addCheckers(array $checkers)
    {
        $this->checkers = array_merge($this->checkers, $checkers);

        return $this;
    }

    /**
     * @param array<int, class-string<AbstractDomChecker>> $removeCheckers
     *
     * @return $this
     */
    public function removeCheckers(array $removeCheckers)
    {
        $this->checkers = array_diff($this->checkers, $removeCheckers);

        return $this;
    }

    /**
     * @return array<int, class-string<AbstractDomChecker>>
     */
    public function getCheckers()
    {
        $this->resetDiscoverCaching();

        return $this->checkers;
    }

    /**
     * @return $this
     */
    public function resetDiscoverCaching()
    {
        $this->discoverCaching = [];

        return $this;
    }

    /**
     * @param string $domToSearch
     *
     * @return array<simple_html_dom_node>
     */
    public function discoverCachingGet($domToSearch, simple_html_dom $dom)
    {
        if (!isset($this->discoverCaching[$domToSearch])) {
            $this->discoverCaching[$domToSearch] = $dom->find($domToSearch);
        }

        return $this->discoverCaching[$domToSearch];
    }

    protected function loadDefaultCheckers(): void
    {
        // Registered with a leading backslash, as when they were discovered from the directory:
        // DomFormatter and third-party removeCheckers() calls compare against that form.
        $this->addCheckers(array_map(static function (string $class): string {
            return '\\'.$class;
        }, self::DEFAULT_CHECKERS));
    }

    /**
     * @param mixed $checker
     *
     * @return bool
     */
    public function register($checker)
    {
        if ($checker instanceof AbstractDomChecker) {
            // Stored as a class-string, with the same leading backslash as the default checkers.
            $this->addChecker('\\'.\get_class($checker));

            return true;
        }

        return false;
    }

    /**
     * @param string $class
     *
     * @return list<int|string>
     */
    protected function getClassDetails($class)
    {
        $class = self::DEFAULT_CHECKERS_NAMESPACE.$class;

        return [
            $class,
            $class::DOM,
            $class::PROPERTY,
            $class::WORD_TYPE,
        ];
    }

    /**
     * @return array<int, NodeData>
     *
     * @throws InvalidWordTypeException
     */
    public function handle(simple_html_dom $dom)
    {
        $nodes = [];
        $checkers = $this->getCheckers();
        $this->unmergeableNodes = 3 == $this->getTranslationEngine() ? $this->findUnmergeableNodes($dom) : null;

        foreach ($checkers as $class) {
            list($selector, $property, $defaultWordType) = $class::toArray();

            $discoveringNodes = $this->discoverCachingGet($selector, $dom);

            if ($this->getTranslationEngine() <= 2) {
                $this->handleOldEngine($discoveringNodes, $nodes, $class, $property, $defaultWordType);
            }
            if (3 == $this->getTranslationEngine()) {
                for ($i = 0; $i < \count($discoveringNodes); ++$i) {
                    $node = $discoveringNodes[$i];
                    $instance = new $class($node, $property, $this);

                    if ($instance->handle()) {
                        $wordType = $defaultWordType;
                        $attributes = [];

                        if ('text' === $selector) {
                            if ('title' === $node->parent->tag) {
                                $wordType = WordType::TITLE;
                            }

                            $shift = 0;

                            while ($number = $this->numberOfTextNodeInParentAfterChild($node->parentNode(), $node)) {
                                $node = $node->parentNode();
                                $shift = $number - 1;
                                if ('root' === $node->tag) {
                                    break;
                                }
                            }

                            $node = $this->getMinimalNode($node);
                            $node = $this->removeAttributesFromChild($node, $attributes);

                            $i += $shift;
                        }

                        $this->getParser()->getWords()->addOne(new WordEntry($node->$property, $wordType));

                        $nodes[] = [
                            'node' => $node,
                            'class' => $class,
                            'property' => $property,
                            'attributes' => $attributes,
                        ];
                    }
                }
            }
        }

        $this->unmergeableNodes = null;
        // The cached nodes reference the whole DOM: kept until the next handle(), they pin the last parsed page in memory.
        $this->resetDiscoverCaching();

        return $nodes;
    }

    /**
     * @param array<int, simple_html_dom_node> $discoveringNodes
     * @param array<int, NodeData>             $nodes
     * @param class-string<AbstractDomChecker> $class
     * @param string                           $property
     * @param int                              $wordType
     *
     * @param-out array<int, NodeData> $nodes
     *
     * @throws InvalidWordTypeException
     */
    public function handleOldEngine($discoveringNodes, &$nodes, $class, $property, $wordType): void
    {
        foreach ($discoveringNodes as $node) {
            $instance = new $class($node, $property, $this);

            if ($instance->handle()) {
                $this->getParser()->getWords()->addOne(new WordEntry($node->$property, $wordType));

                $nodes[] = [
                    'node' => $node,
                    'class' => $class,
                    'property' => $property,
                ];
            } else {
                // The page's own entities (a visitor's comment) stay escaped: only the inline tags
                // the engine 2 merge escaped come back, and a script or a style gets its source back.
                $original = $this->getParser()->getRawTextOriginal($node);
                $node->$property = $original ?? $this->getParser()->getIgnoredNodesFormatter()->restore($node->$property);
            }
        }
    }

    /**
     * @param simple_html_dom_node|null $node
     * @param simple_html_dom_node|null $child
     * @param bool                      $countEmptyText
     *
     * @return int|false
     */
    public function numberOfTextNodeInParentAfterChild($node, $child = null, &$countEmptyText = false)
    {
        $count = 0;
        if ($this->isText($node)) {
            if (
                !$countEmptyText && '' != Text::fullTrim($node->innertext())
                && !is_numeric(Text::fullTrim($node->innertext()))
                && !preg_match('/^\d+%$/', Text::fullTrim($node->innertext()))
            ) {
                $countEmptyText = true;
            }

            if ($countEmptyText) {
                ++$count;
            }
        }

        if (\is_object($node)) {
            foreach ($node->nodes as $k => $n) {
                if ('comment' === $n->tag) {
                    unset($node->nodes[$k]);
                    continue;
                }

                if ($this->containsBlock($n) || $n->hasAttribute(Parser::ATTRIBUTE_NO_TRANSLATE)) {
                    return false;
                }

                if (null != $child && $n->outertext() == $child->outertext()) {
                    $child = null;
                }

                if (null == $child) {
                    $number = $this->numberOfTextNodeInParentAfterChild($n, null, $countEmptyText);
                    if (false === $number) {
                        return false;
                    }
                    $count += $number;
                }
            }
            $node->nodes = array_values($node->nodes);
        }

        return $count;
    }

    /**
     * @param simple_html_dom_node $node
     *
     * @return simple_html_dom_node
     */
    public function getMinimalNode($node)
    {
        if ($this->isText($node)) {
            return $node;
        }

        while (1 == \count($node->nodes)) {
            $node = $node->nodes[0];
        }

        $notEmptyChild = [];
        foreach ($node->nodes as $n) {
            if (!$this->hasOnlyEmptyChild($n)) {
                $notEmptyChild[] = $n;
            }
        }

        if (1 == \count($notEmptyChild)) {
            return $this->getMinimalNode($notEmptyChild[0]);
        }

        return $node;
    }

    /**
     * @param simple_html_dom_node $node
     * @param array<string, mixed> $attributes
     *
     * @return simple_html_dom_node
     */
    public function removeAttributesFromChild($node, &$attributes)
    {
        foreach ($node->children() as $child) {
            if ('comment' === $child->tag) {
                continue;
            }

            $k = \count($attributes) + 1;
            $attributes['wg-'.$k] = $child->getAllAttributes();
            $child->attr = [];
            $child->setAttribute('wg-'.$k, '');
            $this->removeAttributesFromChild($child, $attributes);
        }

        return $node;
    }

    /**
     * @param simple_html_dom_node $node
     *
     * @return bool
     */
    public function hasOnlyEmptyChild($node)
    {
        if ($this->isText($node)) {
            if ('' != Text::fullTrim($node->innertext())) {
                return false;
            }

            return true;
        }

        foreach ($node->nodes as $child) {
            if (!$this->hasOnlyEmptyChild($child)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param simple_html_dom_node $node
     *
     * @return bool
     */
    public function isInline($node)
    {
        return \in_array($node->tag, $this->getInlineNodes());
    }

    /**
     * @param simple_html_dom_node $node
     *
     * @return bool
     */
    public function isText($node)
    {
        return 'text' === $node->tag;
    }

    /**
     * @param simple_html_dom_node $node
     *
     * @return bool
     */
    public function isBlock($node)
    {
        if (null !== $this->unmergeableNodes && $this->unmergeableNodes->contains($node)) {
            return true;
        }

        return !$this->isInline($node) && !$this->isText($node) && !('br' === $node->tag);
    }

    /**
     * Seen as blocks, these nodes stop the merge in numberOfTextNodeInParentAfterChild(). Their
     * descendants are included because the JS engine tests closest(): nothing inside a matched
     * element is merged either.
     *
     * @return \SplObjectStorage<simple_html_dom_node, null>|null
     */
    protected function findUnmergeableNodes(simple_html_dom $dom)
    {
        $selectors = $this->getParser()->getMergedSelectorsRemove();

        if (empty($selectors)) {
            return null;
        }

        /** @var \SplObjectStorage<simple_html_dom_node, null> $nodes */
        $nodes = new \SplObjectStorage();
        foreach ($selectors as $selector) {
            foreach ($dom->find($selector) as $match) {
                $this->attachWithDescendants($match, $nodes);
            }
        }

        return $nodes;
    }

    /**
     * @param simple_html_dom_node                          $node
     * @param \SplObjectStorage<simple_html_dom_node, null> $nodes
     */
    private function attachWithDescendants($node, \SplObjectStorage $nodes): void
    {
        $nodes->attach($node);

        foreach ($node->nodes as $child) {
            $this->attachWithDescendants($child, $nodes);
        }
    }

    /**
     * @param simple_html_dom_node $node
     *
     * @return bool
     */
    public function containsBlock($node)
    {
        if ($this->isBlock($node)) {
            return true;
        }
        foreach ($node->nodes as $n) {
            if ($this->containsBlock($n)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param simple_html_dom_node $node
     *
     * @return bool
     */
    public function isInlineOrText($node)
    {
        return $this->isInline($node) || $this->isText($node);
    }

    /**
     * @param array<mixed> $array
     * @param mixed        $value
     * @param bool         $strict
     *
     * @return array<mixed>
     */
    public function unsetValue(array $array, $value, $strict = true)
    {
        if (($key = array_search($value, $array, $strict)) !== false) {
            unset($array[$key]);
        }

        return $array;
    }
}
