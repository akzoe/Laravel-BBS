<?php
if (!defined('MVP_INIT')) {
    http_response_code(403);
    exit('Access denied');
}


#
#
# Parsedown
# http://parsedown.org
#
# (c) Emanuil Rusev
# http://erusev.com
#
# For the full license information, view the LICENSE file that was distributed
# with this source code.
#
#

class Parsedown
{
    # ~

    const version = '1.8.0';

    # Bracket pairs for the line currently being tokenised by lineElements().
    # Built lazily in linear time so nested or unmatched '[' cannot make
    # inlineLink() recurse exponentially through PCRE.
    protected $inlineBracketText = null;
    protected $inlineBracketOpens = null;
    protected $inlineBracketCloses = array();
    protected $inlineBracketCursor = 0;

    # ~

    function text($text)
    {
        $Elements = $this->textElements($text);

        # convert to markup
        $markup = $this->elements($Elements);

        # trim line breaks
        $markup = trim($markup, "\n");

        return $markup;
    }

    protected function textElements($text)
    {
        # make sure no definitions are set
        $this->DefinitionData = array();

        # standardize line breaks
        $text = str_replace(array("\r\n", "\r"), "\n", $text);

        # remove surrounding line breaks
        $text = trim($text, "\n");

        # split text into lines
        $lines = explode("\n", $text);

        # iterate through lines to identify blocks
        return $this->linesElements($lines);
    }

    #
    # Setters
    #

    function setBreaksEnabled($breaksEnabled)
    {
        $this->breaksEnabled = $breaksEnabled;

        return $this;
    }

    protected $breaksEnabled;

    function setMarkupEscaped($markupEscaped)
    {
        $this->markupEscaped = $markupEscaped;

        return $this;
    }

    protected $markupEscaped;

    function setUrlsLinked($urlsLinked)
    {
        $this->urlsLinked = $urlsLinked;

        return $this;
    }

    protected $urlsLinked = true;

    function setSafeMode($safeMode)
    {
        $this->safeMode = (bool) $safeMode;

        return $this;
    }

    protected $safeMode;

    function setStrictMode($strictMode)
    {
        $this->strictMode = (bool) $strictMode;

        return $this;
    }

    protected $strictMode;

    protected $safeLinksWhitelist = array(
        'http://',
        'https://',
        'ftp://',
        'ftps://',
        'mailto:',
        'tel:',
        'data:image/png;base64,',
        'data:image/gif;base64,',
        'data:image/jpeg;base64,',
        'irc:',
        'ircs:',
        'git:',
        'ssh:',
        'news:',
        'steam:',
    );

    #
    # Lines
    #

    protected $BlockTypes = array(
        '#' => array('Header'),
        '*' => array('Rule', 'List'),
        '+' => array('List'),
        '-' => array('SetextHeader', 'Table', 'Rule', 'List'),
        '0' => array('List'),
        '1' => array('List'),
        '2' => array('List'),
        '3' => array('List'),
        '4' => array('List'),
        '5' => array('List'),
        '6' => array('List'),
        '7' => array('List'),
        '8' => array('List'),
        '9' => array('List'),
        ':' => array('Table'),
        '<' => array('Comment', 'Markup'),
        '=' => array('SetextHeader'),
        '>' => array('Quote'),
        '[' => array('Reference'),
        '_' => array('Rule'),
        '`' => array('FencedCode'),
        '|' => array('Table'),
        '~' => array('FencedCode'),
    );

    # ~

    protected $unmarkedBlockTypes = array(
        'Code',
    );

    #
    # Blocks
    #

    protected function lines(array $lines)
    {
        return $this->elements($this->linesElements($lines));
    }

    protected function linesElements(array $lines)
    {
        $Elements = array();
        $CurrentBlock = null;
        $runtimeFastPath = static::class === self::class
            and $this->safeMode === true
            and ! $this->breaksEnabled
            and ! $this->markupEscaped
            and ! $this->strictMode
            and $this->urlsLinked === true;

        if ($runtimeFastPath and count($lines) === 1 and isset($lines[0][63]))
        {
            $first = $lines[0][0] ?? '';
            $deepWrapperMarkup = null;

            if (
                $first === ' '
                or $first === '>'
                or $first === '*'
                or $first === '+'
                or $first === '-'
                or ($first >= '0' and $first <= '9')
            ) {
                $deepWrapperMarkup = $this->renderDeepSingleLineWrappers($lines[0]);
            }

            if ($deepWrapperMarkup !== null)
            {
                return array(
                    array(
                        'rawHtml' => $deepWrapperMarkup,
                        'allowRawHtmlInSafeMode' => true,
                        'autobreak' => true,
                    ),
                );
            }
        }
        elseif ($runtimeFastPath and count($lines) > 1)
        {
            $first = $lines[0][0] ?? '';
            $deepQuoteMarkup = $first === '>'
                ? $this->renderDeepCommonQuoteLines($lines)
                : null;

            if ($deepQuoteMarkup !== null)
            {
                return array(
                    array(
                        'rawHtml' => $deepQuoteMarkup,
                        'allowRawHtmlInSafeMode' => true,
                        'autobreak' => true,
                    ),
                );
            }

            $deepListMarkup = (
                count($lines) >= 64
                and (
                    $first === '*'
                    or $first === '+'
                    or $first === '-'
                    or ($first >= '0' and $first <= '9')
                )
            )
                ? $this->renderDeepIndentedListChains($lines)
                : null;

            if ($deepListMarkup !== null)
            {
                return array(
                    array(
                        'rawHtml' => $deepListMarkup,
                        'allowRawHtmlInSafeMode' => true,
                        'autobreak' => true,
                    ),
                );
            }
        }

        foreach ($lines as $line)
        {
            if (chop($line) === '')
            {
                if (isset($CurrentBlock))
                {
                    $CurrentBlock['interrupted'] = (isset($CurrentBlock['interrupted'])
                        ? $CurrentBlock['interrupted'] + 1 : 1
                    );
                }

                continue;
            }

            if (($tab = strpos($line, "\t")) !== false)
            {
                $source = $line;
                $line = '';
                $offset = 0;

                do
                {
                    # Each tab ends on a multiple of four, so only this segment sets the padding.
                    $segment = substr($source, $offset, $tab - $offset);
                    $line .= $segment;
                    $line .= str_repeat(' ', 4 - mb_strlen($segment, 'utf-8') % 4);
                    $offset = $tab + 1;
                }
                while (($tab = strpos($source, "\t", $offset)) !== false);

                unset($segment);
                $line .= substr($source, $offset);
            }

            $indent = strspn($line, ' ');

            $text = $indent > 0 ? substr($line, $indent) : $line;

            # ~

            $Line = array('body' => $line, 'indent' => $indent, 'text' => $text);

            # ~

            if (isset($CurrentBlock['continuable']))
            {
                # The exact base parser in safe mode can update growing blocks
                # in place instead of copying them through the protected API.
                static $fastContinuations = array(
                    'Code' => 'continueCodeBlock',
                    'Comment' => 'continueCommentBlock',
                    'FencedCode' => 'continueFencedCodeBlock',
                    'List' => 'continueListBlock',
                    'Quote' => 'continueQuoteBlock',
                    'Markup' => 'continueMarkupBlock',
                    'Table' => 'continueTableBlock',
                );

                $type = $CurrentBlock['type'];
                $useFastContinuation = $runtimeFastPath and isset($fastContinuations[$type]);

                if ($useFastContinuation)
                {
                    if ($this->{$fastContinuations[$type]}($Line, $CurrentBlock))
                    {
                        continue;
                    }

                    $Block = null;
                }
                else
                {
                    $methodName = 'block' . $type . 'Continue';
                    $Block = $this->$methodName($Line, $CurrentBlock);

                    if (isset($Block))
                    {
                        $CurrentBlock = $Block;

                        continue;
                    }
                }

                if ($this->isBlockCompletable($type))
                {
                    $methodName = 'block' . $type . 'Complete';
                    $CurrentBlock = $this->$methodName($CurrentBlock);
                }
            }

            # ~

            $marker = $text[0];

            # ~

            $blockTypes = $this->unmarkedBlockTypes;

            if (isset($this->BlockTypes[$marker]))
            {
                foreach ($this->BlockTypes[$marker] as $blockType)
                {
                    $blockTypes []= $blockType;
                }
            }

            #
            # ~

            foreach ($blockTypes as $blockType)
            {
                $Block = $this->{"block$blockType"}($Line, $CurrentBlock);

                if (isset($Block))
                {
                    $Block['type'] = $blockType;

                    if ( ! isset($Block['identified']))
                    {
                        if (isset($CurrentBlock))
                        {
                            $Elements[] = $this->extractElement($CurrentBlock);
                        }

                        $Block['identified'] = true;
                    }

                    if ($this->isBlockContinuable($blockType))
                    {
                        $Block['continuable'] = true;
                    }

                    $CurrentBlock = $Block;

                    continue 2;
                }
            }

            # ~

            if (isset($CurrentBlock) and $CurrentBlock['type'] === 'Paragraph')
            {
                # Equivalent to paragraphContinue() without copying the
                # paragraph's growing argument string.
                if ($runtimeFastPath and ! isset($CurrentBlock['interrupted']))
                {
                    $CurrentBlock['element']['handler']['argument'] .= "\n".$Line['text'];
                    continue;
                }

                $Block = $this->paragraphContinue($Line, $CurrentBlock);
            }

            if (isset($Block))
            {
                $CurrentBlock = $Block;
            }
            else
            {
                if (isset($CurrentBlock))
                {
                    $Elements[] = $this->extractElement($CurrentBlock);
                }

                $CurrentBlock = $this->paragraph($Line);

                $CurrentBlock['identified'] = true;
            }
        }

        # ~

        if (isset($CurrentBlock['continuable']) and $this->isBlockCompletable($CurrentBlock['type']))
        {
            $methodName = 'block' . $CurrentBlock['type'] . 'Complete';
            $CurrentBlock = $this->$methodName($CurrentBlock);
        }

        # ~

        if (isset($CurrentBlock))
        {
            $Elements[] = $this->extractElement($CurrentBlock);
        }

        # ~

        return $Elements;
    }

    private function renderDeepSingleLineWrappers($line)
    {
        # Ordinary posts rarely exceed a handful of nested quote/list markers.
        # Keep their original block-building path untouched.
        $minimumDepth = 64;
        $wrappers = array();

        # Tabs and control line endings change indentation in linesElements().
        # Leave those rare cases to the general parser.
        if ($line === '' or strpbrk($line, "\t\r\n\0\x0B") !== false)
        {
            return;
        }

        $length = strlen($line);
        $end = $length - 1;

        while ($end >= 0 and $line[$end] === ' ')
        {
            --$end;
        }

        $lastNonSpace = $end >= 0 ? $line[$end] : '';
        $offset = 0;
        $syntheticSpaces = 0;

        while (true)
        {
            if ($syntheticSpaces >= 4 or strspn($line, ' ', $offset) === $length - $offset)
            {
                break;
            }

            $indent = strspn($line, ' ', $offset);

            # An indented code block is tried before marked blocks.
            if ($indent >= 4)
            {
                break;
            }

            $textOffset = $offset + $indent;
            $marker = $line[$textOffset];

            if ($marker === '>')
            {
                $offset = $textOffset + 1;

                if ($offset < $length and $line[$offset] === ' ')
                {
                    ++$offset;
                }

                $wrappers[] = array('quote');

                continue;
            }

            $listType = null;
            $digits = '';

            if ($marker === '*' or $marker === '+' or $marker === '-')
            {
                # Rule precedes List for '*' and '-'. A line made only from
                # that marker and spaces is one rule, not nested empty lists.
                if (
                    ($marker === '*' or $marker === '-')
                    and $lastNonSpace === $marker
                    and substr_count($line, $marker, $textOffset) >= 3
                    and strspn($line, ' ' . $marker, $textOffset) === $length - $textOffset
                ) {
                    break;
                }

                if ($textOffset + 1 < $length and $line[$textOffset + 1] !== ' ')
                {
                    break;
                }

                $markerWidth = 1;
                $spaces = $textOffset + 1 < $length
                    ? strspn($line, ' ', $textOffset + 1)
                    : 0;
                $listType = 'ul';
            }
            elseif ($marker >= '0' and $marker <= '9')
            {
                $digitCount = strspn($line, '0123456789', $textOffset);

                if ($digitCount > 9)
                {
                    break;
                }

                $digits = substr($line, $textOffset, $digitCount);
                $markerPos = $textOffset + $digitCount;
                $markerSymbol = $line[$markerPos] ?? '';

                if ($markerSymbol !== '.' and $markerSymbol !== ')')
                {
                    break;
                }

                $markerWidth = $digitCount + 1;
                $spaces = strspn($line, ' ', $markerPos + 1);

                if ($spaces === 0 and $markerPos + 1 < $length)
                {
                    break;
                }

                $listType = 'ol';
            }
            else
            {
                break;
            }

            # blockList turns five or more post-marker spaces into one marker
            # space plus indentation for the item body.
            if ($spaces >= 5)
            {
                $syntheticSpaces = $spaces - 1;
            }

            if ($listType === 'ol')
            {
                $start = ltrim($digits, '0');
                $start = $start === '' ? '0' : $start;
                $wrappers[] = array('ol', $start);
            }
            else
            {
                $wrappers[] = array('ul');
            }

            $offset = $textOffset + $markerWidth + $spaces;
        }

        $depth = count($wrappers);

        if ($depth < $minimumDepth)
        {
            return;
        }

        $current = ($syntheticSpaces > 0
                ? str_repeat(' ', $syntheticSpaces)
                : '')
            . substr($line, $offset);
        $last = $wrappers[$depth - 1];
        $lastIsQuote = $last[0] === 'quote';
        $leafLines = ($lastIsQuote or ! empty($current))
            ? array($current)
            : array();
        $Elements = $this->linesElements($leafLines);

        if (
            ! $lastIsQuote
            and ! in_array('', $leafLines)
            and isset($Elements[0]['name'])
            and $Elements[0]['name'] === 'p'
        ) {
            unset($Elements[0]['name']);
        }

        $markup = array();

        for ($index = 0; $index < $depth - 1; ++$index)
        {
            $wrapper = $wrappers[$index];

            if ($wrapper[0] === 'quote')
            {
                $markup[] = "<blockquote>\n";
                continue;
            }

            $markup[] = $this->deepListOpenTag($wrapper) . "\n<li>\n";
        }

        if ($lastIsQuote)
        {
            $markup[] = '<blockquote>';
        }
        else
        {
            $markup[] = $this->deepListOpenTag($last) . "\n<li>";
        }

        $markup[] = $this->elements($Elements);

        if ($lastIsQuote)
        {
            $markup[] = '</blockquote>';
        }
        else
        {
            $markup[] = '</li>' . "\n</" . $last[0] . '>';
        }

        for ($index = $depth - 2; $index >= 0; --$index)
        {
            $wrapper = $wrappers[$index];

            if ($wrapper[0] === 'quote')
            {
                $markup[] = "\n</blockquote>";
                continue;
            }

            $markup[] = "\n</li>\n</" . $wrapper[0] . '>';
        }

        return implode('', $markup);
    }

    private function deepListOpenTag(array $wrapper)
    {
        if ($wrapper[0] === 'ul')
        {
            return '<ul>';
        }

        if ($wrapper[1] === '1')
        {
            return '<ol>';
        }

        return '<ol start="' . $wrapper[1] . '">';
    }

    private function renderDeepCommonQuoteLines(array $lines)
    {
        $first = $lines[0];

        if ($first === '' or $first[0] !== '>')
        {
            return;
        }

        $minimumDepth = 64;
        $commonDepth = PHP_INT_MAX;
        $lineDepths = array();

        foreach ($lines as $line)
        {
            # Keep tabs, blank lines and indented lines on the general parser.
            if (
                $line === ''
                or $line[0] === ' '
                or strpbrk($line, "\t\r\n\0\x0B") !== false
            ) {
                return;
            }

            if ($line[0] !== '>')
            {
                # A non-quote line continues an open quote lazily and remains
                # unchanged at every nested quote level.
                $lineDepths[] = null;

                continue;
            }

            $offset = 0;
            $length = strlen($line);
            $depth = 0;

            while ($offset < $length and $line[$offset] === '>')
            {
                ++$offset;
                ++$depth;

                if ($offset < $length and $line[$offset] === ' ')
                {
                    ++$offset;
                }
            }

            if ($depth < $minimumDepth)
            {
                return;
            }

            if ($depth < $commonDepth)
            {
                $commonDepth = $depth;
            }

            $lineDepths[] = $depth;
        }

        $remaining = array();

        foreach ($lines as $index => $line)
        {
            if ($lineDepths[$index] === null)
            {
                $remaining[] = $line;

                continue;
            }

            $offset = 0;

            for ($depth = 0; $depth < $commonDepth; ++$depth)
            {
                ++$offset;

                if (isset($line[$offset]) and $line[$offset] === ' ')
                {
                    ++$offset;
                }
            }

            $remaining[] = substr($line, $offset);
        }

        $Elements = $this->linesElements($remaining);
        $markup = array();

        for ($depth = 1; $depth < $commonDepth; ++$depth)
        {
            $markup[] = "<blockquote>\n";
        }

        $markup[] = '<blockquote>';
        $markup[] = $this->elements($Elements);
        $markup[] = '</blockquote>';

        for ($depth = 1; $depth < $commonDepth; ++$depth)
        {
            $markup[] = "\n</blockquote>";
        }

        return implode('', $markup);
    }

    private function renderDeepIndentedListChains(array $lines)
    {
        $minimumDepth = 64;
        $lineCount = count($lines);

        if ($lineCount < $minimumDepth)
        {
            return;
        }

        $wrappers = array();
        $contents = array();
        $expectedIndent = 0;

        foreach ($lines as $line)
        {
            if (
                $line === ''
                or strpbrk($line, "\t\r\n\0\x0B") !== false
            ) {
                return;
            }

            if (strspn($line, ' ') !== $expectedIndent)
            {
                return;
            }

            $text = substr($line, $expectedIndent);

            if ($text === '')
            {
                return;
            }

            $marker = $text[0];
            $digits = '';

            if ($marker === '*' or $marker === '+' or $marker === '-')
            {
                if ( ! isset($text[1]) or $text[1] !== ' ')
                {
                    return;
                }

                $symbolWidth = 1;
                $type = 'ul';
            }
            elseif ($marker >= '0' and $marker <= '9')
            {
                $digits = substr($text, 0, strspn($text, '0123456789'));

                if (strlen($digits) > 9)
                {
                    return;
                }

                $markerPos = strlen($digits);
                $markerSymbol = $text[$markerPos] ?? '';

                if ($markerSymbol !== '.' and $markerSymbol !== ')')
                {
                    return;
                }

                $symbolWidth = $markerPos + 1;
                $type = 'ol';
            }
            else
            {
                return;
            }

            $spaces = strspn($text, ' ', $symbolWidth);

            # Five or more spaces trigger blockList's indented-content
            # adjustment, which makes this a code block instead of a chain.
            if ($spaces === 0 or $spaces >= 5)
            {
                return;
            }

            $markerWidth = $symbolWidth + $spaces;
            $content = substr($text, $markerWidth);

            # Every level's first line must be a plain paragraph. Keeping the
            # scope this narrow preserves every block-dispatch interaction.
            if (
                $content === ''
                or $content[0] === ' '
                or isset($this->BlockTypes[$content[0]])
            ) {
                return;
            }

            $expectedIndent += $markerWidth;

            if ($type === 'ol')
            {
                $start = ltrim($digits, '0');
                $start = $start === '' ? '0' : $start;

                # blockList refuses a non-1 ordered list when it would
                # interrupt an open paragraph. Every level below the root
                # follows that paragraph, so only the root may set a start.
                if ($wrappers and $start !== '1')
                {
                    return;
                }

                $wrappers[] = array('ol', $start);
            }
            else
            {
                $wrappers[] = array('ul');
            }

            $contents[] = $content;
        }

        $markup = array();
        $last = $lineCount - 1;

        for ($index = 0; $index < $last; ++$index)
        {
            $markup[] = $this->deepListOpenTag($wrappers[$index])
                . "\n<li>" . $this->line($contents[$index]);
        }

        $markup[] = $this->deepListOpenTag($wrappers[$last])
            . "\n<li>" . $this->line($contents[$last])
            . '</li>' . "\n</" . $wrappers[$last][0] . '>';

        for ($index = $last - 1; $index >= 0; --$index)
        {
            $markup[] = "\n</li>\n</" . $wrappers[$index][0] . '>';
        }

        return implode('', $markup);
    }

    protected function extractElement(array $Component)
    {
        if ( ! isset($Component['element']))
        {
            if (isset($Component['markup']))
            {
                $Component['element'] = array('rawHtml' => $Component['markup']);
            }
            elseif (isset($Component['hidden']))
            {
                $Component['element'] = array();
            }
        }

        return $Component['element'];
    }

    protected function isBlockContinuable($Type)
    {
        return method_exists($this, 'block' . $Type . 'Continue');
    }

    protected function isBlockCompletable($Type)
    {
        return method_exists($this, 'block' . $Type . 'Complete');
    }

    #
    # Code

    protected function blockCode($Line, $Block = null)
    {
        if (isset($Block) and $Block['type'] === 'Paragraph' and ! isset($Block['interrupted']))
        {
            return;
        }

        if ($Line['indent'] >= 4)
        {
            $text = substr($Line['body'], 4);

            $Block = array(
                'element' => array(
                    'name' => 'pre',
                    'element' => array(
                        'name' => 'code',
                        'text' => $text,
                    ),
                ),
            );

            return $Block;
        }
    }

    protected function blockCodeContinue($Line, $Block)
    {
        return $this->continueCodeBlock($Line, $Block) ? $Block : null;
    }

    private function continueCodeBlock($Line, &$Block)
    {
        if ($Line['indent'] < 4)
        {
            return false;
        }

        if (isset($Block['interrupted']))
        {
            $Block['element']['element']['text'] .= str_repeat("\n", $Block['interrupted']);

            unset($Block['interrupted']);
        }

        $Block['element']['element']['text'] .= "\n";

        $text = substr($Line['body'], 4);

        $Block['element']['element']['text'] .= $text;

        return true;
    }

    protected function blockCodeComplete($Block)
    {
        return $Block;
    }

    #
    # Comment

    protected function blockComment($Line)
    {
        if ($this->markupEscaped or $this->safeMode)
        {
            return;
        }

        if (strpos($Line['text'], '<!--') === 0)
        {
            $Block = array(
                'element' => array(
                    'rawHtml' => $Line['body'],
                    'autobreak' => true,
                ),
            );

            if (strpos($Line['text'], '-->') !== false)
            {
                $Block['closed'] = true;
            }

            return $Block;
        }
    }

    protected function blockCommentContinue($Line, array $Block)
    {
        return $this->continueCommentBlock($Line, $Block) ? $Block : null;
    }

    private function continueCommentBlock($Line, array &$Block)
    {
        if (isset($Block['closed']))
        {
            return false;
        }

        $Block['element']['rawHtml'] .= "\n" . $Line['body'];

        if (strpos($Line['text'], '-->') !== false)
        {
            $Block['closed'] = true;
        }

        return true;
    }

    #
    # Fenced Code

    protected function blockFencedCode($Line)
    {
        $marker = $Line['text'][0];

        $openerLength = strspn($Line['text'], $marker);

        if ($openerLength < 3)
        {
            return;
        }

        $infostring = trim(substr($Line['text'], $openerLength), "\t ");

        if (strpos($infostring, '`') !== false)
        {
            return;
        }

        $Element = array(
            'name' => 'code',
            'text' => '',
        );

        if ($infostring !== '')
        {
            /**
             * https://www.w3.org/TR/2011/WD-html5-20110525/elements.html#classes
             * Every HTML element may have a class attribute specified.
             * The attribute, if specified, must have a value that is a set
             * of space-separated tokens representing the various classes
             * that the element belongs to.
             * [...]
             * The space characters, for the purposes of this specification,
             * are U+0020 SPACE, U+0009 CHARACTER TABULATION (tab),
             * U+000A LINE FEED (LF), U+000C FORM FEED (FF), and
             * U+000D CARRIAGE RETURN (CR).
             */
            $language = substr($infostring, 0, strcspn($infostring, " \t\n\f\r"));

            $Element['attributes'] = array('class' => "language-$language");
        }

        $Block = array(
            'char' => $marker,
            'openerLength' => $openerLength,
            'element' => array(
                'name' => 'pre',
                'element' => $Element,
            ),
        );

        return $Block;
    }

    protected function blockFencedCodeContinue($Line, $Block)
    {
        return $this->continueFencedCodeBlock($Line, $Block) ? $Block : null;
    }

    private function continueFencedCodeBlock($Line, array &$Block)
    {
        if (isset($Block['complete']))
        {
            return false;
        }

        if (isset($Block['interrupted']))
        {
            $Block['element']['element']['text'] .= str_repeat("\n", $Block['interrupted']);

            unset($Block['interrupted']);
        }

        if (($len = strspn($Line['text'], $Block['char'])) >= $Block['openerLength']
            and chop(substr($Line['text'], $len), ' ') === ''
        ) {
            $Block['element']['element']['text'] = substr($Block['element']['element']['text'], 1);

            $Block['complete'] = true;

            return true;
        }

        $Block['element']['element']['text'] .= "\n" . $Line['body'];

        return true;
    }

    protected function blockFencedCodeComplete($Block)
    {
        return $Block;
    }

    #
    # Header

    protected function blockHeader($Line)
    {
        $level = strspn($Line['text'], '#');

        if ($level > 6)
        {
            return;
        }

        $text = trim($Line['text'], '#');

        if ($this->strictMode and isset($text[0]) and $text[0] !== ' ')
        {
            return;
        }

        $text = trim($text, ' ');

        $Block = array(
            'element' => array(
                'name' => 'h' . $level,
                'handler' => array(
                    'function' => 'lineElements',
                    'argument' => $text,
                    'destination' => 'elements',
                )
            ),
        );

        return $Block;
    }

    #
    # List

    protected function blockList($Line, ?array $CurrentBlock = null)
    {
        list($name, $pattern) = $Line['text'][0] <= '-' ? array('ul', '[*+-]') : array('ol', '[0-9]{1,9}+[.\)]');

        if (preg_match('/^('.$pattern.'([ ]++|$))(.*+)/', $Line['text'], $matches))
        {
            $contentIndent = strlen($matches[2]);

            if ($contentIndent >= 5)
            {
                $contentIndent -= 1;
                $matches[1] = substr($matches[1], 0, -$contentIndent);
                $matches[3] = str_repeat(' ', $contentIndent) . $matches[3];
            }
            elseif ($contentIndent === 0)
            {
                $matches[1] .= ' ';
            }

            $markerWithoutWhitespace = strstr($matches[1], ' ', true);

            $Block = array(
                'indent' => $Line['indent'],
                'pattern' => $pattern,
                'data' => array(
                    'type' => $name,
                    'marker' => $matches[1],
                    'markerType' => ($name === 'ul' ? $markerWithoutWhitespace : substr($markerWithoutWhitespace, -1)),
                ),
                'element' => array(
                    'name' => $name,
                    'elements' => array(),
                ),
            );
            $Block['data']['markerTypeRegex'] = preg_quote($Block['data']['markerType'], '/');

            if ($name === 'ol')
            {
                $listStart = ltrim(strstr($matches[1], $Block['data']['markerType'], true), '0') ?: '0';

                if ($listStart !== '1')
                {
                    if (
                        isset($CurrentBlock)
                        and $CurrentBlock['type'] === 'Paragraph'
                        and ! isset($CurrentBlock['interrupted'])
                    ) {
                        return;
                    }

                    $Block['element']['attributes'] = array('start' => $listStart);
                }
            }

            $Block['li'] = array(
                'name' => 'li',
                'handler' => array(
                    'function' => 'li',
                    'argument' => !empty($matches[3]) ? array($matches[3]) : array(),
                    'destination' => 'elements'
                )
            );

            $Block['element']['elements'] []= & $Block['li'];

            return $Block;
        }
    }

    protected function blockListContinue($Line, array $Block)
    {
        return $this->continueListBlock($Line, $Block) ? $Block : null;
    }

    private function continueListBlock($Line, array &$Block)
    {
        if (isset($Block['interrupted']) and empty($Block['li']['handler']['argument']))
        {
            return false;
        }

        $requiredIndent = ($Block['indent'] + strlen($Block['data']['marker']));

        if ($Line['indent'] < $requiredIndent
            and (
                (
                    $Block['data']['type'] === 'ol'
                    and preg_match('/^[0-9]++'.$Block['data']['markerTypeRegex'].'(?:[ ]++(.*)|$)/', $Line['text'], $matches)
                ) or (
                    $Block['data']['type'] === 'ul'
                    and preg_match('/^'.$Block['data']['markerTypeRegex'].'(?:[ ]++(.*)|$)/', $Line['text'], $matches)
                )
            )
        ) {
            if (isset($Block['interrupted']))
            {
                $Block['li']['handler']['argument'] []= '';

                $Block['loose'] = true;

                unset($Block['interrupted']);
            }

            unset($Block['li']);

            $text = isset($matches[1]) ? $matches[1] : '';

            $Block['indent'] = $Line['indent'];

            $Block['li'] = array(
                'name' => 'li',
                'handler' => array(
                    'function' => 'li',
                    'argument' => array($text),
                    'destination' => 'elements'
                )
            );

            $Block['element']['elements'] []= & $Block['li'];

            return true;
        }
        elseif ($Line['indent'] < $requiredIndent and $this->blockList($Line))
        {
            return false;
        }

        if ($Line['text'][0] === '[' and $this->blockReference($Line))
        {
            return true;
        }

        if ($Line['indent'] >= $requiredIndent)
        {
            if (isset($Block['interrupted']))
            {
                $Block['li']['handler']['argument'] []= '';

                $Block['loose'] = true;

                unset($Block['interrupted']);
            }

            $text = substr($Line['body'], $requiredIndent);

            $Block['li']['handler']['argument'] []= $text;

            return true;
        }

        if ( ! isset($Block['interrupted']))
        {
            $text = preg_replace('/^[ ]{0,'.$requiredIndent.'}+/', '', $Line['body']);

            $Block['li']['handler']['argument'] []= $text;

            return true;
        }

        return false;
    }

    protected function blockListComplete(array $Block)
    {
        if (isset($Block['loose']))
        {
            foreach ($Block['element']['elements'] as &$li)
            {
                if (end($li['handler']['argument']) !== '')
                {
                    $li['handler']['argument'] []= '';
                }
            }
        }

        return $Block;
    }

    #
    # Quote

    protected function blockQuote($Line)
    {
        if (preg_match('/^>[ ]?+(.*+)/', $Line['text'], $matches))
        {
            $Block = array(
                'element' => array(
                    'name' => 'blockquote',
                    'handler' => array(
                        'function' => 'linesElements',
                        'argument' => (array) $matches[1],
                        'destination' => 'elements',
                    )
                ),
            );

            return $Block;
        }
    }

    protected function blockQuoteContinue($Line, array $Block)
    {
        return $this->continueQuoteBlock($Line, $Block) ? $Block : null;
    }

    private function continueQuoteBlock($Line, array &$Block)
    {
        if (isset($Block['interrupted']))
        {
            return false;
        }

        if ($Line['text'][0] === '>' and preg_match('/^>[ ]?+(.*+)/', $Line['text'], $matches))
        {
            $Block['element']['handler']['argument'] []= $matches[1];

            return true;
        }

        if ( ! isset($Block['interrupted']))
        {
            $Block['element']['handler']['argument'] []= $Line['text'];

            return true;
        }

        return false;
    }

    #
    # Rule

    protected function blockRule($Line)
    {
        $marker = $Line['text'][0];

        if (substr_count($Line['text'], $marker) >= 3 and chop($Line['text'], " $marker") === '')
        {
            $Block = array(
                'element' => array(
                    'name' => 'hr',
                ),
            );

            return $Block;
        }
    }

    #
    # Setext

    protected function blockSetextHeader($Line, ?array $Block = null)
    {
        if ( ! isset($Block) or $Block['type'] !== 'Paragraph' or isset($Block['interrupted']))
        {
            return;
        }

        if ($Line['indent'] < 4 and chop(chop($Line['text'], ' '), $Line['text'][0]) === '')
        {
            $Block['element']['name'] = $Line['text'][0] === '=' ? 'h1' : 'h2';

            return $Block;
        }
    }

    #
    # Markup

    protected function blockMarkup($Line)
    {
        if ($this->markupEscaped or $this->safeMode)
        {
            return;
        }

        if (preg_match('/^<[\/]?+(\w*)(?:[ ]*+'.$this->regexHtmlAttribute.')*+[ ]*+(\/)?>/', $Line['text'], $matches))
        {
            $element = strtolower($matches[1]);

            if (in_array($element, $this->textLevelElements))
            {
                return;
            }

            $Block = array(
                'name' => $matches[1],
                'element' => array(
                    'rawHtml' => $Line['text'],
                    'autobreak' => true,
                ),
            );

            return $Block;
        }
    }

    protected function blockMarkupContinue($Line, array $Block)
    {
        return $this->continueMarkupBlock($Line, $Block) ? $Block : null;
    }

    private function continueMarkupBlock($Line, array &$Block)
    {
        if (isset($Block['closed']) or isset($Block['interrupted']))
        {
            return false;
        }

        $Block['element']['rawHtml'] .= "\n" . $Line['body'];

        return true;
    }

    #
    # Reference

    protected function blockReference($Line)
    {
        if (strpos($Line['text'], ']') !== false
            and preg_match('/^\[(.+?)\]:[ ]*+<?(\S+?)>?(?:[ ]+["\'(](.+)["\')])?[ ]*+$/', $Line['text'], $matches)
        ) {
            $id = strtolower($matches[1]);

            $Data = array(
                'url' => $matches[2],
                'title' => isset($matches[3]) ? $matches[3] : null,
            );

            $this->DefinitionData['Reference'][$id] = $Data;

            $Block = array(
                'element' => array(),
            );

            return $Block;
        }
    }

    #
    # Table

    protected function blockTable($Line, ?array $Block = null)
    {
        if ( ! isset($Block) or $Block['type'] !== 'Paragraph' or isset($Block['interrupted']))
        {
            return;
        }

        if (
            strpos($Block['element']['handler']['argument'], '|') === false
            and strpos($Line['text'], '|') === false
            and strpos($Line['text'], ':') === false
            or strpos($Block['element']['handler']['argument'], "\n") !== false
        ) {
            return;
        }

        if (chop($Line['text'], ' -:|') !== '')
        {
            return;
        }

        $alignments = array();

        $divider = $Line['text'];

        $divider = trim($divider);
        $divider = trim($divider, '|');

        $dividerCells = explode('|', $divider);

        foreach ($dividerCells as $dividerCell)
        {
            $dividerCell = trim($dividerCell);

            if ($dividerCell === '')
            {
                return;
            }

            $alignment = null;

            if ($dividerCell[0] === ':')
            {
                $alignment = 'left';
            }

            if (substr($dividerCell, - 1) === ':')
            {
                $alignment = $alignment === 'left' ? 'center' : 'right';
            }

            $alignments []= $alignment;
        }

        # ~

        $HeaderElements = array();

        $header = $Block['element']['handler']['argument'];

        $header = trim($header);
        $header = trim($header, '|');

        $headerCells = explode('|', $header);

        if (count($headerCells) !== count($alignments))
        {
            return;
        }

        foreach ($headerCells as $index => $headerCell)
        {
            $headerCell = trim($headerCell);

            $HeaderElement = array(
                'name' => 'th',
                'handler' => array(
                    'function' => 'lineElements',
                    'argument' => $headerCell,
                    'destination' => 'elements',
                )
            );

            if (isset($alignments[$index]))
            {
                $alignment = $alignments[$index];

                $HeaderElement['attributes'] = array(
                    'style' => "text-align: $alignment;",
                );
            }

            $HeaderElements []= $HeaderElement;
        }

        # ~

        $Block = array(
            'alignments' => $alignments,
            'identified' => true,
            'element' => array(
                'name' => 'table',
                'elements' => array(),
            ),
        );

        $Block['element']['elements'] []= array(
            'name' => 'thead',
        );

        $Block['element']['elements'] []= array(
            'name' => 'tbody',
            'elements' => array(),
        );

        $Block['element']['elements'][0]['elements'] []= array(
            'name' => 'tr',
            'elements' => $HeaderElements,
        );

        return $Block;
    }

    protected function blockTableContinue($Line, array $Block)
    {
        return $this->continueTableBlock($Line, $Block) ? $Block : null;
    }

    private function continueTableBlock($Line, array &$Block)
    {
        if (isset($Block['interrupted']))
        {
            return false;
        }

        if (count($Block['alignments']) === 1 or $Line['text'][0] === '|' or strpos($Line['text'], '|'))
        {
            $Elements = array();

            $row = $Line['text'];

            $row = trim($row);
            $row = trim($row, '|');

            preg_match_all('/(?:(\\\\[|])|[^|`]|`[^`]++`|`)++/', $row, $matches);

            $cells = array_slice($matches[0], 0, count($Block['alignments']));

            foreach ($cells as $index => $cell)
            {
                $cell = trim($cell);

                $Element = array(
                    'name' => 'td',
                    'handler' => array(
                        'function' => 'lineElements',
                        'argument' => $cell,
                        'destination' => 'elements',
                    )
                );

                if (isset($Block['alignments'][$index]))
                {
                    $Element['attributes'] = array(
                        'style' => 'text-align: ' . $Block['alignments'][$index] . ';',
                    );
                }

                $Elements []= $Element;
            }

            $Element = array(
                'name' => 'tr',
                'elements' => $Elements,
            );

            $Block['element']['elements'][1]['elements'] []= $Element;

            return true;
        }

        return false;
    }

    #
    # ~
    #

    protected function paragraph($Line)
    {
        return array(
            'type' => 'Paragraph',
            'element' => array(
                'name' => 'p',
                'handler' => array(
                    'function' => 'lineElements',
                    'argument' => $Line['text'],
                    'destination' => 'elements',
                ),
            ),
        );
    }

    protected function paragraphContinue($Line, array $Block)
    {
        if (isset($Block['interrupted']))
        {
            return;
        }

        $Block['element']['handler']['argument'] .= "\n".$Line['text'];

        return $Block;
    }

    #
    # Inline Elements
    #

    protected $InlineTypes = array(
        '!' => array('Image'),
        '&' => array('SpecialCharacter'),
        '*' => array('Emphasis'),
        ':' => array('Url'),
        '<' => array('UrlTag', 'EmailTag', 'Markup'),
        '[' => array('Link'),
        '_' => array('Emphasis'),
        '`' => array('Code'),
        '~' => array('Strikethrough'),
        '\\' => array('EscapeSequence'),
    );

    # ~

    protected $inlineMarkerList = '!*_&[:<`~\\';

    #
    # ~
    #

    public function line($text, $nonNestables = array())
    {
        return $this->elements($this->lineElements($text, $nonNestables));
    }

    protected function lineElements($text, $nonNestables = array())
    {
        # standardize line breaks
        $text = str_replace(array("\r\n", "\r"), "\n", $text);

        # The exact base parser in the runtime's default safe mode can scan by
        # offset instead of repeatedly copying every remaining suffix. Keep
        # subclasses, invalid UTF-8 and non-default parser modes on the
        # original path so their handler contracts stay unchanged.
        if (static::class === self::class
            and $this->safeMode === true
            and ! $this->breaksEnabled
            and ! $this->markupEscaped
            and ! $this->strictMode
            and $this->urlsLinked === true
            and preg_match('//u', $text)
        ) {
            return $this->lineElementsOffset($text, $nonNestables);
        }

        # Keep the current line and its bracket-pair index available to
        # inlineLink(). Nested lineElements() calls receive their own state.
        $previousBracketText = $this->inlineBracketText;
        $previousBracketOpens = $this->inlineBracketOpens;
        $previousBracketCloses = $this->inlineBracketCloses;
        $previousBracketCursor = $this->inlineBracketCursor;
        $this->inlineBracketText = $text;
        $this->inlineBracketOpens = null;
        $this->inlineBracketCloses = array();
        $this->inlineBracketCursor = 0;

        $Elements = array();

        $nonNestables = (empty($nonNestables)
            ? array()
            : array_combine($nonNestables, $nonNestables)
        );

        # Literal colons and bangs need no separate text elements. Keep URL
        # context intact and preserve escaping boundaries for invalid UTF-8
        # and links (a malformed reference can split a multibyte character).
        $markers = $this->inlineMarkerList;
        if (static::class === self::class
            and (str_contains($text, ':') or str_contains($text, '!'))
            and ! str_contains($text, '://')
            and ! str_contains($text, '[')
            and preg_match('//u', $text))
        {
            $markers = str_replace(array(':', '!'), '', $markers);
        }

        # $excerpt is based on the first occurrence of a marker

        while ($excerpt = strpbrk($text, $markers))
        {
            $marker = $excerpt[0];

            $markerPosition = strlen($text) - strlen($excerpt);

            $Excerpt = array('text' => $excerpt, 'context' => $text);

            foreach ($this->InlineTypes[$marker] as $inlineType)
            {
                # check to see if the current inline type is nestable in the current context

                if (isset($nonNestables[$inlineType]))
                {
                    continue;
                }

                $Inline = $this->{"inline$inlineType"}($Excerpt);

                if ( ! isset($Inline))
                {
                    continue;
                }

                # makes sure that the inline belongs to "our" marker

                if (isset($Inline['position']) and $Inline['position'] > $markerPosition)
                {
                    continue;
                }

                # sets a default inline position

                if ( ! isset($Inline['position']))
                {
                    $Inline['position'] = $markerPosition;
                }

                # cause the new element to 'inherit' our non nestables


                $Inline['element']['nonNestables'] = isset($Inline['element']['nonNestables'])
                    ? array_merge($Inline['element']['nonNestables'], $nonNestables)
                    : $nonNestables
                ;

                # the text that comes before the inline
                $unmarkedText = substr($text, 0, $Inline['position']);

                # compile the unmarked text
                $InlineText = $this->inlineText($unmarkedText);
                $Elements[] = $InlineText['element'];

                # compile the inline
                $Elements[] = $this->extractElement($Inline);

                # remove the examined text
                $text = substr($text, $Inline['position'] + $Inline['extent']);

                continue 2;
            }

            # the marker does not belong to an inline

            $unmarkedText = substr($text, 0, $markerPosition + 1);

            $InlineText = $this->inlineText($unmarkedText);
            $Elements[] = $InlineText['element'];

            $text = substr($text, $markerPosition + 1);
        }

        $InlineText = $this->inlineText($text);
        $Elements[] = $InlineText['element'];

        foreach ($Elements as &$Element)
        {
            if ( ! isset($Element['autobreak']))
            {
                $Element['autobreak'] = false;
            }
        }

        $this->inlineBracketText = $previousBracketText;
        $this->inlineBracketOpens = $previousBracketOpens;
        $this->inlineBracketCloses = $previousBracketCloses;
        $this->inlineBracketCursor = $previousBracketCursor;

        return $Elements;
    }

    private function lineElementsOffset($text, $nonNestables = array())
    {
        # Keep the current line and its bracket-pair index available to
        # inlineLink(). Nested lineElements() calls receive their own state.
        $previousBracketText = $this->inlineBracketText;
        $previousBracketOpens = $this->inlineBracketOpens;
        $previousBracketCloses = $this->inlineBracketCloses;
        $previousBracketCursor = $this->inlineBracketCursor;
        $this->inlineBracketText = $text;
        $this->inlineBracketOpens = null;
        $this->inlineBracketCloses = array();
        $this->inlineBracketCursor = 0;

        $Elements = array();

        $nonNestables = (empty($nonNestables)
            ? array()
            : array_combine($nonNestables, $nonNestables)
        );

        $markers = $this->inlineMarkerList;
        if ((str_contains($text, ':') or str_contains($text, '!'))
            and ! str_contains($text, '://')
            and ! str_contains($text, '[')
        )
        {
            $markers = str_replace(array(':', '!'), '', $markers);
        }

        $length = strlen($text);
        $cursor = 0;
        $state = null;

        while ($cursor < $length)
        {
            $markerPosition = strcspn($text, $markers, $cursor);
            $markerOffset = $cursor + $markerPosition;

            if ($markerOffset >= $length)
            {
                break;
            }

            $marker = $text[$markerOffset];
            if ($state === null and ($marker === '~' or $marker === ':' or $marker === '<'))
            {
                $state = (object) array(
                    'lastAngle' => null,
                    'lastHttp' => null,
                    'strikeCursor' => 0,
                    'strikeLineEnd' => null,
                    'urlSearchFrom' => null,
                    'urlFound' => false,
                    'urlStart' => 0,
                    'urlExtent' => 0,
                );
            }

            $Excerpt = array(
                'text' => $text,
                'sourceOffset' => $markerOffset,
                'context' => $text,
                'contextOffset' => $cursor,
            );
            if ($state !== null)
            {
                $Excerpt['inlineState'] = $state;
            }

            foreach ($this->InlineTypes[$marker] as $inlineType)
            {
                if (isset($nonNestables[$inlineType]))
                {
                    continue;
                }

                $Inline = $this->{"inline$inlineType"}($Excerpt);

                if ( ! isset($Inline))
                {
                    continue;
                }

                if (isset($Inline['position']) and $Inline['position'] > $markerPosition)
                {
                    continue;
                }

                if ( ! isset($Inline['position']))
                {
                    $Inline['position'] = $markerPosition;
                }

                if (isset($Inline['element']['handler']))
                {
                    $Inline['element']['nonNestables'] = isset($Inline['element']['nonNestables'])
                        ? array_merge($Inline['element']['nonNestables'], $nonNestables)
                        : $nonNestables
                    ;
                }

                $unmarkedText = substr($text, $cursor, $Inline['position']);
                $Elements[] = $this->inlineTextElementOffset($unmarkedText);
                $Elements[] = $this->extractElement($Inline);
                $cursor += $Inline['position'] + $Inline['extent'];

                continue 2;
            }

            # the marker does not belong to an inline
            $unmarkedText = substr($text, $cursor, $markerPosition + 1);
            $Elements[] = $this->inlineTextElementOffset($unmarkedText);
            $cursor += $markerPosition + 1;
        }

        $Elements[] = $this->inlineTextElementOffset($cursor === 0 ? $text : substr($text, $cursor));

        foreach ($Elements as &$Element)
        {
            if ( ! isset($Element['autobreak']))
            {
                $Element['autobreak'] = false;
            }
        }
        unset($Element);

        $this->inlineBracketText = $previousBracketText;
        $this->inlineBracketOpens = $previousBracketOpens;
        $this->inlineBracketCloses = $previousBracketCloses;
        $this->inlineBracketCursor = $previousBracketCursor;

        return $Elements;
    }

    protected static function computeBracketMatchIndex($text)
    {
        $length = strlen($text);
        $position = 0;
        $stack = array();
        $opens = array();
        $closes = array();

        while ($position < $length)
        {
            $position += strcspn($text, '[]', $position);
            if ($position >= $length)
            {
                break;
            }

            if ($text[$position] === '[')
            {
                $stack[] = count($opens);
                $opens[] = $position;
                $closes[] = null;
            }
            elseif ($stack)
            {
                $closes[array_pop($stack)] = $position;
            }

            $position++;
        }

        $matchedOpens = array();
        $matchedCloses = array();
        foreach ($opens as $index => $open)
        {
            if ($closes[$index] !== null)
            {
                $matchedOpens[] = $open;
                $matchedCloses[] = $closes[$index];
            }
        }

        return array($matchedOpens, $matchedCloses);
    }

    protected function buildBracketMatchIndex($text)
    {
        list($opens, $closes) = self::computeBracketMatchIndex($text);
        $this->inlineBracketOpens = $opens;
        $this->inlineBracketCloses = $closes;
        $this->inlineBracketCursor = 0;
    }

    protected function matchInlineBrackets(array $Excerpt)
    {
        $text = $Excerpt['text'];
        $startOffset = $Excerpt['sourceOffset'] ?? 0;

        if ($text === '')
        {
            return null;
        }

        # Most links have no nested opening bracket. Avoid building the line
        # index for that ordinary case.
        if (isset($text[$startOffset]) and $text[$startOffset] === '[')
        {
            $distance = strcspn($text, '[]', $startOffset + 1);
            if (isset($text[$startOffset + $distance + 1]) and $text[$startOffset + $distance + 1] === ']')
            {
                return array(
                    'argument' => substr($text, $startOffset + 1, $distance),
                    'length' => $distance + 2,
                );
            }
        }

        $globalOffset = null;
        $useLineIndex = false;
        if ($this->inlineBracketText !== null)
        {
            $globalOffset = isset($Excerpt['sourceOffset'])
                ? $startOffset
                : strlen($this->inlineBracketText) - strlen($text);

            if ($globalOffset >= 0)
            {
                $useLineIndex = true;
            }
            else
            {
                $globalOffset = null;
            }
        }

        if ($globalOffset === null)
        {
            # Defensive fallback for direct use outside lineElements().
            list($openPositions, $closePositions) = self::computeBracketMatchIndex($text);
            $source = $text;
            $globalOffset = 0;
            $cursor = 0;
        }
        else
        {
            if ($this->inlineBracketOpens === null)
            {
                $this->buildBracketMatchIndex($this->inlineBracketText);
            }

            $openPositions = $this->inlineBracketOpens;
            $closePositions = $this->inlineBracketCloses;
            $source = $this->inlineBracketText;
            $cursor = $this->inlineBracketCursor;
        }

        $count = count($openPositions);
        while ($cursor < $count and $openPositions[$cursor] < $globalOffset)
        {
            $cursor++;
        }

        if ($useLineIndex)
        {
            $this->inlineBracketCursor = $cursor;
        }

        if ($cursor >= $count)
        {
            return null;
        }

        $open = $openPositions[$cursor];
        $close = $closePositions[$cursor];

        return array(
            'argument' => substr($source, $open + 1, $close - $open - 1),
            'length' => $close - $open + 1,
        );
    }

    private function matchInlineStart($pattern, array $Excerpt, &$matches)
    {
        if ( ! isset($Excerpt['sourceOffset']))
        {
            return preg_match($pattern, $Excerpt['text'], $matches, PREG_OFFSET_CAPTURE) === 1;
        }

        $offset = $Excerpt['sourceOffset'];
        $text = $Excerpt['text'];

        if ($offset > strlen($text))
        {
            return false;
        }

        static $offsetPatterns = array();
        if ( ! isset($offsetPatterns[$pattern]))
        {
            $offsetPatterns[$pattern] = '/' . '\\G' . substr($pattern, 2);
        }

        return preg_match($offsetPatterns[$pattern], $text, $matches, PREG_OFFSET_CAPTURE, $offset) === 1;
    }

    private function canInlinePlainText($text, array $Excerpt)
    {
        return isset($Excerpt['sourceOffset'])
            and strcspn($text, $this->inlineMarkerList) === strlen($text)
            and ( ! str_contains($text, "\n")
                or ! preg_match('/(?:[ ]*+\\\\|[ ]{2,}+)\n/', $text)
            );
    }

    private function inlineTextElementOffset($text)
    {
        if ( ! str_contains($text, "\n")
            or ! preg_match('/(?:[ ]*+\\\\|[ ]{2,}+)\n/', $text)
        ) {
            return array('text' => $text);
        }

        return array(
            'elements' => self::pregReplaceElementsOffset(
                '/(?:[ ]*+\\\\|[ ]{2,}+)\n/',
                array(
                    array('name' => 'br'),
                    array('text' => "\n"),
                ),
                $text
            ),
        );
    }

    #
    # ~
    #

    protected function inlineText($text)
    {
        $Inline = array(
            'extent' => strlen($text),
            'element' => array(),
        );

        $Inline['element']['elements'] = self::pregReplaceElements(
            $this->breaksEnabled ? '/[ ]*+\n/' : '/(?:[ ]*+\\\\|[ ]{2,}+)\n/',
            array(
                array('name' => 'br'),
                array('text' => "\n"),
            ),
            $text
        );

        return $Inline;
    }

    protected function inlineCode($Excerpt)
    {
        $text = $Excerpt['text'];
        $offset = $Excerpt['sourceOffset'] ?? 0;
        if ( ! isset($text[$offset]))
        {
            return;
        }

        $marker = $text[$offset];

        if ($this->matchInlineStart('/^(['.$marker.']++)[ ]*+(.+?)[ ]*+(?<!['.$marker.'])\1(?!'.$marker.')/s', $Excerpt, $matches))
        {
            $text = $matches[2][0];
            $text = preg_replace('/[ ]*+\n/', ' ', $text);

            return array(
                'extent' => strlen($matches[0][0]),
                'element' => array(
                    'name' => 'code',
                    'text' => $text,
                ),
            );
        }
    }

    protected function inlineEmailTag($Excerpt)
    {
        $hostnameLabel = '[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?';

        $commonMarkEmail = '[a-zA-Z0-9.!#$%&\'*+\/=?^_`{|}~-]++@'
            . $hostnameLabel . '(?:\.' . $hostnameLabel . ')*';

        $text = $Excerpt['text'];
        $offset = $Excerpt['sourceOffset'] ?? 0;

        if ($this->inlineHasTagClose($Excerpt, $offset)
            and $this->matchInlineStart("/^<((mailto:)?$commonMarkEmail)>/i", $Excerpt, $matches)
        ){
            $url = $matches[1][0];

            if ( ! isset($matches[2]) or $matches[2][1] < 0)
            {
                $url = "mailto:$url";
            }

            return array(
                'extent' => strlen($matches[0][0]),
                'element' => array(
                    'name' => 'a',
                    'text' => $matches[1][0],
                    'attributes' => array(
                        'href' => $url,
                    ),
                ),
            );
        }
    }

    protected function inlineEmphasis($Excerpt)
    {
        $text = $Excerpt['text'];
        $offset = $Excerpt['sourceOffset'] ?? 0;

        if ( ! isset($text[$offset + 1]))
        {
            return;
        }

        $marker = $text[$offset];

        if ($text[$offset + 1] === $marker and $this->matchInlineStart($this->StrongRegex[$marker], $Excerpt, $matches))
        {
            $emphasis = 'strong';
        }
        elseif ($this->matchInlineStart($this->EmRegex[$marker], $Excerpt, $matches))
        {
            $emphasis = 'em';
        }
        else
        {
            return;
        }

        $argument = $matches[1][0];
        $element = array('name' => $emphasis);
        if ($this->canInlinePlainText($argument, $Excerpt))
        {
            $element['text'] = $argument;
        }
        else
        {
            $element['handler'] = array(
                'function' => 'lineElements',
                'argument' => $argument,
                'destination' => 'elements',
            );
        }

        return array(
            'extent' => strlen($matches[0][0]),
            'element' => $element,
        );
    }

    protected function inlineEscapeSequence($Excerpt)
    {
        $text = $Excerpt['text'];
        $offset = $Excerpt['sourceOffset'] ?? 0;

        if (isset($text[$offset + 1]) and in_array($text[$offset + 1], $this->specialCharacters))
        {
            return array(
                'element' => array('rawHtml' => $text[$offset + 1]),
                'extent' => 2,
            );
        }
    }

    protected function inlineImage($Excerpt)
    {
        $text = $Excerpt['text'];
        $offset = $Excerpt['sourceOffset'] ?? 0;

        if ( ! isset($text[$offset + 1]) or $text[$offset + 1] !== '[')
        {
            return;
        }

        if (isset($Excerpt['sourceOffset']))
        {
            $Excerpt['sourceOffset'] = $offset + 1;
        }
        else
        {
            $Excerpt['text'] = substr($text, 1);
        }

        $Link = $this->inlineLink($Excerpt);

        if ($Link === null)
        {
            return;
        }

        $alt = $Link['element']['handler']['argument'] ?? $Link['element']['text'] ?? '';
        $Inline = array(
            'extent' => $Link['extent'] + 1,
            'element' => array(
                'name' => 'img',
                'attributes' => array(
                    'src' => $Link['element']['attributes']['href'],
                    'alt' => $alt,
                ),
                'autobreak' => true,
            ),
        );

        $Inline['element']['attributes'] += $Link['element']['attributes'];

        unset($Inline['element']['attributes']['href']);

        return $Inline;
    }

    protected function inlineLink($Excerpt)
    {
        $Element = array(
            'name' => 'a',
            'handler' => array(
                'function' => 'lineElements',
                'argument' => null,
                'destination' => 'elements',
            ),
            'nonNestables' => array('Url', 'Link'),
            'attributes' => array(
                'href' => null,
                'title' => null,
            ),
        );

        $extent = 0;
        $remainderExcerpt = $Excerpt;

        $bracketMatch = $this->matchInlineBrackets($Excerpt);

        if ($bracketMatch !== null)
        {
            $label = $bracketMatch['argument'];
            $Element['handler']['argument'] = $label;

            $extent += $bracketMatch['length'];

            if (isset($remainderExcerpt['sourceOffset']))
            {
                $remainderExcerpt['sourceOffset'] += $extent;
            }
            else
            {
                $remainderExcerpt['text'] = substr($remainderExcerpt['text'], $extent);
            }
        }
        else
        {
            return;
        }

        if ($this->matchInlineStart('/^[(]\s*+((?:[^ ()]++|[(][^ )]+[)])++)(?:[ ]+("[^"]*+"|\'[^\']*+\'))?\s*+[)]/', $remainderExcerpt, $matches))
        {
            $Element['attributes']['href'] = $matches[1][0];

            if (isset($matches[2]) and $matches[2][1] >= 0)
            {
                $Element['attributes']['title'] = substr($matches[2][0], 1, - 1);
            }

            $extent += strlen($matches[0][0]);
        }
        else
        {
            if ($this->matchInlineStart('/^\s*\[(.*?)\]/', $remainderExcerpt, $matches))
            {
                $definition = strlen($matches[1][0]) ? $matches[1][0] : $label;
                $definition = strtolower($definition);

                $extent += strlen($matches[0][0]);
            }
            else
            {
                $definition = strtolower($label);
            }

            if ( ! isset($this->DefinitionData['Reference'][$definition]))
            {
                return;
            }

            $Definition = $this->DefinitionData['Reference'][$definition];

            $Element['attributes']['href'] = $Definition['url'];
            $Element['attributes']['title'] = $Definition['title'];
        }

        if ($this->canInlinePlainText($label, $Excerpt))
        {
            $Element['text'] = $label;
            unset($Element['handler'], $Element['nonNestables']);
        }

        return array(
            'extent' => $extent,
            'element' => $Element,
        );
    }

    protected function inlineMarkup($Excerpt)
    {
        if ($this->markupEscaped or $this->safeMode or strpos($Excerpt['text'], '>') === false)
        {
            return;
        }

        if ($Excerpt['text'][1] === '/' and preg_match('/^<\/\w[\w-]*+[ ]*+>/s', $Excerpt['text'], $matches))
        {
            return array(
                'element' => array('rawHtml' => $matches[0]),
                'extent' => strlen($matches[0]),
            );
        }

        if ($Excerpt['text'][1] === '!' and preg_match('/^<!---?[^>-](?:-?+[^-])*-->/s', $Excerpt['text'], $matches))
        {
            return array(
                'element' => array('rawHtml' => $matches[0]),
                'extent' => strlen($matches[0]),
            );
        }

        if ($Excerpt['text'][1] !== ' ' and preg_match('/^<\w[\w-]*+(?:[ ]*+'.$this->regexHtmlAttribute.')*+[ ]*+\/?>/s', $Excerpt['text'], $matches))
        {
            return array(
                'element' => array('rawHtml' => $matches[0]),
                'extent' => strlen($matches[0]),
            );
        }
    }

    protected function inlineSpecialCharacter($Excerpt)
    {
        $text = $Excerpt['text'];
        $offset = $Excerpt['sourceOffset'] ?? 0;

        if (isset($text[$offset + 1]) and $text[$offset + 1] !== ' '
            and $this->matchInlineStart('/^&(#?+[0-9a-zA-Z]++);/', $Excerpt, $matches)
        ) {
            return array(
                'element' => array('rawHtml' => '&' . $matches[1][0] . ';'),
                'extent' => strlen($matches[0][0]),
            );
        }

        return;
    }

    protected function inlineStrikethrough($Excerpt)
    {
        $text = $Excerpt['text'];
        $offset = $Excerpt['sourceOffset'] ?? 0;

        if ( ! isset($text[$offset + 1]))
        {
            return;
        }

        if ($text[$offset + 1] !== '~')
        {
            return;
        }

        if (isset($Excerpt['sourceOffset'], $Excerpt['inlineState']))
        {
            $length = strlen($text);
            if ($offset + 2 >= $length or self::isInlineSpace($text[$offset + 2]))
            {
                return;
            }

            $state = $Excerpt['inlineState'];
            if ($state->strikeLineEnd === null or $offset >= $state->strikeLineEnd)
            {
                $lineEnd = strpos($text, "\n", $offset + 2);
                if ($lineEnd === false)
                {
                    $lineEnd = $length;
                }
                $state->strikeLineEnd = $lineEnd;
            }
            $lineEnd = $state->strikeLineEnd;
            $search = max($offset + 3, $state->strikeCursor);
            $close = false;
            while ($search + 1 < $lineEnd)
            {
                $candidate = strpos($text, '~~', $search);
                if ($candidate === false or $candidate + 1 >= $lineEnd)
                {
                    break;
                }
                if ( ! self::isInlineSpace($text[$candidate - 1]))
                {
                    $close = $candidate;
                    break;
                }
                $search = $candidate + 1;
            }
            if ($close === false)
            {
                $state->strikeCursor = $lineEnd;
                return;
            }
            $state->strikeCursor = $close;
            $argument = substr($text, $offset + 2, $close - $offset - 2);
            $extent = $close + 2 - $offset;
        }
        elseif ($this->matchInlineStart('/^~~(?=\S)(.+?)(?<=\S)~~/', $Excerpt, $matches))
        {
            $argument = $matches[1][0];
            $extent = strlen($matches[0][0]);
        }
        else
        {
            return;
        }

        $element = array('name' => 'del');
        if ($this->canInlinePlainText($argument, $Excerpt))
        {
            $element['text'] = $argument;
        }
        else
        {
            $element['handler'] = array(
                'function' => 'lineElements',
                'argument' => $argument,
                'destination' => 'elements',
            );
        }

        return array(
            'extent' => $extent,
            'element' => $element,
        );
    }

    protected function inlineUrl($Excerpt)
    {
        $text = $Excerpt['text'];
        $offset = $Excerpt['sourceOffset'] ?? 0;

        if ($this->urlsLinked !== true or ! isset($text[$offset + 2]) or $text[$offset + 2] !== '/')
        {
            return;
        }

        $context = $Excerpt['context'];
        $contextOffset = $Excerpt['contextOffset'] ?? 0;
        $pattern = isset($Excerpt['sourceOffset'])
            ? '/(?:\G|\b)https?+:[\/]{2}[^\s<]+\b\/*+/ui'
            : '/\bhttps?+:[\/]{2}[^\s<]+\b\/*+/ui';

        if (isset($Excerpt['sourceOffset'], $Excerpt['inlineState']))
        {
            $state = $Excerpt['inlineState'];
            if ($state->lastHttp === null)
            {
                $state->lastHttp = strrpos($context, 'http');
            }
            if ($state->lastHttp === false or $contextOffset > $state->lastHttp)
            {
                return;
            }

            if ($state->urlSearchFrom === null or ($state->urlFound and $contextOffset > $state->urlStart))
            {
                $state->urlSearchFrom = $contextOffset;
                $state->urlFound = preg_match($pattern, $context, $matches, PREG_OFFSET_CAPTURE, $contextOffset) === 1;
                if ($state->urlFound)
                {
                    $state->urlStart = $matches[0][1];
                    $state->urlExtent = strlen($matches[0][0]);
                }
            }
            elseif ($contextOffset > $state->urlSearchFrom)
            {
                if (preg_match('/\Ghttps?+:[\/]{2}[^\s<]+\b\/*+/ui', $context, $matches, PREG_OFFSET_CAPTURE, $contextOffset) === 1)
                {
                    $state->urlFound = true;
                    $state->urlSearchFrom = $contextOffset;
                    $state->urlStart = $matches[0][1];
                    $state->urlExtent = strlen($matches[0][0]);
                }
            }

            if ( ! $state->urlFound)
            {
                return;
            }
            $start = $state->urlStart;
            $extent = $state->urlExtent;
        }
        elseif (strpos($context, 'http', $contextOffset) !== false
            and preg_match($pattern, $context, $matches, PREG_OFFSET_CAPTURE, $contextOffset))
        {
            $start = $matches[0][1];
            $extent = strlen($matches[0][0]);
        }
        else
        {
            return;
        }

        $url = substr($context, $start, $extent);

        $Inline = array(
            'extent' => $extent,
            'position' => $start - $contextOffset,
            'element' => array(
                'name' => 'a',
                'text' => $url,
                'attributes' => array(
                    'href' => $url,
                ),
            ),
        );

        return $Inline;
    }

    private function inlineHasTagClose(array $Excerpt, int $offset): bool
    {
        if ( ! isset($Excerpt['inlineState']))
        {
            return strpos($Excerpt['text'], '>', $offset) !== false;
        }
        $state = $Excerpt['inlineState'];
        if ($state->lastAngle === null)
        {
            $state->lastAngle = strrpos($Excerpt['text'], '>');
        }
        return $state->lastAngle !== false and $offset <= $state->lastAngle;
    }

    private static function isInlineSpace(string $byte): bool
    {
        return strpos("\x09\x0a\x0b\x0c\x0d\x20", $byte) !== false;
    }

    protected function inlineUrlTag($Excerpt)
    {
        $text = $Excerpt['text'];
        $offset = $Excerpt['sourceOffset'] ?? 0;

        if ($this->inlineHasTagClose($Excerpt, $offset) and $this->matchInlineStart('/^<(\w++:\/{2}[^ >]++)>/i', $Excerpt, $matches))
        {
            $url = $matches[1][0];

            return array(
                'extent' => strlen($matches[0][0]),
                'element' => array(
                    'name' => 'a',
                    'text' => $url,
                    'attributes' => array(
                        'href' => $url,
                    ),
                ),
            );
        }
    }

    # ~

    protected function unmarkedText($text)
    {
        $Inline = $this->inlineText($text);
        return $this->element($Inline['element']);
    }

    #
    # Handlers
    #

    protected function handle(array $Element)
    {
        if (isset($Element['handler']))
        {
            if (!isset($Element['nonNestables']))
            {
                $Element['nonNestables'] = array();
            }

            if (is_string($Element['handler']))
            {
                $function = $Element['handler'];
                $argument = $Element['text'];
                unset($Element['text']);
                $destination = 'rawHtml';
            }
            else
            {
                $function = $Element['handler']['function'];
                $argument = $Element['handler']['argument'];
                $destination = $Element['handler']['destination'];
            }

            $Element[$destination] = $this->{$function}($argument, $Element['nonNestables']);

            if ($destination === 'handler')
            {
                $Element = $this->handle($Element);
            }

            unset($Element['handler']);
        }

        return $Element;
    }

    protected function handleElementRecursive(array $Element)
    {
        return $this->elementApplyRecursive(array($this, 'handle'), $Element);
    }

    protected function handleElementsRecursive(array $Elements)
    {
        return $this->elementsApplyRecursive(array($this, 'handle'), $Elements);
    }

    protected function elementApplyRecursive($closure, array $Element)
    {
        $Element = call_user_func($closure, $Element);

        if (isset($Element['elements']))
        {
            $Element['elements'] = $this->elementsApplyRecursive($closure, $Element['elements']);
        }
        elseif (isset($Element['element']))
        {
            $Element['element'] = $this->elementApplyRecursive($closure, $Element['element']);
        }

        return $Element;
    }

    protected function elementApplyRecursiveDepthFirst($closure, array $Element)
    {
        if (isset($Element['elements']))
        {
            $Element['elements'] = $this->elementsApplyRecursiveDepthFirst($closure, $Element['elements']);
        }
        elseif (isset($Element['element']))
        {
            $Element['element'] = $this->elementsApplyRecursiveDepthFirst($closure, $Element['element']);
        }

        $Element = call_user_func($closure, $Element);

        return $Element;
    }

    protected function elementsApplyRecursive($closure, array $Elements)
    {
        foreach ($Elements as &$Element)
        {
            $Element = $this->elementApplyRecursive($closure, $Element);
        }

        return $Elements;
    }

    protected function elementsApplyRecursiveDepthFirst($closure, array $Elements)
    {
        foreach ($Elements as &$Element)
        {
            $Element = $this->elementApplyRecursiveDepthFirst($closure, $Element);
        }

        return $Elements;
    }

    protected function element(array $Element)
    {
        if ($this->safeMode)
        {
            $Element = $this->sanitiseElement($Element);
        }

        # identity map if element has no handler
        $Element = $this->handle($Element);

        $hasName = isset($Element['name']);

        $markup = '';

        if ($hasName)
        {
            $markup .= '<' . $Element['name'];

            if (isset($Element['attributes']))
            {
                foreach ($Element['attributes'] as $name => $value)
                {
                    if ($value === null)
                    {
                        continue;
                    }

                    $markup .= " $name=\"".self::escape($value).'"';
                }
            }
        }

        $permitRawHtml = false;

        if (isset($Element['text']))
        {
            $text = $Element['text'];
        }
        // very strongly consider an alternative if you're writing an
        // extension
        elseif (isset($Element['rawHtml']))
        {
            $text = $Element['rawHtml'];

            $allowRawHtmlInSafeMode = isset($Element['allowRawHtmlInSafeMode']) && $Element['allowRawHtmlInSafeMode'];
            $permitRawHtml = !$this->safeMode || $allowRawHtmlInSafeMode;
        }

        $hasContent = isset($text) || isset($Element['element']) || isset($Element['elements']);

        if ($hasContent)
        {
            $markup .= $hasName ? '>' : '';

            if (isset($Element['elements']))
            {
                $markup .= $this->elements($Element['elements']);
            }
            elseif (isset($Element['element']))
            {
                $markup .= $this->element($Element['element']);
            }
            else
            {
                if (!$permitRawHtml)
                {
                    $markup .= self::escape($text, true);
                }
                else
                {
                    $markup .= $text;
                }
            }

            $markup .= $hasName ? '</' . $Element['name'] . '>' : '';
        }
        elseif ($hasName)
        {
            $markup .= ' />';
        }

        return $markup;
    }

    protected function elements(array $Elements)
    {
        $markup = '';

        $autoBreak = true;
        # Bare text and name/text elements need neither sanitising nor
        # handler dispatch in the exact base parser's safe mode.
        $fastPlain = static::class === self::class
            and $this->safeMode === true
            and ! $this->breaksEnabled
            and ! $this->markupEscaped
            and ! $this->strictMode
            and $this->urlsLinked === true;

        foreach ($Elements as $Element)
        {
            if (empty($Element))
            {
                continue;
            }

            $autoBreakNext = (isset($Element['autobreak'])
                ? $Element['autobreak'] : isset($Element['name'])
            );
            // (autobreak === false) covers both sides of an element
            $autoBreak = !$autoBreak ? $autoBreak : $autoBreakNext;

            if ($fastPlain
                and ! isset($Element['attributes'])
                and ! isset($Element['handler'])
                and ! isset($Element['elements'])
                and ! isset($Element['element'])
                and ! isset($Element['rawHtml'])
                and isset($Element['text'])
            ) {
                $markup .= ($autoBreak ? "\n" : '')
                    . (isset($Element['name'])
                        ? '<' . $Element['name'] . '>' . self::escape($Element['text'], true) . '</' . $Element['name'] . '>'
                        : self::escape($Element['text'], true)
                    );
            }
            else
            {
                $markup .= ($autoBreak ? "\n" : '') . $this->element($Element);
            }

            $autoBreak = $autoBreakNext;
        }

        $markup .= $autoBreak ? "\n" : '';

        return $markup;
    }

    # ~

    protected function li($lines)
    {
        $Elements = $this->linesElements($lines);

        if ( ! in_array('', $lines)
            and isset($Elements[0]) and isset($Elements[0]['name'])
            and $Elements[0]['name'] === 'p'
        ) {
            unset($Elements[0]['name']);
        }

        return $Elements;
    }

    #
    # AST Convenience
    #

    /**
     * Replace occurrences $regexp with $Elements in $text. Return an array of
     * elements representing the replacement.
     */
    protected static function pregReplaceElements($regexp, $Elements, $text)
    {
        $newElements = array();

        while (preg_match($regexp, $text, $matches, PREG_OFFSET_CAPTURE))
        {
            $offset = $matches[0][1];
            $before = substr($text, 0, $offset);
            $after = substr($text, $offset + strlen($matches[0][0]));

            $newElements[] = array('text' => $before);

            foreach ($Elements as $Element)
            {
                $newElements[] = $Element;
            }

            $text = $after;
        }

        $newElements[] = array('text' => $text);

        return $newElements;
    }

    private static function pregReplaceElementsOffset($regexp, $Elements, $text)
    {
        $newElements = array();
        $cursor = 0;

        while (preg_match($regexp, $text, $matches, PREG_OFFSET_CAPTURE, $cursor))
        {
            $offset = $matches[0][1];
            $newElements[] = array('text' => substr($text, $cursor, $offset - $cursor));

            foreach ($Elements as $Element)
            {
                $newElements[] = $Element;
            }

            $cursor = $offset + strlen($matches[0][0]);
        }

        $newElements[] = array('text' => $cursor === 0 ? $text : substr($text, $cursor));

        return $newElements;
    }

    #
    # Deprecated Methods
    #

    function parse($text)
    {
        $markup = $this->text($text);

        return $markup;
    }

    protected function sanitiseElement(array $Element)
    {
        static $goodAttribute = '/^[a-zA-Z0-9][a-zA-Z0-9-_]*+$/';
        static $safeUrlNameToAtt  = array(
            'a'   => 'href',
            'img' => 'src',
        );

        if ( ! isset($Element['name']))
        {
            unset($Element['attributes']);
            return $Element;
        }

        if (isset($safeUrlNameToAtt[$Element['name']]))
        {
            $Element = $this->filterUnsafeUrlInAttribute($Element, $safeUrlNameToAtt[$Element['name']]);
        }

        if ( ! empty($Element['attributes']))
        {
            foreach ($Element['attributes'] as $att => $val)
            {
                # filter out badly parsed attribute
                if ( ! preg_match($goodAttribute, $att))
                {
                    unset($Element['attributes'][$att]);
                }
                # dump onevent attribute
                elseif (self::striAtStart($att, 'on'))
                {
                    unset($Element['attributes'][$att]);
                }
            }
        }

        return $Element;
    }

    protected function filterUnsafeUrlInAttribute(array $Element, $attribute)
    {
        foreach ($this->safeLinksWhitelist as $scheme)
        {
            if (self::striAtStart($Element['attributes'][$attribute], $scheme))
            {
                return $Element;
            }
        }

        $Element['attributes'][$attribute] = str_replace(':', '%3A', $Element['attributes'][$attribute]);

        return $Element;
    }

    #
    # Static Methods
    #

    protected static function escape($text, $allowQuotes = false)
    {
        return htmlspecialchars($text, $allowQuotes ? ENT_NOQUOTES : ENT_QUOTES, 'UTF-8');
    }

    protected static function striAtStart($string, $needle)
    {
        $len = strlen($needle);

        if ($len > strlen($string))
        {
            return false;
        }
        else
        {
            return strtolower(substr($string, 0, $len)) === strtolower($needle);
        }
    }

    static function instance($name = 'default')
    {
        if (isset(self::$instances[$name]))
        {
            return self::$instances[$name];
        }

        $instance = new static();

        self::$instances[$name] = $instance;

        return $instance;
    }

    private static $instances = array();

    #
    # Fields
    #

    protected $DefinitionData;

    #
    # Read-Only

    protected $specialCharacters = array(
        '\\', '`', '*', '_', '{', '}', '[', ']', '(', ')', '>', '#', '+', '-', '.', '!', '|', '~'
    );

    protected $StrongRegex = array(
        '*' => '/^[*]{2}((?:\\\\\*|[^*]|[*][^*]*+[*])+?)[*]{2}(?![*])/s',
        '_' => '/^__((?:\\\\_|[^_]|_[^_]*+_)+?)__(?!_)/us',
    );

    protected $EmRegex = array(
        '*' => '/^[*]((?:\\\\\*|[^*]|[*][*][^*]+?[*][*])+?)[*](?![*])/s',
        '_' => '/^_((?:\\\\_|[^_]|__[^_]*__)+?)_(?!_)\b/us',
    );

    protected $regexHtmlAttribute = '[a-zA-Z_:][\w:.-]*+(?:\s*+=\s*+(?:[^"\'=<>`\s]+|"[^"]*+"|\'[^\']*+\'))?+';

    protected $voidElements = array(
        'area', 'base', 'br', 'col', 'command', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source',
    );

    protected $textLevelElements = array(
        'a', 'br', 'bdo', 'abbr', 'blink', 'nextid', 'acronym', 'basefont',
        'b', 'em', 'big', 'cite', 'small', 'spacer', 'listing',
        'i', 'rp', 'del', 'code',          'strike', 'marquee',
        'q', 'rt', 'ins', 'font',          'strong',
        's', 'tt', 'kbd', 'mark',
        'u', 'xm', 'sub', 'nobr',
                   'sup', 'ruby',
                   'var', 'span',
                   'wbr', 'time',
    );
}
