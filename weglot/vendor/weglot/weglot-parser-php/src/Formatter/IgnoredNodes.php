<?php

namespace Weglot\Parser\Formatter;

class IgnoredNodes
{
    /**
     * @var string
     */
    protected $source;

    /**
     * @var array<int, string>
     */
    protected $ignoredNodes = [
        'strong', 'b',
        'em', 'i',
        'small', 'big',
        'sub', 'sup',
        'abbr',
        'acronym',
        'bdo',
        'cite',
        'kbd',
        'q',
    ];

    /**
     * @var array<int, string>
     */
    protected $preservedFragments = [];

    /**
     * The source with its inert content emptied: what a browser parses as markup.
     *
     * @var string
     */
    protected $renderedMarkup = '';

    /**
     * Escaped fragment => the markup it replaced, with the fragments nested in it already put back.
     *
     * @var array<string, string>
     */
    protected $replacements = [];

    /**
     * @param string $source
     */
    public function __construct($source = '')
    {
        $this->setSource($source);
    }

    /**
     * @param array<int, string> $ignoredNodes
     *
     * @return $this
     */
    public function setIgnoredNodes($ignoredNodes)
    {
        $this->ignoredNodes = $ignoredNodes;

        return $this;
    }

    /**
     * @return array<int, string>
     */
    public function getIgnoredNodes()
    {
        return $this->ignoredNodes;
    }

    /**
     * Raw markup of the tags that must never be escaped, nor the tags that enclose them.
     *
     * @param array<int, string> $preservedFragments
     *
     * @return $this
     */
    public function setPreservedFragments(array $preservedFragments)
    {
        $this->preservedFragments = $preservedFragments;

        return $this;
    }

    /**
     * @return array<int, string>
     */
    public function getPreservedFragments()
    {
        return $this->preservedFragments;
    }

    /**
     * The regex escapes inline tags wherever they are in the raw source, a script string or an
     * attribute value included: only a fragment found as is in this markup is recorded for
     * restore().
     *
     * @param string $renderedMarkup
     *
     * @return $this
     */
    public function setRenderedMarkup($renderedMarkup)
    {
        $this->renderedMarkup = $renderedMarkup;

        return $this;
    }

    /**
     * @param string $source
     *
     * @return $this
     */
    public function setSource($source)
    {
        $this->source = $source;

        return $this;
    }

    /**
     * @return string
     */
    public function getSource()
    {
        return $this->source;
    }

    /**
     * @param array<int|string, string> $matches
     */
    protected function replaceContent($matches): void
    {
        $escaped = $this->escape($matches);
        $markup = $this->restore($matches[0]);
        if (str_contains($this->renderedMarkup, $markup)) {
            $this->replacements[$escaped] = $markup;
        }

        $this->setSource(
            str_replace(
                $matches[0],
                $escaped,
                $this->getSource()
            )
        );
    }

    /**
     * @return array<string, string>
     */
    public function getReplacements(): array
    {
        return $this->replacements;
    }

    /**
     * Not done in setSource(): replaceContent() calls it for every escaped match.
     *
     * @param array<string, string> $replacements
     *
     * @return $this
     */
    public function setReplacements(array $replacements)
    {
        $this->replacements = $replacements;

        return $this;
    }

    /**
     * Puts back the inline tags this formatter escaped that the page renders as markup. Matching
     * is by text: entity text identical to one of them (a visitor's comment) becomes markup the
     * page already runs; any other entity stays escaped. One strtr() pass, longest
     * fragment first: it runs on every skipped node, which is nearly every node of a page with a
     * whitelist.
     *
     * @param string $text
     *
     * @return string
     */
    public function restore($text)
    {
        if ([] === $this->replacements || !str_contains($text, '&lt;')) {
            return $text;
        }

        return strtr($text, $this->replacements);
    }

    /**
     * @param array<int|string, string> $matches
     */
    protected function escape($matches): string
    {
        return '&lt;'.$matches['tag'].str_replace('>', '&gt;', str_replace('<', '&lt;', $matches['more'])).'&gt;'.$matches['content'].'&lt;/'.$matches['tag'].'&gt;';
    }

    public function handle(): void
    {
        $pattern = '#<(?<tag>'.implode('|', $this->ignoredNodes).')(?<more>\s.*?)?\>(?<content>[^>]*?)\<\/(?<tagclosed>'.implode('|', $this->ignoredNodes).')>#i';
        $matches = [];

        if (empty($this->preservedFragments)) {
            while (preg_match($pattern, $this->getSource(), $matches)) {
                $this->replaceContent($matches);
            }

            return;
        }

        // Same one-at-a-time escaping as above, so the other tags come out exactly as without
        // selectors. A preserved match is left in place and skipped: stop once only those remain.
        while (preg_match_all($pattern, $this->getSource(), $all, \PREG_SET_ORDER)) {
            $next = null;
            foreach ($all as $match) {
                if (!$this->containsPreservedFragment($match[0])) {
                    $next = $match;
                    break;
                }
            }

            if (null === $next) {
                return;
            }

            $this->replaceContent($next);
        }
    }

    /**
     * @param string $match
     */
    protected function containsPreservedFragment($match): bool
    {
        foreach ($this->preservedFragments as $fragment) {
            if (str_contains($match, $fragment)) {
                return true;
            }
        }

        return false;
    }
}
