<?php
declare(strict_types=1);
namespace Phore\MailClient;

use Phore\Markdown\Markdown;

final readonly class Body
{
    public function __construct(private ?string $plain = null, private ?string $htmlSource = null, private ?string $markdownSource = null, private ?\Closure $loader = null) {}
    /** @internal The loader memoizes one bounded complete read for explicit legacy body access. */
    public static function lazy(\Closure $loader): self
    {
        return new self(loader: $loader);
    }
    public static function fromMarkdown(string $markdown): self
    {
        $html = Markdown::toHtml($markdown);
        return new self(Markdown::textFromHtml($html), $html, $markdown);
    }
    public function text(): string { return $this->loader !== null ? ($this->loader)()->text() : ($this->plain ?? Markdown::textFromHtml($this->htmlSource ?? '')); }
    /** Original received HTML is untrusted. */
    public function html(): ?string { return $this->loader !== null ? ($this->loader)()->html() : $this->htmlSource; }
    public function markdown(): string { return $this->loader !== null ? ($this->loader)()->markdown() : ($this->markdownSource ?? ($this->htmlSource === null ? $this->text() : Markdown::fromHtml($this->htmlSource))); }
}
