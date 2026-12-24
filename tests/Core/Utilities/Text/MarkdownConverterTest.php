<?php

declare(strict_types=1);

namespace Tests\Core\Utilities\Text;

use Core\Utilities\Text\MarkdownConverter;
use PHPUnit\Framework\TestCase;

class MarkdownConverterTest extends TestCase
{
    public function testUsesMainContentAndStripsPageChrome(): void
    {
        $html = <<<'HTML'
<!doctype html>
<html>
<head><style>.hidden { display: none; }</style></head>
<body>
<header>Example header</header>
<nav>Catalog menu</nav>
<main><h1>Phone</h1><p>Compare prices.</p><form><label>Email</label><input></form><script>track()</script></main>
<footer>Legal links</footer>
</body>
</html>
HTML;

        self::assertSame("# Phone\n\nCompare prices.\n", (new MarkdownConverter())->convert($html));
    }

    public function testAddsMetadataAndValidJsonLd(): void
    {
        $html = <<<'HTML'
<!doctype html>
<html>
<head>
<meta name="title" content="Phone: &quot;Pro&quot;">
<meta name="description" content="Compare every offer.">
<meta property="og:image" content="https://example.test/phone.jpg">
<script type="application/ld+json">{"@context":"https://schema.org","@type":"Product"}</script>
</head>
<body><main><p>Product details.</p></main></body>
</html>
HTML;

        $expected = <<<'MD'
---
title: "Phone: \"Pro\""
description: "Compare every offer."
image: "https://example.test/phone.jpg"
---

Product details.

```json
{"@context":"https://schema.org","@type":"Product"}
```
MD;

        self::assertSame($expected . "\n", (new MarkdownConverter())->convert($html));
    }

    public function testPreservesUsefulDocumentStructure(): void
    {
        $html = <<<'HTML'
<main>
<h2>Details</h2>
<p>Use <strong>fast</strong>, <em>safe</em>, and <a href="/compare">compare</a>.</p>
<p><img src="/phone.jpg" alt="Phone"></p>
<ul><li>One</li><li>Two <code>A&amp;B</code></li></ul>
<ol><li>First</li><li>Second</li></ol>
<blockquote><p>Compare total cost.</p></blockquote>
<pre><code class="language-php">&lt;?php echo "x";</code></pre>
<table>
<thead><tr><th>Shop</th><th>Price</th></tr></thead>
<tbody><tr><td>A</td><td>Rp 1</td></tr></tbody>
</table>
</main>
HTML;

        $expected = <<<'MD'
## Details

Use **fast**, *safe*, and [compare](/compare).

![Phone](/phone.jpg)

- One
- Two `A&B`

1. First
2. Second

> Compare total cost.

```php
<?php echo "x";
```

| Shop | Price |
| --- | --- |
| A | Rp 1 |
MD;

        self::assertSame($expected . "\n", (new MarkdownConverter())->convert($html));
    }

    public function testChromeOnlyDocumentReturnsEmptyString(): void
    {
        $html = '<html><body><nav>Menu</nav><footer>Legal</footer><script>run()</script></body></html>';

        self::assertSame('', (new MarkdownConverter())->convert($html));
    }

    public function testCollapsesConsecutiveThemeImageVariantsWithTheSameAltText(): void
    {
        $html = <<<'HTML'
<main><h1><img src="/logo-light.svg" alt="Example"><img src="/logo-dark.svg" alt="Example"></h1><p><img src="/front.jpg" alt="Front"><img src="/back.jpg" alt="Back"></p></main>
HTML;

        self::assertSame(
            "# ![Example](/logo-light.svg)\n\n![Front](/front.jpg)![Back](/back.jpg)\n",
            (new MarkdownConverter())->convert($html)
        );
    }
}
