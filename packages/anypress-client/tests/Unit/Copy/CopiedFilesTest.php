<?php

namespace Tests\Unit\Copy;

use AnyPressClient\Copy\CopyImport;
use PHPUnit\Framework\Attributes\Test;
use Tests\Unit\TestCase;

/**
 * Files a copied website brings in: drawings only when they are plain drawings, and the files its stylesheets point
 * at only when they are the fonts and pictures their names say.
 */
class CopiedFilesTest extends TestCase
{
    private const SVG = 'xmlns="http://www.w3.org/2000/svg"';

    #[Test]
    public function a_plain_drawing_is_kept(): void
    {
        $this->assertTrue(CopyImport::plain_svg('<svg ' . self::SVG . ' viewBox="0 0 10 10"><defs><linearGradient id="g"><stop offset="0"/></linearGradient></defs><path d="M0 0h10" fill="url(#g)" style="stroke:red"/><use href="#g"/></svg>'));
    }

    #[Test]
    public function a_drawing_may_point_at_its_own_parts_however_the_address_is_quoted(): void
    {
        foreach (['url(#g)', "url('#g')", 'url( "#g")', "url( '#g' )"] as $ref) {
            $this->assertTrue(CopyImport::plain_svg('<?xml version="1.0" encoding="UTF-8"?><svg ' . self::SVG . ' xmlns:xlink="http://www.w3.org/1999/xlink" xml:space="preserve"><defs><linearGradient id="g"/></defs><rect aria-hidden="true" data-name="r" style="fill:' . htmlspecialchars($ref) . '" clip-path="' . htmlspecialchars($ref) . '"/><use xlink:href="#g"/></svg>'), $ref);
        }
    }

    #[Test]
    public function a_file_without_an_extension_is_named_by_what_it_is(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR4nGNgYAAAAAMAASsJTYQAAAAASUVORK5CYII=');
        $this->assertSame('png', CopyImport::sniff($png));
        $this->assertSame('woff2', CopyImport::sniff('wOF2' . str_repeat("\0", 40)));
        $this->assertSame('svg', CopyImport::sniff('<svg ' . self::SVG . '/>'));
        // TrueType with either signature, and Embedded OpenType ("LP" at byte 34): kept as asset_is() accepts them.
        $this->assertSame('ttf', CopyImport::sniff("\x00\x01\x00\x00" . str_repeat("\0", 40)));
        $this->assertSame('ttf', CopyImport::sniff('true' . str_repeat("\0", 40)));
        $eot = str_repeat("\x01", 34) . 'LP' . str_repeat("\0", 40);
        $this->assertSame('eot', CopyImport::sniff($eot));
        $this->assertTrue(CopyImport::asset_is(CopyImport::sniff($eot), $eot));
        $this->assertSame('', CopyImport::sniff('<?php echo 1;'));
        $this->assertSame('', CopyImport::sniff('<html><body>page</body></html>'));
    }

    #[Test]
    public function a_drawing_that_runs_or_loads_anything_is_left_out(): void
    {
        $bad = [
            'script under another prefix' => '<svg ' . self::SVG . ' xmlns:_="http://www.w3.org/2000/svg"><_:script>alert(1)</_:script></svg>',
            'script' => '<svg ' . self::SVG . '><script>alert(1)</script></svg>',
            'event' => '<svg ' . self::SVG . '><rect onload="alert(1)"/></svg>',
            'event under a namespace' => '<svg ' . self::SVG . ' xmlns:e="urn:x"><rect e:onload="alert(1)"/></svg>',
            'outside link' => '<svg ' . self::SVG . ' xmlns:xlink="http://www.w3.org/1999/xlink"><use xlink:href="https://evil.example/x.svg#a"/></svg>',
            'javascript link' => '<svg ' . self::SVG . '><a href="javascript:alert(1)"><rect/></a></svg>',
            'embedded page' => '<svg ' . self::SVG . '><foreignObject><div xmlns="http://www.w3.org/1999/xhtml">x</div></foreignObject></svg>',
            'element from another namespace' => '<svg ' . self::SVG . '><x:iframe xmlns:x="http://www.w3.org/1999/xhtml" src="https://evil.example"/></svg>',
            'outside stylesheet' => '<svg ' . self::SVG . '><style>@import url(https://evil.example/a.css);</style></svg>',
            'outside picture in a style' => '<svg ' . self::SVG . '><rect style="fill:url(https://evil.example/a.png)"/></svg>',
            'entities' => '<!DOCTYPE svg [<!ENTITY x "y">]><svg ' . self::SVG . '>&x;</svg>',
            // A comment whose characters are the bytes `<svg` in UTF-16, so only the decoded document shows the doctype.
            'entities in UTF-16' => "\xFF\xFE" . mb_convert_encoding('<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE svg [<!ENTITY x "<script>alert(1)</script>">]><!--' . mb_chr(0x733C) . mb_chr(0x6776) . '--><svg ' . self::SVG . '>&x;</svg>', 'UTF-16LE', 'UTF-8'),
            'not a drawing' => '<html><svg ' . self::SVG . '/></html>',
            'broken markup' => '<svg ' . self::SVG . '><rect>',
            'outside stylesheet by processing instruction' => '<?xml version="1.0"?><?xml-stylesheet type="text/css" href="https://evil.example/a.css"?><svg ' . self::SVG . '/>',
            'any other processing instruction' => '<svg ' . self::SVG . '><?php echo 1; ?></svg>',
            'attribute no drawing has' => '<svg ' . self::SVG . '><rect formaction="https://evil.example"/></svg>',
            'xlink attribute other than href' => '<svg ' . self::SVG . ' xmlns:xlink="http://www.w3.org/1999/xlink"><use xlink:show="new" href="#a"/></svg>',
            'outside address after a quote and spaces' => '<svg ' . self::SVG . '><rect style="fill:url( \'https://evil.example/a.png\')"/></svg>',
        ];
        foreach ($bad as $what => $svg) {
            $this->assertFalse(CopyImport::plain_svg($svg), $what);
        }
    }

    #[Test]
    public function a_stylesheets_file_must_be_what_its_name_says(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR4nGNgYAAAAAMAASsJTYQAAAAASUVORK5CYII=');
        $this->assertTrue(CopyImport::asset_is('png', $png));
        $this->assertTrue(CopyImport::asset_is('woff2', 'wOF2' . str_repeat("\0", 40)));
        $this->assertTrue(CopyImport::asset_is('css', 'a{color:red}'));
        $this->assertTrue(CopyImport::asset_is('svg', '<svg ' . self::SVG . '><path d="M0 0"/></svg>'));

        $this->assertFalse(CopyImport::asset_is('png', '<?php system($_GET["c"]);'));
        $this->assertFalse(CopyImport::asset_is('jpg', '<html><script>alert(1)</script></html>'));
        $this->assertFalse(CopyImport::asset_is('webp', '<svg ' . self::SVG . '><script>1</script></svg>'));
        $this->assertFalse(CopyImport::asset_is('woff2', '<?php echo 1;'));
        $this->assertFalse(CopyImport::asset_is('ttf', 'GIF89a'));
        $this->assertFalse(CopyImport::asset_is('css', 'a{}<?php echo 1;'));
        $this->assertFalse(CopyImport::asset_is('svg', '<svg ' . self::SVG . '><script>1</script></svg>'));
    }
}
