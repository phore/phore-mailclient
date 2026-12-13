<?php
declare(strict_types=1);

namespace Phore\MailClient\Internal;

use RuntimeException;

/** @internal Incremental HTML-to-text view. Quoted and forwarded content is retained. */
final class HtmlText
{
    private string $tag = '';
    private bool $insideTag = false;
    private ?string $attributeQuote = null;
    private string $entity = '';
    private ?string $skip = null;
    private int $quoteDepth = 0;
    private bool $lineStart = true;
    private bool $space = false;
    private bool $pre = false;
    private array $links = [];

    public function feed(string $html, bool $final = false): string
    {
        $out = '';
        $emit = function (string $text) use (&$out): void {
            foreach (str_split($text) as $character) {
                if ($character === "\n") {
                    if (!$this->lineStart) {
                        $out .= "\n";
                    }
                    $this->lineStart = true;
                    $this->space = false;
                    continue;
                }
                if (!$this->pre && ($character === ' ' || $character === "\t" || $character === "\r")) {
                    if (!$this->lineStart && !$this->space) {
                        $out .= ' ';
                        $this->space = true;
                    }
                    continue;
                }
                if ($this->lineStart) {
                    $out .= str_repeat('> ', $this->quoteDepth);
                    $this->lineStart = false;
                }
                $out .= $character;
                $this->space = false;
            }
        };
        foreach (str_split($html) as $character) {
            if ($this->insideTag) {
                $this->tag .= $character;
                if (strlen($this->tag) > 16384) {
                    throw new RuntimeException('HTML tag exceeds mailbox text conversion limit.');
                }
                if ($this->attributeQuote !== null) {
                    if ($character === $this->attributeQuote) {
                        $this->attributeQuote = null;
                    }
                    continue;
                }
                if ($character === '"' || $character === "'") {
                    $this->attributeQuote = $character;
                    continue;
                }
                if ($character !== '>') {
                    continue;
                }
                if (preg_match('~^<\s*(/?)\s*([a-z0-9]+)~i', $this->tag, $match)) {
                    $closing = $match[1] === '/';
                    $name = strtolower($match[2]);
                    if (in_array($name, ['script', 'style', 'head'], true)) {
                        if (!$closing && $this->skip === null) {
                            $this->skip = $name;
                        } elseif ($closing && $this->skip === $name) {
                            $this->skip = null;
                        }
                    } elseif ($this->skip === null) {
                        if (in_array($name, ['br', 'p', 'div', 'li', 'tr', 'h1', 'h2', 'h3', 'h4', 'pre', 'blockquote'], true)) {
                            $emit("\n");
                        }
                        if ($name === 'a') {
                            if ($closing) {
                                $target = array_pop($this->links);
                                if (is_string($target) && $target !== '') {
                                    $emit(' <' . $target . '>');
                                }
                            } else {
                                if (count($this->links) >= 32) {
                                    throw new RuntimeException('HTML link nesting exceeds mailbox text limit.');
                                }
                                $target = '';
                                if (preg_match('~\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))~i', $this->tag, $href)) {
                                    $target = html_entity_decode(($href[1] ?? '') ?: (($href[2] ?? '') ?: ($href[3] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                                }
                                $this->links[] = $target;
                            }
                        } elseif ($name === 'blockquote') {
                            $this->quoteDepth = max(0, $this->quoteDepth + ($closing ? -1 : 1));
                            if ($this->quoteDepth > 32) {
                                throw new RuntimeException('HTML quotation nesting exceeds mailbox text limit.');
                            }
                        } elseif ($name === 'pre') {
                            $this->pre = !$closing;
                        } elseif ($name === 'td' || $name === 'th') {
                            $emit(' ');
                        }
                    }
                }
                $this->insideTag = false;
                $this->tag = '';
                continue;
            }
            if ($this->entity !== '') {
                if ($character === ';') {
                    if ($this->skip === null) {
                        $emit(html_entity_decode($this->entity . ';', ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                    }
                    $this->entity = '';
                    continue;
                }
                if (preg_match('/[A-Za-z0-9#]/', $character) && strlen($this->entity) < 32) {
                    $this->entity .= $character;
                    continue;
                }
                if ($this->skip === null) {
                    $emit($this->entity);
                }
                $this->entity = '';
            }
            if ($character === '<') {
                $this->insideTag = true;
                $this->tag = '<';
            } elseif ($character === '&') {
                $this->entity = '&';
            } elseif ($this->skip === null) {
                $emit($character);
            }
        }
        if ($final && $this->skip === null) {
            $emit($this->entity);
            if ($this->insideTag) {
                $emit($this->tag);
            }
            $this->entity = '';
            $this->tag = '';
            $this->insideTag = false;
        }
        return $out;
    }
}
